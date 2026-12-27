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

/** When a person erased a Topic, until it is deleted (Question, APS-Conecta/ia#216). */
class Version000300Date20261226230000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$questions = $schema->getTable('ia_questions');
		if ($questions->hasColumn('erased_at')) {
			return null;
		}
		$questions->addColumn('erased_at', Types::BIGINT, ['notnull' => false]);
		return $schema;
	}
}
