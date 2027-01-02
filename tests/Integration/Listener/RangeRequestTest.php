<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_DownloadLimit\Tests\Integration\Listener;

use GuzzleHttp\Cookie\CookieJar;
use OCA\Files_DownloadLimit\Tests\Integration\IntegrationTestCase;

/**
 * Range requests of one session after a counted download, which are only exempt with a memory cache
 */
class RangeRequestTest extends IntegrationTestCase {
	private const CONTENT = 'range requested file';

	private string $owner;
	private CookieJar $visitor;

	protected function setUp(): void {
		parent::setUp();
		$this->requireMemoryCache();

		$this->owner = $this->createUser();
		$this->visitor = new CookieJar();
	}

	private function downloadRange(string $token, string $content = self::CONTENT): bool {
		return $this->isDownloadOf($this->downloadPublicShare($token, ['Range' => 'bytes=0-'], $this->visitor), $content);
	}

	public function testRangeRequestsUseUpTheLimit(): void {
		$token = $this->createSharedFile($this->owner, 'file.txt', self::CONTENT);
		$this->assertOcsStatus(200, $this->setDownloadLimit($this->owner, $token, 2));

		$served = 0;
		for ($i = 0; $i < 10; $i++) {
			$served += (int)$this->downloadRange($token);
		}

		$this->assertLessThan(10, $served);
		$this->assertFalse($this->shareExists($token));
	}

	public function testRangeRequestsOfANewVersionAreCounted(): void {
		$this->uploadFile($this->owner, 'file.txt', 'version 1');
		$token = $this->createLinkShare($this->owner, 'file.txt');
		$this->assertOcsStatus(200, $this->setDownloadLimit($this->owner, $token, 2));

		$this->assertTrue($this->downloadRange($token, 'version 1'));

		// The versions differ in size, as versions written within the same second can keep the etag
		$this->uploadFile($this->owner, 'file.txt', 'version two');
		$this->assertTrue($this->downloadRange($token, 'version two'));

		$this->uploadFile($this->owner, 'file.txt', 'version three');
		$this->assertFalse($this->downloadRange($token, 'version three'));
	}

	public function testDownloadThroughAnotherShareDoesNotCount(): void {
		$this->uploadFile($this->owner, 'file.txt', self::CONTENT);
		$unlimited = $this->createLinkShare($this->owner, 'file.txt');
		$limited = $this->createLinkShare($this->owner, 'file.txt');
		$this->assertOcsStatus(200, $this->setDownloadLimit($this->owner, $limited, 1));

		$this->assertTrue($this->downloadRange($unlimited));
		$served = 0;
		for ($i = 0; $i < 3; $i++) {
			$served += (int)$this->downloadRange($limited);
		}

		$this->assertLessThanOrEqual(1, $served);
		$this->assertFalse($this->shareExists($limited));
	}
}
