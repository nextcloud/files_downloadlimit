<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_DownloadLimit\Tests\Integration\Dav;

use DOMXPath;
use OCA\Files_DownloadLimit\Tests\Integration\IntegrationTestCase;

class PropFindPluginTest extends IntegrationTestCase {
	private const PROPERTY = '{' . self::NS_NEXTCLOUD . '}share-download-limits';

	private string $owner;

	protected function setUp(): void {
		parent::setUp();

		$this->owner = $this->createUser();
	}

	public function testListsDownloadLimitsOfLinkShares(): void {
		$downloaded = $this->createSharedFile($this->owner, 'file.txt');
		$limited = $this->createLinkShare($this->owner, 'file.txt');
		$unlimited = $this->createLinkShare($this->owner, 'file.txt');
		$this->assertOcsStatus(200, $this->setDownloadLimit($this->owner, $downloaded, 3));
		$this->assertOcsStatus(200, $this->setDownloadLimit($this->owner, $limited, 7));
		$this->assertSame(200, $this->downloadPublicShare($downloaded)->getStatusCode());

		$multistatus = $this->propfind($this->owner, $this->davFileUrl($this->owner, 'file.txt'), [self::PROPERTY]);

		$this->assertSame(200, $this->getPropertyStatus($multistatus, 'nc:share-download-limits'));
		$limits = $this->getLimits($multistatus);
		ksort($limits);
		$expected = [
			$downloaded => ['limit' => 3, 'count' => 1],
			$limited => ['limit' => 7, 'count' => 0],
		];
		ksort($expected);
		$this->assertSame($expected, $limits);
		$this->assertArrayNotHasKey($unlimited, $limits);
	}

	public function testEmptyWithoutDownloadLimits(): void {
		$this->createSharedFile($this->owner, 'file.txt');

		$multistatus = $this->propfind($this->owner, $this->davFileUrl($this->owner, 'file.txt'), [self::PROPERTY]);

		$this->assertSame(200, $this->getPropertyStatus($multistatus, 'nc:share-download-limits'));
		$this->assertSame([], $this->getLimits($multistatus));
	}

	public function testRemovedDownloadLimitIsNotListed(): void {
		$token = $this->createSharedFile($this->owner, 'file.txt');
		$this->assertOcsStatus(200, $this->setDownloadLimit($this->owner, $token, 3));
		$this->assertOcsStatus(200, $this->removeDownloadLimit($this->owner, $token));

		$multistatus = $this->propfind($this->owner, $this->davFileUrl($this->owner, 'file.txt'), [self::PROPERTY]);

		$this->assertSame([], $this->getLimits($multistatus));
	}

	public function testDownloadLimitsOfOtherFilesAreNotListed(): void {
		$other = $this->createSharedFile($this->owner, 'other.txt');
		$this->assertOcsStatus(200, $this->setDownloadLimit($this->owner, $other, 3));
		$this->uploadFile($this->owner, 'file.txt');

		$multistatus = $this->propfind($this->owner, $this->davFileUrl($this->owner, 'file.txt'), [self::PROPERTY]);

		$this->assertSame([], $this->getLimits($multistatus));
	}

	public function testNotAvailableOnFolders(): void {
		$this->createFolder($this->owner, 'folder');
		$this->createLinkShare($this->owner, 'folder');

		$multistatus = $this->propfind($this->owner, $this->davFileUrl($this->owner, 'folder'), [self::PROPERTY]);

		$this->assertSame(404, $this->getPropertyStatus($multistatus, 'nc:share-download-limits'));
	}

	public function testListedForEveryFileOfAFolder(): void {
		$this->createFolder($this->owner, 'folder');
		$token = $this->createSharedFile($this->owner, 'folder/file.txt');
		$this->assertOcsStatus(200, $this->setDownloadLimit($this->owner, $token, 3));

		$multistatus = $this->propfind($this->owner, $this->davFileUrl($this->owner, 'folder'), [self::PROPERTY], 1);

		$limits = $multistatus->query('/d:multistatus/d:response[d:href[contains(., "file.txt")]]//nc:share-download-limit/nc:token');
		$this->assertNotFalse($limits);
		$this->assertCount(1, $limits);
		$this->assertSame($token, $limits->item(0)?->textContent);
	}

	/**
	 * @return array<string, array{limit: int, count: int}> token => limit
	 */
	private function getLimits(DOMXPath $multistatus): array {
		$nodes = $multistatus->query('/d:multistatus/d:response[1]//nc:share-download-limits/nc:share-download-limit');
		$this->assertNotFalse($nodes);

		$limits = [];
		foreach ($nodes as $node) {
			$token = $multistatus->evaluate('string(nc:token)', $node);
			$this->assertIsString($token);
			$limits[$token] = [
				'limit' => (int)$multistatus->evaluate('string(nc:limit)', $node),
				'count' => (int)$multistatus->evaluate('string(nc:count)', $node),
			];
		}
		return $limits;
	}
}
