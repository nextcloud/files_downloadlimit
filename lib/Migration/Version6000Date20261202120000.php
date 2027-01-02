<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_DownloadLimit\Migration;

use Closure;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use OCP\Share\IShare;

/**
 * Key the download limits by the full id of their share instead of its token
 */
class Version6000Date20261202120000 extends SimpleMigrationStep {
	public function __construct(
		private IDBConnection $connection,
	) {
	}

	#[\Override]
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$select = $this->connection->getQueryBuilder();
		$select->select('l.id')
			->selectAlias('s.id', 'share_id')
			->selectAlias('s.share_type', 'share_type')
			->from('shares_limits', 'l')
			->leftJoin('l', 'share', 's', $select->expr()->andX(
				$select->expr()->eq('s.token', 'l.id'),
				$select->expr()->in('s.share_type', $select->createNamedParameter([IShare::TYPE_LINK, IShare::TYPE_EMAIL], IQueryBuilder::PARAM_INT_ARRAY)),
				$select->expr()->eq('s.item_type', $select->createNamedParameter('file')),
			))
			// Full ids contain a colon, tokens never do
			->where($select->expr()->notLike('l.id', $select->createNamedParameter('%:%')));
		$rows = $select->executeQuery()->fetchAllAssociative();

		$update = $this->connection->getQueryBuilder();
		$update->update('shares_limits')
			->set('id', $update->createParameter('new_id'))
			->where($update->expr()->eq('id', $update->createParameter('old_id')));

		$delete = $this->connection->getQueryBuilder();
		$delete->delete('shares_limits')
			->where($delete->expr()->eq('id', $delete->createParameter('old_id')));

		$migrated = [];
		$this->connection->beginTransaction();
		try {
			foreach ($rows as $row) {
				$token = (string)$row['id'];
				if (isset($migrated[$token])) {
					continue;
				}
				$migrated[$token] = true;

				if ($row['share_id'] === null) {
					// Left behind by a deleted share or a token change
					$delete->setParameter('old_id', $token)
						->executeStatement();
					continue;
				}

				$providerId = (int)$row['share_type'] === IShare::TYPE_EMAIL ? 'ocMailShare' : 'ocinternal';
				$update->setParameter('new_id', $providerId . ':' . $row['share_id'])
					->setParameter('old_id', $token)
					->executeStatement();
			}
			$this->connection->commit();
		} catch (\Throwable $e) {
			$this->connection->rollBack();
			throw $e;
		}
	}
}
