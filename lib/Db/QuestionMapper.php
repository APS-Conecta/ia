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
	use ForgetsRows;

	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'ia_questions', Question::class);
	}

	/** @throws DoesNotExistException when there is none, or it is not $userId's or they erased its Topic; null for whoever's it is, erased or not */
	public function byId(int $id, ?string $userId = null): Question {
		$query = $this->db->getQueryBuilder();
		$query->select('*')->from($this->getTableName())
			->where($query->expr()->eq('id', $query->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		if ($userId !== null) {
			$query->andWhere($query->expr()->eq('user_id', $query->createNamedParameter($userId)));
		}
		$question = $this->findEntity($query);
		$opening = $userId === null || $question->getTopic() === null ? $question : $this->byId($question->getTopic());
		if ($userId !== null && $opening->getErasedAt() !== null) {
			throw new DoesNotExistException('Its topic was erased');
		}
		return $question;
	}

	/** @return list<Question> the Questions that opened $userId's Topics, but for those erased; the last asked first */
	public function topics(string $userId): array {
		$query = $this->db->getQueryBuilder();
		$query->select('*')->from($this->getTableName())
			->where($query->expr()->eq('user_id', $query->createNamedParameter($userId)))
			->andWhere($query->expr()->isNull('topic'))
			->andWhere($query->expr()->isNull('erased_at'))
			->orderBy('asked_at', 'DESC')
			->addOrderBy('id', 'DESC');
		return $this->findEntities($query);
	}

	/** @return list<array{topic: int, id: int}> $userId's follow-ups, each with its Topic, in the order asked */
	public function followUps(string $userId): array {
		$query = $this->db->getQueryBuilder();
		$query->select('topic', 'id')->from($this->getTableName())
			->where($query->expr()->eq('user_id', $query->createNamedParameter($userId)))
			->andWhere($query->expr()->isNotNull('topic'))
			->orderBy('id', 'ASC');
		$result = $query->executeQuery();
		$rows = array_map(static fn (array $row): array => array_map(intval(...), $row), $result->fetchAll());
		$result->closeCursor();
		return $rows;
	}

	/**
	 * The Topic $topic is asked again at $at: its 90 days start over.
	 *
	 * @throws DoesNotExistException when it was erased or deleted meanwhile
	 */
	public function renew(int $topic, int $at): void {
		$query = $this->db->getQueryBuilder();
		$renewed = $query->update($this->getTableName())
			->set('asked_at', $query->createNamedParameter($at, IQueryBuilder::PARAM_INT))
			->where($query->expr()->eq('id', $query->createNamedParameter($topic, IQueryBuilder::PARAM_INT)))
			->andWhere($query->expr()->isNull('erased_at'))
			->executeStatement();
		if ($renewed === 0) {
			throw new DoesNotExistException('Its topic was erased');
		}
	}

	/** Marks the Topics $topics as erased at $at. @param list<int> $topics */
	public function erase(array $topics, int $at): void {
		foreach (array_chunk($topics, 1000) as $chunk) {
			$query = $this->db->getQueryBuilder();
			$query->update($this->getTableName())
				->set('erased_at', $query->createNamedParameter($at, IQueryBuilder::PARAM_INT))
				->where($query->expr()->in('id', $query->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
				->executeStatement();
		}
	}

	/** Brings back those of $topics that $userId erased at $since or later. @param list<int> $topics @return int how many */
	public function restore(string $userId, array $topics, int $since): int {
		$restored = 0;
		foreach (array_chunk($topics, 1000) as $chunk) {
			$query = $this->db->getQueryBuilder();
			$restored += $query->update($this->getTableName())
				->set('erased_at', $query->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
				->where($query->expr()->in('id', $query->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
				->andWhere($query->expr()->eq('user_id', $query->createNamedParameter($userId)))
				->andWhere($query->expr()->gte('erased_at', $query->createNamedParameter($since, IQueryBuilder::PARAM_INT)))
				->executeStatement();
		}
		return $restored;
	}

	/** Deletes the Topics whose last Question was asked before $cutoff. @return list<int> the ids of their Questions */
	public function forgetAskedBefore(int $cutoff): array {
		return $this->forgetTopics(static fn (IQueryBuilder $query): string => $query->expr()->lt('asked_at', $query->createNamedParameter($cutoff, IQueryBuilder::PARAM_INT)));
	}

	/** Deletes the Topics erased before $cutoff. @return list<int> the ids of their Questions */
	public function forgetErasedBefore(int $cutoff): array {
		return $this->forgetTopics(static fn (IQueryBuilder $query): string => $query->expr()->lt('erased_at', $query->createNamedParameter($cutoff, IQueryBuilder::PARAM_INT)));
	}

	/** Deletes all of $userId's, erased or not. @return list<int> their ids */
	public function forgetPerson(string $userId): array {
		return $this->forgetWhere(static fn (IQueryBuilder $query): string => $query->expr()->eq('user_id', $query->createNamedParameter($userId)));
	}

	/**
	 * Deletes the Topics that $where picks by the Question that opened each. That one goes first: a follow-up asked at the
	 * same time (renew) either finds it gone or goes with it.
	 *
	 * @param callable(IQueryBuilder): string $where
	 * @return list<int> the ids of their Questions
	 */
	private function forgetTopics(callable $where): array {
		$topics = $this->forgetWhere(static fn (IQueryBuilder $query): string => (string)$query->expr()->andX($query->expr()->isNull('topic'), $where($query)));
		$followUps = array_map(
			fn (array $chunk): array => $this->forgetWhere(static fn (IQueryBuilder $query): string => $query->expr()->in('topic', $query->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY))),
			array_chunk($topics, 1000),
		);
		return array_merge($topics, ...$followUps);
	}
}
