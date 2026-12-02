<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_DownloadLimit\Service;

use OCA\Files_DownloadLimit\AuditLog\AuditEventFactory;
use OCA\Files_DownloadLimit\AuditLog\Operation;
use OCA\Files_DownloadLimit\Db\Limit;
use OCA\Files_DownloadLimit\Db\LimitMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\StorageNotAvailableException;
use OCP\Share\Exceptions\ShareNotFound;
use OCP\Share\IManager;
use OCP\Share\IShare;
use Psr\Log\LoggerInterface;

class LimitService {
	public function __construct(
		private IManager $manager,
		private LimitMapper $mapper,
		private IEventDispatcher $eventDispatcher,
		private LoggerInterface $logger,
		private ConfigService $configService,
	) {
	}

	/**
	 * Apply the default download limit to a new share if the download limit is enforced
	 */
	public function enforceLimit(IShare $share): void {
		$limit = $this->configService->getMaximumLimit();
		$token = $share->getToken();
		if ($limit === null || $token === null) {
			return;
		}

		// Download count limit only works on link and mail shares of single files
		if (($share->getShareType() !== IShare::TYPE_LINK && $share->getShareType() !== IShare::TYPE_EMAIL)
			|| $share->getNodeType() !== 'file') {
			return;
		}

		// A custom token can be reused from a deleted share whose limit is still stored
		$insert = false;
		try {
			$shareLimit = $this->mapper->get($token);
		} catch (DoesNotExistException) {
			$shareLimit = new Limit();
			$shareLimit->setId($token);
			$insert = true;
		}

		$shareLimit->setLimit($limit);
		$shareLimit->setDownloads(0);
		if ($insert) {
			$this->mapper->insert($shareLimit);
		} else {
			$this->mapper->update($shareLimit);
		}
	}

	/**
	 * Count a download of the share and delete the share once its download limit is reached
	 *
	 * @throws StorageNotAvailableException The share was deleted or its download limit was used up by other downloads.
	 *                                      It is a HintException, so it refuses the read from a read hook, and DAV answers 503 as for a deleted share.
	 */
	public function countDownload(IShare $share): void {
		$token = $share->getToken();
		if ($token === null) {
			return;
		}

		try {
			$this->mapper->get($token);
		} catch (DoesNotExistException) {
			// The download that uses up the limit deletes the share before the limit
			try {
				$this->manager->getShareById($share->getFullId(), onlyValid: false);
			} catch (ShareNotFound $e) {
				throw new StorageNotAvailableException('The share was deleted', previous: $e);
			}
			return;
		}

		if (!$this->mapper->countDownload($token)) {
			throw new StorageNotAvailableException('The download limit of the share is used up');
		}

		try {
			$shareLimit = $this->mapper->get($token);
			$limit = $shareLimit->getLimit();
			if ($shareLimit->getDownloads() < $limit) {
				return;
			}

			$this->manager->deleteShare($share);
			$this->eventDispatcher->dispatchTyped(AuditEventFactory::create(
				Operation::ShareLimitReached,
				'The share with ID "%s" by "%s" has been deleted because its download limit of %s was reached',
				[
					'shareId' => $share->getId(),
					'sharedBy' => $share->getSharedBy(),
					'limit' => $limit,
				],
			));
			$this->mapper->delete($shareLimit);
		} catch (DoesNotExistException) {
			// A parallel download reached the limit and deleted it already
		} catch (\Exception $e) {
			$this->logger->error('Error while handling share link accessed event: ' . $e->getMessage());
		}
	}
}
