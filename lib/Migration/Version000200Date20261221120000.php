<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Destinations become shared (APS-Conecta/ia#165): a Destination is a folder with a name and an
 * optional team, no longer a person's, and none is the default. Every personal Destination is
 * deleted; the Meetings and their Actas keep their folders.
 */
class Version000200Date20261221120000 extends SimpleMigrationStep {
	public function __construct(
		private IDBConnection $db,
	) {
	}

	public function preSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$this->db->getQueryBuilder()->delete('ia_destinations')->executeStatement();
	}

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$destinations = $schema->getTable('ia_destinations');
		// Each edit is guarded so the step can run again on a migrated schema.
		if ($destinations->hasIndex('ia_destinations_folder')) {
			$destinations->dropIndex('ia_destinations_folder');
		}
		foreach (['person', 'is_default'] as $column) {
			if ($destinations->hasColumn($column)) {
				$destinations->dropColumn($column);
			}
		}
		if (!$destinations->hasColumn('name')) {
			$destinations->addColumn('name', Types::STRING, ['notnull' => true, 'length' => 255]);
		}
		if (!$destinations->hasColumn('team')) {
			$destinations->addColumn('team', Types::STRING, ['notnull' => false, 'length' => 64]);
		}
		if (!$destinations->hasIndex('ia_destinations_shared_folder')) {
			$destinations->addUniqueIndex(['folder'], 'ia_destinations_shared_folder');
		}
		return $schema;
	}
}
