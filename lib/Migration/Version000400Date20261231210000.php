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

/** The team folders picked for a Topic (Question, APS-Conecta/ia#315); an earlier one has none, and is searched in all. */
class Version000400Date20261231210000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$questions = $schema->getTable('ia_questions');
		if ($questions->hasColumn('folders')) {
			return null;
		}
		$questions->addColumn('folders', Types::TEXT, ['notnull' => false]);
		return $schema;
	}
}
