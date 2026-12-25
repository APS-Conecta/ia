<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Db;

use OCP\AppFramework\Db\Entity;

/**
 * A Bulletin (CONTEXT.md): owned by its Editor group, read by its Reader groups. Sources and
 * Readers are JSON lists; the schedule is «daily», «weekly:N», «monthly:N» or «sources»
 * (Bulletin\Schedule).
 *
 * @method string getName()
 * @method void setName(string $name)
 * @method string getEditorGroup()
 * @method void setEditorGroup(string $editorGroup)
 * @method string getSources()
 * @method void setSources(string $sources)
 * @method string getReaders()
 * @method void setReaders(string $readers)
 * @method bool getReadsAsIa()
 * @method void setReadsAsIa(bool $readsAsIa)
 * @method string getSchedule()
 * @method void setSchedule(string $schedule)
 * @method string getNext()
 * @method void setNext(string $next)
 * @method string|null getFingerprint()
 * @method void setFingerprint(?string $fingerprint)
 * @method string getLength()
 * @method void setLength(string $length)
 * @method string|null getInstructions()
 * @method void setInstructions(?string $instructions)
 */
class Bulletin extends Entity {
	// Null until set: Entity writes only the fields a setter changed.
	protected ?string $name = null;
	protected ?string $editorGroup = null;
	protected ?string $sources = null;
	protected ?string $readers = null;
	/** Whether its Run reads its Sources as the IA account (ADR 0007), off until an Editor marks it. */
	protected ?bool $readsAsIa = null;
	protected ?string $schedule = null;
	/** The earliest date (Y-m-d) its next Edition may be for: one Edition however many dates were missed. */
	protected ?string $next = null;
	/** The Sources' state its Editions are up to (Db\Changes), when it comes «cuando cambien sus fuentes». */
	protected ?string $fingerprint = null;
	/** Its Resumen's length, a key of EditionRun::LENGTHS; the column's default until an Editor chooses. */
	protected string $length = 'normal';
	/** What its Editors ask of the Resumen besides, null for nothing. */
	protected ?string $instructions = null;

	public function __construct() {
		$this->addType('readsAsIa', 'boolean');
	}
}
