<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Db;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** The Document types that a person corrected, by the file's id. They are few: whoever needs one reads them all. */
class CorrectedTypes {
	private const TABLE = 'ia_corrected_types';

	public function __construct(
		private IDBConnection $db,
	) {
	}

	/** @return array<int, string> the type of each corrected file, by its id */
	public function all(): array {
		$rows = $this->db->getQueryBuilder()->select('file_id', 'type')->from(self::TABLE)->executeQuery();
		$types = [];
		while (($row = $rows->fetch()) !== false) {
			$types[(int)$row['file_id']] = (string)$row['type'];
		}
		$rows->closeCursor();
		return $types;
	}

	public function keep(int $fileId, string $type): void {
		$this->db->setValues(self::TABLE, ['file_id' => $fileId], ['type' => $type]);
	}

	public function forget(int $fileId): void {
		$query = $this->db->getQueryBuilder();
		$query->delete(self::TABLE)
			->where($query->expr()->eq('file_id', $query->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}
}
