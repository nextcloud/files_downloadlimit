<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_DownloadLimit\Tests\Unit\Migration;

use OCA\Files_DownloadLimit\Migration\Version6000Date20261202120000;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Server;
use OCP\Share\IShare;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('DB')]
class Version6000Date20261202120000Test extends TestCase {
	private IDBConnection $connection;
	private string $prefix;
	/** @var list<int> */
	private array $shareIds = [];
	/** @var list<string> */
	private array $limitIds = [];

	protected function setUp(): void {
		parent::setUp();

		$this->connection = Server::get(IDBConnection::class);
		$this->prefix = 'migration-test-' . bin2hex(random_bytes(4)) . '-';
	}

	protected function tearDown(): void {
		$qb = $this->connection->getQueryBuilder();
		$qb->delete('share')
			->where($qb->expr()->in('id', $qb->createNamedParameter($this->shareIds, IQueryBuilder::PARAM_INT_ARRAY)))
			->executeStatement();

		$qb = $this->connection->getQueryBuilder();
		$qb->delete('shares_limits')
			->where($qb->expr()->in('id', $qb->createNamedParameter($this->limitIds, IQueryBuilder::PARAM_STR_ARRAY)))
			->executeStatement();

		parent::tearDown();
	}

	private function insertShare(int $shareType, string $itemType, string $token): int {
		$qb = $this->connection->getQueryBuilder();
		$qb->insert('share')
			->values([
				'share_type' => $qb->createNamedParameter($shareType, IQueryBuilder::PARAM_INT),
				'uid_owner' => $qb->createNamedParameter('alice'),
				'uid_initiator' => $qb->createNamedParameter('alice'),
				'item_type' => $qb->createNamedParameter($itemType),
				'item_source' => $qb->createNamedParameter('1'),
				'file_source' => $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT),
				'file_target' => $qb->createNamedParameter('/file'),
				'permissions' => $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT),
				'stime' => $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT),
				'token' => $qb->createNamedParameter($token),
			])
			->executeStatement();
		$id = $qb->getLastInsertId();
		$this->shareIds[] = $id;
		return $id;
	}

	private function insertLimit(string $id, int $limit, int $downloads): void {
		$qb = $this->connection->getQueryBuilder();
		$qb->insert('shares_limits')
			->values([
				'id' => $qb->createNamedParameter($id),
				'limit' => $qb->createNamedParameter($limit, IQueryBuilder::PARAM_INT),
				'downloads' => $qb->createNamedParameter($downloads, IQueryBuilder::PARAM_INT),
			])
			->executeStatement();
		$this->limitIds[] = $id;
	}

	/**
	 * @return array<string, array{limit: int, downloads: int}>
	 */
	private function getLimits(): array {
		$qb = $this->connection->getQueryBuilder();
		$rows = $qb->select('*')
			->from('shares_limits')
			->where($qb->expr()->in('id', $qb->createNamedParameter($this->limitIds, IQueryBuilder::PARAM_STR_ARRAY)))
			->executeQuery()
			->fetchAllAssociative();

		$limits = [];
		foreach ($rows as $row) {
			$limits[$row['id']] = ['limit' => (int)$row['limit'], 'downloads' => (int)$row['downloads']];
		}
		ksort($limits);
		return $limits;
	}

	public function testLimitsAreKeyedByTheFullShareId(): void {
		$linkId = $this->insertShare(IShare::TYPE_LINK, 'file', $this->prefix . 'link');
		$this->insertLimit($this->prefix . 'link', 3, 1);
		$mailId = $this->insertShare(IShare::TYPE_EMAIL, 'file', $this->prefix . 'mail');
		$this->insertLimit($this->prefix . 'mail', 5, 2);
		$this->insertShare(IShare::TYPE_LINK, 'folder', $this->prefix . 'folder');
		$this->insertLimit($this->prefix . 'folder', 1, 0);
		$this->insertLimit($this->prefix . 'deleted', 1, 0);
		$this->insertLimit('ocinternal:' . PHP_INT_MAX, 4, 0);
		$this->limitIds[] = 'ocinternal:' . $linkId;
		$this->limitIds[] = 'ocMailShare:' . $mailId;

		$migration = new Version6000Date20261202120000($this->connection);
		$migration->postSchemaChange($this->createStub(IOutput::class), fn () => null, []);

		$expected = [
			'ocMailShare:' . $mailId => ['limit' => 5, 'downloads' => 2],
			'ocinternal:' . $linkId => ['limit' => 3, 'downloads' => 1],
			'ocinternal:' . PHP_INT_MAX => ['limit' => 4, 'downloads' => 0],
		];
		ksort($expected);
		$this->assertSame($expected, $this->getLimits());
	}
}
