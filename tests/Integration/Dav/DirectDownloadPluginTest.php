<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_DownloadLimit\Tests\Integration\Dav;

use OCA\Files_DownloadLimit\Tests\Integration\IntegrationTestCase;

/**
 * Direct download URLs are only provided by object storages (presigned URLs).
 * On other storages the URL is always empty, so there these tests only ensure
 * that the plugin does not break public PROPFIND requests and that reading the
 * properties is not counted as download.
 */
class DirectDownloadPluginTest extends IntegrationTestCase {
	private const PROPERTIES = [
		'{' . self::NS_OWNCLOUD . '}downloadURL',
		'{' . self::NS_NEXTCLOUD . '}download-url-expiration',
		'{' . self::NS_DAV . '}getcontentlength',
	];

	private string $owner;
	private string $token;

	protected function setUp(): void {
		parent::setUp();

		$this->owner = $this->createUser();
		$this->token = $this->createSharedFile($this->owner, 'file.txt', 'direct download');
	}

	public function testHidesDirectDownloadUrlOfLimitedShare(): void {
		$this->assertOcsStatus(200, $this->setDownloadLimit($this->owner, $this->token, 3));

		$multistatus = $this->propfind(null, $this->publicDavUrl($this->token), self::PROPERTIES);

		$this->assertSame('', $multistatus->evaluate('string(//oc:downloadURL)'));
		$this->assertSame('', $multistatus->evaluate('string(//nc:download-url-expiration)'));
		$this->assertSame('15', $multistatus->evaluate('string(//d:getcontentlength)'));
		$this->assertDownloadLimit(3, 0, $this->owner, $this->token);
	}

	public function testPublicPropfindWithoutLimit(): void {
		$multistatus = $this->propfind(null, $this->publicDavUrl($this->token), self::PROPERTIES);

		$this->assertSame(200, $this->getPropertyStatus($multistatus, 'd:getcontentlength'));
		$this->assertSame('15', $multistatus->evaluate('string(//d:getcontentlength)'));
		$this->assertDownloadLimit(null, null, $this->owner, $this->token);
	}
}
