<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_DownloadLimit\Tests\Integration\Controller;

use OCA\Files_DownloadLimit\Tests\Integration\IntegrationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class ApiControllerTest extends IntegrationTestCase {
	private string $owner;
	private string $token;

	protected function setUp(): void {
		parent::setUp();

		$this->owner = $this->createUser();
		$this->token = $this->createSharedFile($this->owner);
	}

	public function testGetDownloadLimitWithoutLimit(): void {
		$this->assertDownloadLimit(null, null, $this->owner, $this->token);
	}

	public function testSetDownloadLimit(): void {
		$this->assertOcsStatus(200, $this->setDownloadLimit($this->owner, $this->token, 3));

		$this->assertDownloadLimit(3, 0, $this->owner, $this->token);
	}

	public function testSetLargeDownloadLimit(): void {
		// The server limits parameters named "limit" to 500 unless the controller declares a range
		$this->assertOcsStatus(200, $this->setDownloadLimit($this->owner, $this->token, 1000));

		$this->assertDownloadLimit(1000, 0, $this->owner, $this->token);
	}

	public function testSetDownloadLimitResetsDownloadCount(): void {
		$this->assertOcsStatus(200, $this->setDownloadLimit($this->owner, $this->token, 3));
		$this->assertSame(200, $this->downloadPublicShare($this->token)->getStatusCode());
		$this->assertDownloadLimit(3, 1, $this->owner, $this->token);

		$this->assertOcsStatus(200, $this->setDownloadLimit($this->owner, $this->token, 5));

		$this->assertDownloadLimit(5, 0, $this->owner, $this->token);
	}

	public static function dataInvalidLimit(): array {
		return [
			'zero' => [0],
			'negative' => [-1],
		];
	}

	#[DataProvider('dataInvalidLimit')]
	public function testSetDownloadLimitRejectsInvalidLimit(int $limit): void {
		$this->assertOcsStatus(400, $this->setDownloadLimit($this->owner, $this->token, $limit));

		$this->assertDownloadLimit(null, null, $this->owner, $this->token);
	}

	public function testSetDownloadLimitRespectsEnforcedMaximum(): void {
		$this->assertOcsStatus(200, $this->setDefaultLimit(5));
		$this->assertOcsStatus(200, $this->setLimitEnforced(true));

		$this->assertOcsStatus(400, $this->setDownloadLimit($this->owner, $this->token, 6));
		$this->assertOcsStatus(200, $this->setDownloadLimit($this->owner, $this->token, 4));

		$this->assertDownloadLimit(4, 0, $this->owner, $this->token);
	}

	public function testRemoveDownloadLimit(): void {
		$this->assertOcsStatus(200, $this->setDownloadLimit($this->owner, $this->token, 3));

		$this->assertOcsStatus(200, $this->removeDownloadLimit($this->owner, $this->token));

		$this->assertDownloadLimit(null, null, $this->owner, $this->token);
	}

	public function testRemoveDownloadLimitWithoutLimit(): void {
		$this->assertOcsStatus(200, $this->removeDownloadLimit($this->owner, $this->token));

		$this->assertDownloadLimit(null, null, $this->owner, $this->token);
	}

	public function testRemoveDownloadLimitIsForbiddenWhileEnforced(): void {
		$this->assertOcsStatus(200, $this->setDownloadLimit($this->owner, $this->token, 3));
		$this->assertOcsStatus(200, $this->setDefaultLimit(5));
		$this->assertOcsStatus(200, $this->setLimitEnforced(true));

		$this->assertOcsStatus(403, $this->removeDownloadLimit($this->owner, $this->token));

		$this->assertDownloadLimit(3, 0, $this->owner, $this->token);
	}

	public function testOtherUsersCannotAccessTheDownloadLimit(): void {
		$this->assertOcsStatus(200, $this->setDownloadLimit($this->owner, $this->token, 3));
		$other = $this->createUser();

		$this->assertOcsStatus(404, $this->getDownloadLimit($other, $this->token));
		$this->assertOcsStatus(404, $this->setDownloadLimit($other, $this->token, 10));
		$this->assertOcsStatus(404, $this->removeDownloadLimit($other, $this->token));

		$this->assertDownloadLimit(3, 0, $this->owner, $this->token);
	}

	public function testRecipientOfTheFileCannotAccessTheDownloadLimit(): void {
		$recipient = $this->createUser();
		$this->createShare($this->owner, 'shared.txt', self::SHARE_TYPE_USER, ['shareWith' => $recipient]);

		$this->assertOcsStatus(404, $this->getDownloadLimit($recipient, $this->token));
		$this->assertOcsStatus(404, $this->setDownloadLimit($recipient, $this->token, 10));

		$this->assertDownloadLimit(null, null, $this->owner, $this->token);
	}

	public function testAnonymousRequestsAreRejected(): void {
		$this->assertOcsStatus(401, $this->getDownloadLimit(null, $this->token));
		$this->assertOcsStatus(401, $this->setDownloadLimit(null, $this->token, 10));
		$this->assertOcsStatus(401, $this->removeDownloadLimit(null, $this->token));

		$this->assertDownloadLimit(null, null, $this->owner, $this->token);
	}

	public function testUnknownShare(): void {
		$this->assertOcsStatus(404, $this->getDownloadLimit($this->owner, 'doesnotexist'));
		$this->assertOcsStatus(404, $this->setDownloadLimit($this->owner, 'doesnotexist', 3));
		$this->assertOcsStatus(404, $this->removeDownloadLimit($this->owner, 'doesnotexist'));
	}

	public function testFolderSharesAreRejected(): void {
		$this->createFolder($this->owner, 'folder');
		$token = $this->createLinkShare($this->owner, 'folder');

		$response = $this->setDownloadLimit($this->owner, $token, 3);
		$this->assertOcsStatus(404, $response);
		$this->assertSame('Invalid file type', $response->message);
		$this->assertOcsStatus(404, $this->getDownloadLimit($this->owner, $token));
	}
}
