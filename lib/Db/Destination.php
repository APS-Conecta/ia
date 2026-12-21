<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Db;

use OCP\AppFramework\Db\Entity;

/**
 * A Destination (CONTEXT.md): a folder, by file id, where Actas are saved, shared by everyone who
 * can open it, with its name and, when it belongs to one, its team.
 *
 * @method int getFolder()
 * @method void setFolder(int $folder)
 * @method string getName()
 * @method void setName(string $name)
 * @method ?string getTeam()
 * @method void setTeam(?string $team)
 */
class Destination extends Entity {
	// Null until set: Entity writes only the fields a setter changed.
	protected ?int $folder = null;
	protected ?string $name = null;
	protected ?string $team = null;

	public function __construct() {
		$this->addType('folder', 'integer');
	}
}
