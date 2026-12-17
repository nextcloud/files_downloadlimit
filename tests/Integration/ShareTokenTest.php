<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_DownloadLimit\Tests\Integration;

/**
 * Download limits of links whose token changes or is reused by another link
 */
class ShareTokenTest extends IntegrationTestCase {
	private const CONTENT = 'download limit test content';

	private string $owner;

	protected function setUp(): void {
		parent::setUp();
		$this->assertOcsStatus(200, $this->setCustomTokensAllowed(true));
		$this->owner = $this->createUser();
	}

	protected function tearDown(): void {
		$this->setCustomTokensAllowed(false);
		parent::tearDown();
	}

	private function setCustomTokensAllowed(bool $allowed): OcsResponse {
		$path = '/apps/provisioning_api/api/v1/config/apps/core/shareapi_allow_custom_tokens';
		return $allowed
			? $this->ocs('POST', $path, self::adminUser(), ['value' => 'yes'])
			: $this->ocs('DELETE', $path, self::adminUser());
	}

	private static function randomToken(): string {
		return 'limit-test-' . bin2hex(random_bytes(6));
	}

	/**
	 * @return array{id: string, token: string}
	 */
	private function createLink(string $user, string $path, string $content = self::CONTENT): array {
		$this->uploadFile($user, $path, $content);
		$share = $this->createShare($user, $path);
		$this->assertIsString($share['token'] ?? null);
		return ['id' => (string)$share['id'], 'token' => $share['token']];
	}

	private function changeToken(string $user, string $shareId, string $token): void {
		$response = $this->ocs('PUT', '/apps/files_sharing/api/v1/shares/' . $shareId, $user, ['token' => $token]);
		$this->assertOcsStatus(200, $response);
		$this->assertSame($token, $response->data['token'] ?? null);
	}

	private function deleteShare(string $user, string $shareId): void {
		$this->assertOcsStatus(200, $this->ocs('DELETE', '/apps/files_sharing/api/v1/shares/' . $shareId, $user));
	}

	private function download(string $token, string $content = self::CONTENT): bool {
		return $this->isDownloadOf($this->downloadPublicShare($token), $content);
	}

	public function testLimitOfADeletedLinkDoesNotApplyToANewLinkWithItsToken(): void {
		$token = self::randomToken();
		$deleted = $this->createLink($this->owner, 'file.txt');
		$this->changeToken($this->owner, $deleted['id'], $token);
		$this->assertOcsStatus(200, $this->setDownloadLimit($this->owner, $token, 1));
		$this->deleteShare($this->owner, $deleted['id']);

		$other = $this->createUser();
		$link = $this->createLink($other, 'report.txt', 'other file');
		$this->changeToken($other, $link['id'], $token);

		$this->assertDownloadLimit(null, null, $other, $token);
		$this->assertTrue($this->download($token, 'other file'));
		$this->assertTrue($this->download($token, 'other file'));
	}

	public function testLimitDoesNotApplyToANewLinkWithTheTokenTheLimitedLinkHadBefore(): void {
		$token = self::randomToken();
		$renamed = $this->createLink($this->owner, 'file.txt');
		$this->changeToken($this->owner, $renamed['id'], $token);
		$this->assertOcsStatus(200, $this->setDownloadLimit($this->owner, $token, 1));
		$this->changeToken($this->owner, $renamed['id'], self::randomToken());

		$other = $this->createUser();
		$link = $this->createLink($other, 'report.txt', 'other file');
		$this->changeToken($other, $link['id'], $token);

		$this->assertDownloadLimit(null, null, $other, $token);
		$this->assertTrue($this->download($token, 'other file'));
		$this->assertTrue($this->download($token, 'other file'));
	}

	public function testLimitIsKeptWhenTheTokenChanges(): void {
		$link = $this->createLink($this->owner, 'file.txt');
		$this->assertOcsStatus(200, $this->setDownloadLimit($this->owner, $link['token'], 2));

		$token = self::randomToken();
		$this->changeToken($this->owner, $link['id'], $token);

		$this->assertDownloadLimit(2, 0, $this->owner, $token);
		$this->assertTrue($this->download($token));
		$this->assertTrue($this->download($token));
		$this->assertFalse($this->download($token));
	}

	public function testEnforcedLimitIsKeptWhenTheTokenChanges(): void {
		$this->assertOcsStatus(200, $this->setDefaultLimit(2));
		$this->assertOcsStatus(200, $this->setLimitEnforced(true));
		$link = $this->createLink($this->owner, 'file.txt');

		$token = self::randomToken();
		$this->changeToken($this->owner, $link['id'], $token);

		$this->assertDownloadLimit(2, 0, $this->owner, $token);
		$this->assertTrue($this->download($token));
		$this->assertTrue($this->download($token));
		$this->assertFalse($this->download($token));
	}
}
