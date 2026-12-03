<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** @template-extends QBMapper<Meeting> */
class MeetingMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'ia_meetings', Meeting::class);
	}

	/**
	 * The Meeting $id of the Secretario de actas $secretary.
	 *
	 * @throws \OCP\AppFramework\Db\DoesNotExistException when there is none: another person's is none of theirs
	 */
	public function ofSecretary(string $secretary, int $id): Meeting {
		$query = $this->db->getQueryBuilder();
		$query->select('*')->from($this->getTableName())
			->where($query->expr()->eq('id', $query->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($query->expr()->eq('secretary', $query->createNamedParameter($secretary)));
		return $this->findEntity($query);
	}

	/**
	 * The Meetings of the Secretario de actas $secretary, newest first.
	 *
	 * @return list<Meeting>
	 */
	public function bySecretary(string $secretary): array {
		$query = $this->db->getQueryBuilder();
		$query->select('*')->from($this->getTableName())
			->where($query->expr()->eq('secretary', $query->createNamedParameter($secretary)))
			->orderBy('started_at', 'DESC')
			->addOrderBy('id', 'DESC');
		return $this->findEntities($query);
	}
}
