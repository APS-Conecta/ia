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

/** The topic of a Question that follows another (Question, APS-Conecta/ia#215). */
class Version000300Date20261226140000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$questions = $schema->getTable('ia_questions');
		if ($questions->hasColumn('topic')) {
			return null;
		}
		$questions->addColumn('topic', Types::BIGINT, ['notnull' => false]);
		return $schema;
	}
}
