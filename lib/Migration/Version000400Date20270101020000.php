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

/** What a Question that asks how many documents there are counts (Question, APS-Conecta/ia#325); an earlier one was searched. */
class Version000400Date20270101020000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$questions = $schema->getTable('ia_questions');
		if ($questions->hasColumn('counted')) {
			return null;
		}
		$questions->addColumn('counted', Types::TEXT, ['notnull' => false]);
		return $schema;
	}
}
