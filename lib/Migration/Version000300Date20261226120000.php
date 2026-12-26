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

/** The Questions of «Buscar en documentos», each with its Answer (Question, APS-Conecta/ia#214). */
class Version000300Date20261226120000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if ($schema->hasTable('ia_questions')) {
			return null;
		}
		$questions = $schema->createTable('ia_questions');
		$questions->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
		$questions->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
		$questions->addColumn('question', Types::TEXT, ['notnull' => true]);
		$questions->addColumn('searched', Types::TEXT, ['notnull' => true]);
		$questions->addColumn('sources', Types::TEXT, ['notnull' => true]);
		$questions->addColumn('answer', Types::TEXT, ['notnull' => false]);
		$questions->addColumn('asked_at', Types::BIGINT, ['notnull' => true]);
		$questions->setPrimaryKey(['id']);
		return $schema;
	}
}
