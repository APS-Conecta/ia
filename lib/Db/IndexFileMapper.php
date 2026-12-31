<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * The people's requests note files while a turn of the upkeep reads them, so a turn saves what it found out only while
 * nothing was noted since it took the row.
 *
 * @template-extends QBMapper<IndexFile>
 */
class IndexFileMapper extends QBMapper {
	/** Ids a query names at most. */
	private const IDS = 1000;

	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'ia_index_files', IndexFile::class);
	}

	/** Notes that something happened to the file or folder $fileId. */
	public function note(int $fileId): void {
		if (!$this->noteAgain($fileId) && !$this->add($fileId, IndexFile::NOTED)) {
			// Another request added it in between.
			$this->noteAgain($fileId);
		}
	}

	private function noteAgain(int $fileId): bool {
		$query = $this->db->getQueryBuilder();
		return $query->update($this->getTableName())
			->set('noted', $query->func()->add('noted', $query->expr()->literal(1, IQueryBuilder::PARAM_INT)))
			->set('state', $query->createNamedParameter(IndexFile::NOTED, IQueryBuilder::PARAM_INT))
			->where($query->expr()->eq('file_id', $query->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)))
			->executeStatement() !== 0;
	}

	/** Adds $fileId unless it is there: a failed insert would end the transaction of the request it runs in. */
	private function add(int $fileId, int $state, ?string $etag = null, ?string $reason = null): bool {
		return $this->db->insertIgnoreConflict($this->getTableName(), ['file_id' => $fileId, 'state' => $state, 'etag' => $etag, 'reason' => $reason]) !== 0;
	}

	public function byFile(int $fileId): ?IndexFile {
		$query = $this->db->getQueryBuilder();
		$query->select('*')->from($this->getTableName())
			->where($query->expr()->eq('file_id', $query->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)));
		return $this->findEntities($query)[0] ?? null;
	}

	/** @return list<IndexFile> those in $state, oldest first */
	public function inState(int $state): array {
		$query = $this->db->getQueryBuilder();
		$query->select('*')->from($this->getTableName())
			->where($query->expr()->eq('state', $query->createNamedParameter($state, IQueryBuilder::PARAM_INT)))
			->orderBy('id');
		return $this->findEntities($query);
	}

	/** @return array<int, list<int>> the files in line and the Unread files, by their state, without what is only noted: a turn has yet to say whether that is a document */
	public function byState(): array {
		$query = $this->db->getQueryBuilder();
		$rows = $query->select('file_id', 'state')->from($this->getTableName())
			->where($query->expr()->neq('state', $query->createNamedParameter(IndexFile::NOTED, IQueryBuilder::PARAM_INT)))
			->executeQuery();
		$files = [IndexFile::WAITING => [], IndexFile::NIGHT => [], IndexFile::UNREAD => []];
		while (($row = $rows->fetch()) !== false) {
			$files[(int)$row['state']][] = (int)$row['file_id'];
		}
		$rows->closeCursor();
		return $files;
	}

	/**
	 * @param list<int> $fileIds
	 * @return list<int> the Unread files among them, one that something happened to since included: a turn has yet to say what
	 */
	public function unread(array $fileIds): array {
		$unread = [];
		foreach (array_chunk($fileIds, self::IDS) as $some) {
			$query = $this->db->getQueryBuilder();
			$rows = $query->select('file_id')->from($this->getTableName())
				->where($query->expr()->in('file_id', $query->createNamedParameter($some, IQueryBuilder::PARAM_INT_ARRAY)))
				->andWhere($query->expr()->isNotNull('reason'))
				->executeQuery();
			array_push($unread, ...array_map(intval(...), $rows->fetchAll(\PDO::FETCH_COLUMN)));
			$rows->closeCursor();
		}
		return $unread;
	}

	/** Puts every Unread file back in line, to be read by day too, as if the reader had never been asked for it. */
	public function readAgain(): void {
		$query = $this->db->getQueryBuilder();
		$query->update($this->getTableName())
			->set('noted', $query->func()->add('noted', $query->expr()->literal(1, IQueryBuilder::PARAM_INT)))
			->set('state', $query->createNamedParameter(IndexFile::WAITING, IQueryBuilder::PARAM_INT))
			->set('etag', $query->createNamedParameter(null))
			->set('reason', $query->createNamedParameter(null))
			->where($query->expr()->eq('state', $query->createNamedParameter(IndexFile::UNREAD, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	/** The next file to read, those for Off hours only when $offHours and after the rest, or null. */
	public function next(bool $offHours): ?IndexFile {
		$query = $this->db->getQueryBuilder();
		$query->select('*')->from($this->getTableName())
			->where($query->expr()->in('state', $query->createNamedParameter($offHours ? [IndexFile::WAITING, IndexFile::NIGHT] : [IndexFile::WAITING], IQueryBuilder::PARAM_INT_ARRAY)))
			->orderBy('tried')->addOrderBy('state')->addOrderBy('id')
			->setMaxResults(1);
		return $this->findEntities($query)[0] ?? null;
	}

	/**
	 * Puts the file $fileId, whose version is $etag, in line in $state; one the reader was already asked for at that
	 * version goes back to where it was.
	 */
	public function lineUp(int $fileId, string $etag, int $state): void {
		$row = $this->byFile($fileId);
		if ($row === null) {
			$this->add($fileId, $state);
		} elseif ($row->getEtag() === $etag) {
			$this->asked($fileId, $row, $etag, $row->getReason());
		} elseif ($row->getState() !== IndexFile::WAITING) {
			$this->change($row, ['state' => $state, 'etag' => null, 'reason' => null]);
		}
	}

	/**
	 * Keeps that the reader was asked for the version $etag in vain: an Unread file with its $reason, or without one a
	 * scan that waits for Off hours. $row is what there was of the file before it was asked.
	 */
	public function asked(int $fileId, ?IndexFile $row, string $etag, ?string $reason): void {
		$state = $reason === null ? IndexFile::NIGHT : IndexFile::UNREAD;
		if ($row === null) {
			$this->add($fileId, $state, $etag, $reason);
		} else {
			$this->change($row, ['state' => $state, 'etag' => $etag, 'reason' => $reason]);
		}
	}

	/** Records that $row is taken to be read at $time, a Unix time. */
	public function tried(IndexFile $row, int $time): void {
		$this->change($row, ['tried' => $time]);
	}

	/** @param array<string, int|string|null> $values by column */
	private function change(IndexFile $row, array $values): void {
		$query = $this->db->getQueryBuilder();
		$query->update($this->getTableName());
		foreach ($values as $column => $value) {
			$query->set($column, $query->createNamedParameter($value, is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR));
		}
		$query->where($query->expr()->eq('id', $query->createNamedParameter($row->getId(), IQueryBuilder::PARAM_INT)))
			->andWhere($query->expr()->eq('noted', $query->createNamedParameter($row->getNoted(), IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	/** Forgets $row, with nothing left to do about it, unless it was noted or put in line since it was read. */
	public function done(?IndexFile $row): void {
		if ($row === null) {
			return;
		}
		$query = $this->db->getQueryBuilder();
		$query->delete($this->getTableName())
			->where($query->expr()->eq('id', $query->createNamedParameter($row->getId(), IQueryBuilder::PARAM_INT)))
			->andWhere($query->expr()->eq('noted', $query->createNamedParameter($row->getNoted(), IQueryBuilder::PARAM_INT)))
			->andWhere($query->expr()->eq('state', $query->createNamedParameter($row->getState(), IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}
}
