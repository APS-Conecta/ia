<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** @template-extends QBMapper<Meeting> */
class MeetingMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'ia_meetings', Meeting::class);
	}

	public function byId(int $id): ?Meeting {
		$query = $this->db->getQueryBuilder();
		$query->select('*')->from($this->getTableName())
			->where($query->expr()->eq('id', $query->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		try {
			return $this->findEntity($query);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/**
	 * The Meeting $id of the Secretario de actas $secretary.
	 *
	 * @throws DoesNotExistException when there is none: another person's is none of theirs
	 */
	public function ofSecretary(string $secretary, int $id): Meeting {
		$query = $this->db->getQueryBuilder();
		$query->select('*')->from($this->getTableName())
			->where($query->expr()->eq('id', $query->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($query->expr()->eq('secretary', $query->createNamedParameter($secretary)));
		return $this->findEntity($query);
	}

	/** The Meeting the Secretario de actas $secretary is recording or has paused, if any: one at most. */
	public function running(string $secretary): ?Meeting {
		$query = $this->db->getQueryBuilder();
		$query->select('*')->from($this->getTableName())
			->where($query->expr()->eq('secretary', $query->createNamedParameter($secretary)))
			->andWhere($query->expr()->in('state', $query->createNamedParameter([Meeting::RECORDING, Meeting::PAUSED], IQueryBuilder::PARAM_STR_ARRAY)))
			->setMaxResults(1);
		try {
			return $this->findEntity($query);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/**
	 * The Meetings being recorded or paused whose recording page last answered at $before or earlier.
	 *
	 * @return list<Meeting>
	 */
	public function silentSince(int $before): array {
		$query = $this->db->getQueryBuilder();
		$query->select('*')->from($this->getTableName())
			->where($query->expr()->in('state', $query->createNamedParameter([Meeting::RECORDING, Meeting::PAUSED], IQueryBuilder::PARAM_STR_ARRAY)))
			->andWhere($query->expr()->lte('heartbeat_at', $query->createNamedParameter($before, IQueryBuilder::PARAM_INT)));
		return $this->findEntities($query);
	}

	/**
	 * The Interrumpida Meetings, the one cut longest ago first.
	 *
	 * @return list<Meeting>
	 */
	public function interrupted(): array {
		$query = $this->db->getQueryBuilder();
		$query->select('*')->from($this->getTableName())
			->where($query->expr()->eq('state', $query->createNamedParameter(Meeting::INTERRUPTED)))
			->orderBy('heartbeat_at', 'ASC')
			->addOrderBy('id', 'ASC');
		return $this->findEntities($query);
	}

	/**
	 * The Meetings whose Acta was saved at $time or before and that are not Finalizada yet.
	 *
	 * @return list<Meeting>
	 */
	public function readySince(int $time): array {
		$query = $this->db->getQueryBuilder();
		$query->select('*')->from($this->getTableName())
			->where($query->expr()->eq('state', $query->createNamedParameter(Meeting::READY)))
			->andWhere($query->expr()->lte('ready_at', $query->createNamedParameter($time, IQueryBuilder::PARAM_INT)));
		return $this->findEntities($query);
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
