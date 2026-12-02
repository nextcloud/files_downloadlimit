<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_DownloadLimit\Tests\Unit\Db;

use OCA\Files_DownloadLimit\Db\Limit;
use OCA\Files_DownloadLimit\Db\LimitMapper;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('DB')]
class LimitMapperTest extends TestCase {
	private LimitMapper $mapper;
	private string $id;

	protected function setUp(): void {
		parent::setUp();

		$this->mapper = new LimitMapper(Server::get(IDBConnection::class));
		$this->id = 'limit-mapper-test-' . bin2hex(random_bytes(4));
	}

	protected function tearDown(): void {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->delete('shares_limits')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($this->id)))
			->executeStatement();

		parent::tearDown();
	}

	private function insertLimit(int $limit, int $downloads): void {
		$shareLimit = new Limit();
		$shareLimit->setId($this->id);
		$shareLimit->setLimit($limit);
		$shareLimit->setDownloads($downloads);
		$this->mapper->insert($shareLimit);
	}

	public function testCountDownloadUpToTheLimit(): void {
		$this->insertLimit(3, 1);

		$this->assertTrue($this->mapper->countDownload($this->id));
		$this->assertTrue($this->mapper->countDownload($this->id));
		$this->assertFalse($this->mapper->countDownload($this->id));
		$this->assertSame(3, $this->mapper->get($this->id)->getDownloads());
	}

	public function testCountDownloadWithoutLimit(): void {
		$this->assertFalse($this->mapper->countDownload($this->id));
	}
}
