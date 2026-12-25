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

/**
 * A Bulletin's length and instructions (APS-Conecta/ia#149). One made before them gets the defaults,
 * «normal» and none, which ask the Model for what it was asked until then.
 */
class Version000300Date20261225000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$bulletins = $schema->getTable('ia_bulletins');
		$bulletins->addColumn('length', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'normal']);
		$bulletins->addColumn('instructions', Types::TEXT, ['notnull' => false]);
		return $schema;
	}
}
