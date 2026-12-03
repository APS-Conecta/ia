<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** @template-extends QBMapper<Destination> */
class DestinationMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'ia_destinations', Destination::class);
	}

	/**
	 * The person's Destinations, in the order they added them.
	 *
	 * @return list<Destination>
	 */
	public function byPerson(string $person): array {
		$query = $this->db->getQueryBuilder();
		$query->select('*')->from($this->getTableName())
			->where($query->expr()->eq('person', $query->createNamedParameter($person)))
			->orderBy('id');
		return $this->findEntities($query);
	}

	/**
	 * The person's Destination $id.
	 *
	 * @throws DoesNotExistException when there is none: another person's is none of theirs
	 */
	public function ofPerson(string $person, int $id): Destination {
		$query = $this->db->getQueryBuilder();
		$query->select('*')->from($this->getTableName())
			->where($query->expr()->eq('id', $query->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($query->expr()->eq('person', $query->createNamedParameter($person)));
		return $this->findEntity($query);
	}
}
