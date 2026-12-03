<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Db;

use OCP\AppFramework\Db\Entity;

/**
 * A Destination (CONTEXT.md): a folder, by file id, where a person's Actas are saved, and whether it
 * is their default one.
 *
 * @method string getPerson()
 * @method void setPerson(string $person)
 * @method int getFolder()
 * @method void setFolder(int $folder)
 * @method bool getIsDefault()
 * @method void setIsDefault(bool $isDefault)
 */
class Destination extends Entity {
	// Null until set: Entity writes only the fields a setter changed.
	protected ?string $person = null;
	protected ?int $folder = null;
	protected ?bool $isDefault = null;

	public function __construct() {
		$this->addType('folder', 'integer');
		$this->addType('isDefault', 'boolean');
	}
}
