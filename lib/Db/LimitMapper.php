<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_DownloadLimit\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** @template-extends QBMapper<Limit> */
class LimitMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'shares_limits', Limit::class);
	}

	public function get(string $token): Limit {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($token)));

		return $this->findEntity($qb);
	}

	/**
	 * Count a download if downloads are left
	 *
	 * @return bool Whether the download was counted
	 */
	public function countDownload(string $id): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('downloads', $qb->func()->add('downloads', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id)))
			->andWhere($qb->expr()->lt('downloads', 'limit'));

		return $qb->executeStatement() === 1;
	}
}
