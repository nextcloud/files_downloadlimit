<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_DownloadLimit\Tests\Integration\Listener;

use GuzzleHttp\RequestOptions;
use OCA\Files_DownloadLimit\Tests\Integration\IntegrationTestCase;

/**
 * Counting downloads of public shares and deleting shares once their limit is reached
 */
class BeforeNodeReadListenerTest extends IntegrationTestCase {
	private const CONTENT = 'counted download';

	private string $owner;
	private string $token;

	protected function setUp(): void {
		parent::setUp();

		$this->owner = $this->createUser();
		$this->token = $this->createSharedFile($this->owner, 'file.txt', self::CONTENT);
	}

	public function testPublicDownloadIsCounted(): void {
		$this->assertOcsStatus(200, $this->setDownloadLimit($this->owner, $this->token, 3));

		for ($i = 1; $i <= 2; $i++) {
			$response = $this->downloadPublicShare($this->token);
			$this->assertSame(200, $response->getStatusCode());
			$this->assertSame(self::CONTENT, (string)$response->getBody());
			$this->assertDownloadLimit(3, $i, $this->owner, $this->token);
		}

		$this->assertTrue($this->shareExists($this->token));
	}

	public function testShareLinkDownloadIsCounted(): void {
		$this->assertOcsStatus(200, $this->setDownloadLimit($this->owner, $this->token, 3));

		$response = $this->request('GET', '/index.php/s/' . $this->token . '/download', null, [
			RequestOptions::ALLOW_REDIRECTS => true,
		]);

		$this->assertSame(200, $response->getStatusCode());
		$this->assertSame(self::CONTENT, (string)$response->getBody());
		$this->assertDownloadLimit(3, 1, $this->owner, $this->token);
	}

	public function testShareIsDeletedWhenTheLimitIsReached(): void {
		$this->assertOcsStatus(200, $this->setDownloadLimit($this->owner, $this->token, 2));
		$this->assertSame(200, $this->downloadPublicShare($this->token)->getStatusCode());

		// The last allowed download is still delivered
		$response = $this->downloadPublicShare($this->token);
		$this->assertSame(200, $response->getStatusCode());
		$this->assertSame(self::CONTENT, (string)$response->getBody());

		$this->assertFalse($this->shareExists($this->token));
		$this->assertNotSame(200, $this->downloadPublicShare($this->token)->getStatusCode());
		$this->assertOcsStatus(404, $this->getDownloadLimit($this->owner, $this->token));
	}

	public function testLimitOfOneAllowsASingleDownload(): void {
		$this->assertOcsStatus(200, $this->setDownloadLimit($this->owner, $this->token, 1));

		$this->assertSame(200, $this->downloadPublicShare($this->token)->getStatusCode());

		$this->assertFalse($this->shareExists($this->token));
	}

	public function testOtherSharesOfTheFileAreKept(): void {
		$other = $this->createLinkShare($this->owner, 'file.txt');
		$this->assertOcsStatus(200, $this->setDownloadLimit($this->owner, $this->token, 1));
		$this->assertOcsStatus(200, $this->setDownloadLimit($this->owner, $other, 5));

		$this->assertSame(200, $this->downloadPublicShare($this->token)->getStatusCode());

		$this->assertFalse($this->shareExists($this->token));
		$this->assertTrue($this->shareExists($other));
		$this->assertDownloadLimit(5, 0, $this->owner, $other);
	}

	public function testDownloadsWithoutLimitAreNotRestricted(): void {
		for ($i = 0; $i < 3; $i++) {
			$this->assertSame(200, $this->downloadPublicShare($this->token)->getStatusCode());
		}

		$this->assertTrue($this->shareExists($this->token));
		$this->assertDownloadLimit(null, null, $this->owner, $this->token);
	}

	public function testMetadataRequestsAreNotCounted(): void {
		$this->assertOcsStatus(200, $this->setDownloadLimit($this->owner, $this->token, 3));

		$this->assertSame(200, $this->request('HEAD', $this->publicDavUrl($this->token))->getStatusCode());
		$this->propfind(null, $this->publicDavUrl($this->token), ['{' . self::NS_DAV . '}getetag']);
		$this->assertSame(200, $this->request('GET', '/index.php/s/' . $this->token)->getStatusCode());

		$this->assertDownloadLimit(3, 0, $this->owner, $this->token);
	}

	public function testDownloadsByTheOwnerAreNotCounted(): void {
		$this->assertOcsStatus(200, $this->setDownloadLimit($this->owner, $this->token, 3));

		$response = $this->request('GET', $this->davFileUrl($this->owner, 'file.txt'), $this->owner);

		$this->assertSame(200, $response->getStatusCode());
		$this->assertDownloadLimit(3, 0, $this->owner, $this->token);
	}

	public function testDownloadsByUserShareRecipientsAreNotCounted(): void {
		$recipient = $this->createUser();
		$this->createShare($this->owner, 'file.txt', self::SHARE_TYPE_USER, ['shareWith' => $recipient]);
		$this->assertOcsStatus(200, $this->setDownloadLimit($this->owner, $this->token, 3));

		$response = $this->request('GET', $this->davFileUrl($recipient, 'file.txt'), $recipient);

		$this->assertSame(200, $response->getStatusCode());
		$this->assertDownloadLimit(3, 0, $this->owner, $this->token);
	}
}
