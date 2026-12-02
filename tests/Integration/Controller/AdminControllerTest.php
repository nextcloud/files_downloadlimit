<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_DownloadLimit\Tests\Integration\Controller;

use OCA\Files_DownloadLimit\Tests\Integration\IntegrationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class AdminControllerTest extends IntegrationTestCase {
	private const NO_LIMIT = ['enabled' => true, 'default-limit' => -1, 'enforced' => false];

	public function testWithoutDefaultLimit(): void {
		$this->assertSame(self::NO_LIMIT, $this->getCapabilities());
	}

	public function testSetDefaultLimit(): void {
		$this->assertOcsStatus(200, $this->setDefaultLimit(5));

		$this->assertSame(['enabled' => true, 'default-limit' => 5, 'enforced' => false], $this->getCapabilities());
	}

	public function testSetLargeDefaultLimit(): void {
		// The server limits parameters named "limit" to 500 unless the controller declares a range
		$this->assertOcsStatus(200, $this->setDefaultLimit(1000));

		$this->assertSame(['enabled' => true, 'default-limit' => 1000, 'enforced' => false], $this->getCapabilities());
	}

	public function testDefaultLimitIsNotAppliedToNewSharesUnlessEnforced(): void {
		$this->assertOcsStatus(200, $this->setDefaultLimit(5));
		$user = $this->createUser();

		$token = $this->createSharedFile($user);

		$this->assertDownloadLimit(null, null, $user, $token);
	}

	public static function dataInvalidLimit(): array {
		return [
			'zero' => [0],
			'negative' => [-3],
		];
	}

	#[DataProvider('dataInvalidLimit')]
	public function testSetDefaultLimitRejectsInvalidLimit(int $limit): void {
		$this->assertOcsStatus(400, $this->setDefaultLimit($limit));

		$this->assertSame(self::NO_LIMIT, $this->getCapabilities());
	}

	public function testRemoveDefaultLimit(): void {
		$this->assertOcsStatus(200, $this->setDefaultLimit(5));

		$this->assertOcsStatus(200, $this->removeDefaultLimit());

		$this->assertSame(self::NO_LIMIT, $this->getCapabilities());
	}

	public function testEnforcingRequiresDefaultLimit(): void {
		$this->assertOcsStatus(400, $this->setLimitEnforced(true));

		$this->assertSame(self::NO_LIMIT, $this->getCapabilities());
	}

	public function testEnforceLimit(): void {
		$this->assertOcsStatus(200, $this->setDefaultLimit(5));

		$this->assertOcsStatus(200, $this->setLimitEnforced(true));

		$this->assertSame(['enabled' => true, 'default-limit' => 5, 'enforced' => true], $this->getCapabilities());
	}

	public function testEnforcedLimitIsAppliedToNewFileShares(): void {
		$this->assertOcsStatus(200, $this->setDefaultLimit(5));
		$this->assertOcsStatus(200, $this->setLimitEnforced(true));
		$user = $this->createUser();

		$token = $this->createSharedFile($user);

		$this->assertDownloadLimit(5, 0, $user, $token);
	}

	public function testEnforcedLimitIsNotAppliedToExistingShares(): void {
		$user = $this->createUser();
		$token = $this->createSharedFile($user);

		$this->assertOcsStatus(200, $this->setDefaultLimit(5));
		$this->assertOcsStatus(200, $this->setLimitEnforced(true));

		$this->assertDownloadLimit(null, null, $user, $token);
	}

	public function testDisableLimitEnforcement(): void {
		$this->assertOcsStatus(200, $this->setDefaultLimit(5));
		$this->assertOcsStatus(200, $this->setLimitEnforced(true));

		$this->assertOcsStatus(200, $this->setLimitEnforced(false));

		$this->assertSame(['enabled' => true, 'default-limit' => 5, 'enforced' => false], $this->getCapabilities());
		$user = $this->createUser();
		$token = $this->createSharedFile($user);
		$this->assertDownloadLimit(null, null, $user, $token);
	}

	public function testRemoveDefaultLimitDisablesEnforcement(): void {
		$user = $this->createUser();
		$token = $this->createSharedFile($user);
		$this->assertOcsStatus(200, $this->setDownloadLimit($user, $token, 3));
		$this->assertOcsStatus(200, $this->setDefaultLimit(5));
		$this->assertOcsStatus(200, $this->setLimitEnforced(true));

		$this->assertOcsStatus(200, $this->removeDefaultLimit());

		$this->assertSame(self::NO_LIMIT, $this->getCapabilities());
		// Without enforcement share owners may remove the limit again
		$this->assertOcsStatus(200, $this->removeDownloadLimit($user, $token));
		$this->assertDownloadLimit(null, null, $user, $token);
	}

	public function testNonAdminsCannotChangeTheSettings(): void {
		$this->assertOcsStatus(200, $this->setDefaultLimit(5));
		$user = $this->createUser();

		$this->assertOcsStatus(403, $this->setDefaultLimit(10, $user));
		$this->assertOcsStatus(403, $this->setLimitEnforced(true, $user));
		$this->assertOcsStatus(403, $this->removeDefaultLimit($user));

		$this->assertSame(['enabled' => true, 'default-limit' => 5, 'enforced' => false], $this->getCapabilities());
	}

	public function testAnonymousRequestsAreRejected(): void {
		$this->assertOcsStatus(401, $this->ocs('PUT', '/apps/files_downloadlimit/api/v1/limit', null, ['limit' => 5]));
		$this->assertOcsStatus(401, $this->ocs('PUT', '/apps/files_downloadlimit/api/v1/limit/enforced', null, ['enforced' => true]));
		$this->assertOcsStatus(401, $this->ocs('DELETE', '/apps/files_downloadlimit/api/v1/limit', null));

		$this->assertSame(self::NO_LIMIT, $this->getCapabilities());
	}
}
