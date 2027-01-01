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

/** The Document types that a person corrected (CorrectedTypes, APS-Conecta/ia#323). */
class Version000400Date20270101010000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if ($schema->hasTable('ia_corrected_types')) {
			return null;
		}
		$types = $schema->createTable('ia_corrected_types');
		$types->addColumn('file_id', Types::BIGINT, ['notnull' => true]);
		$types->addColumn('type', Types::STRING, ['notnull' => true, 'length' => 32]);
		$types->setPrimaryKey(['file_id']);
		return $schema;
	}
}
