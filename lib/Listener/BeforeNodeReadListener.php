<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_DownloadLimit\Listener;

use OCA\Files_DownloadLimit\Service\LimitService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Files\Events\BeforeZipCreatedEvent;
use OCP\Files\Events\Node\BeforeNodeReadEvent;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\NotFoundException;
use OCP\Files\Storage\ISharedStorage;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IMemcache;
use OCP\IRequest;
use OCP\ISession;
use OCP\Share\IShare;

/**
 * @template-implements IEventListener<BeforeNodeReadEvent|BeforeZipCreatedEvent|Event>
 */
class BeforeNodeReadListener implements IEventListener {
	/** How many times its size range requests may read of a file after a counted download */
	private const int RANGE_ALLOWANCE = 5;

	private ICache $cache;
	public function __construct(
		private LimitService $limitService,
		private IRequest $request,
		private ISession $session,
		ICacheFactory $cacheFactory,
	) {
		$this->cache = $cacheFactory->createDistributed('files_downloadlimit_event');
	}

	#[\Override]
	public function handle(Event $event): void {
		if ($event instanceof BeforeZipCreatedEvent) {
			$this->handleBeforeZipCreatedEvent($event);
		} elseif ($event instanceof BeforeNodeReadEvent) {
			$this->handleBeforeNodeReadEvent($event);
		}
	}

	public function handleBeforeZipCreatedEvent(BeforeZipCreatedEvent $event): void {
		$files = $event->getFiles();
		if (count($files) !== 0) {
			/* No need to do anything, count will be triggered for each file in the zip by the BeforeNodeReadEvent */
			return;
		}

		$node = $event->getFolder();
		if (!($node instanceof Folder)) {
			return;
		}

		try {
			$storage = $node->getStorage();
		} catch (NotFoundException) {
			return;
		}

		if (!$storage->instanceOfStorage(ISharedStorage::class)) {
			return;
		}

		/** @var ISharedStorage $storage */
		$share = $storage->getShare();

		if (!in_array($share->getShareType(), [IShare::TYPE_EMAIL, IShare::TYPE_LINK])) {
			return;
		}

		/* Cache that that folder download activity was published */
		$this->cache->set($this->request->getId(), $node->getPath(), 3600);

		$this->limitService->countDownload($share);
	}

	public function handleBeforeNodeReadEvent(BeforeNodeReadEvent $event): void {
		$node = $event->getNode();
		if (!($node instanceof File)) {
			return;
		}

		try {
			$storage = $node->getStorage();
		} catch (NotFoundException) {
			return;
		}

		if (!$storage->instanceOfStorage(ISharedStorage::class)) {
			return;
		}

		/** @var ISharedStorage $storage */
		$share = $storage->getShare();

		if (!in_array($share->getShareType(), [IShare::TYPE_EMAIL, IShare::TYPE_LINK])) {
			return;
		}

		$path = $this->cache->get($this->request->getId());
		if (is_string($path) && str_starts_with($node->getPath(), $path)) {
			/* An activity was published for a containing folder already */
			return;
		}

		/*
		 * Count one video playing as one download: after a counted download, range requests of the same session
		 * may read the same version of the file through the same share up to RANGE_ALLOWANCE times its size.
		 */
		$size = max(1, (int)$node->getSize());
		// The etag is kept when a file is written again within the same second, the size tells such versions apart
		$cacheKey = $share->getFullId() . '/' . $node->getId() . '/' . $node->getEtag() . '/' . $size . '/' . $this->session->getId();
		if ($this->request->getHeader('range') !== '' && $this->cache instanceof IMemcache) {
			$left = $this->cache->dec($cacheKey, $this->getRequestedBytes($node, $size));
			// Memcached does not decrement below 0, so a used up budget reads as 0
			if (is_int($left) && $left > 0) {
				return;
			}
		}

		$this->limitService->countDownload($share);
		$this->cache->set($cacheKey, self::RANGE_ALLOWANCE * $size, 3600);
	}

	/**
	 * The number of bytes sent for a range request, following the rules of Sabre's CorePlugin
	 */
	private function getRequestedBytes(File $node, int $size): int {
		$ifRange = $this->request->getHeader('if-range');
		if ($ifRange !== '' && $ifRange !== '"' . $node->getEtag() . '"') {
			// The range is ignored unless If-Range matches the current version
			return $size;
		}

		if (!preg_match('/^bytes=([0-9]*)-([0-9]*)$/i', $this->request->getHeader('range'), $matches)) {
			return $size;
		}

		[, $start, $end] = $matches;
		if ($start === '') {
			// Suffix range: the last bytes of the file
			return ($end === '' || (int)$end === 0) ? $size : min((int)$end, $size);
		}

		// An end of 0 is read as the end of the file
		$end = (int)$end === 0 ? $size - 1 : min((int)$end, $size - 1);
		return max(1, $end - (int)$start + 1);
	}
}
