<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** @template-extends QBMapper<Question> */
class QuestionMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'ia_questions', Question::class);
	}

	/** @throws DoesNotExistException when there is none, or it is not $userId's; null for whoever's it is */
	public function byId(int $id, ?string $userId = null): Question {
		$query = $this->db->getQueryBuilder();
		$query->select('*')->from($this->getTableName())
			->where($query->expr()->eq('id', $query->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		if ($userId !== null) {
			$query->andWhere($query->expr()->eq('user_id', $query->createNamedParameter($userId)));
		}
		return $this->findEntity($query);
	}
}
