<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** What the index of passages has left to do, file by file (IndexFile, APS-Conecta/ia#212). It starts empty: the next night's comparison fills it. */
class Version000300Date20261226000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if ($schema->hasTable('ia_index_files')) {
			return null;
		}
		$files = $schema->createTable('ia_index_files');
		$files->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
		$files->addColumn('file_id', Types::BIGINT, ['notnull' => true]);
		$files->addColumn('state', Types::SMALLINT, ['notnull' => true]);
		$files->addColumn('noted', Types::INTEGER, ['notnull' => true, 'default' => 1]);
		// As long as the file cache's own.
		$files->addColumn('etag', Types::STRING, ['notnull' => false, 'length' => 40]);
		$files->addColumn('reason', Types::STRING, ['notnull' => false, 'length' => 255]);
		$files->addColumn('tried', Types::BIGINT, ['notnull' => true, 'default' => 0]);
		$files->setPrimaryKey(['id']);
		$files->addUniqueIndex(['file_id'], 'ia_index_files_file');
		$files->addIndex(['state', 'tried'], 'ia_index_files_line');
		return $schema;
	}
}
