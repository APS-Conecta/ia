<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * The Bulletins' «reads as the IA account» flag (APS-Conecta/ia#147, ADR 0007): whether a
 * Bulletin's Run reads its Sources as the IA account instead of its Editor group's first member
 * who can open them.
 */
class Version000200Date20261217000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		// Off until an Editor marks the Bulletin: the column lands on the default the flag starts at.
		$schema->getTable('ia_bulletins')->addColumn('reads_as_ia', Types::BOOLEAN, ['notnull' => true, 'default' => false]);
		return $schema;
	}
}
