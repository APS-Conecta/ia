<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Db;

use OCP\AppFramework\Db\Entity;

/**
 * A Meeting (CONTEXT.md) its Secretario de actas records: its title, the folder its Acta goes to
 * (by file id), its state, when it started and when it ended, and its Acta's file and when that file
 * was saved. Its Recording and Transcript are files in the Recordings account's home (ADR 0005),
 * never columns here.
 *
 * @method string getSecretary()
 * @method void setSecretary(string $secretary)
 * @method string getTitle()
 * @method void setTitle(string $title)
 * @method int getFolder()
 * @method void setFolder(int $folder)
 * @method string getState()
 * @method void setState(string $state)
 * @method int getStartedAt()
 * @method void setStartedAt(int $startedAt)
 * @method ?int getEndedAt()
 * @method void setEndedAt(?int $endedAt)
 * @method ?int getActaFile()
 * @method void setActaFile(?int $actaFile)
 * @method ?int getReadyAt()
 * @method void setReadyAt(?int $readyAt)
 */
class Meeting extends Entity {
	public const RECORDING = 'recording';
	/** Its Secretario paused it: nothing is captured until they resume it. */
	public const PAUSED = 'paused';
	public const TRANSCRIBING = 'transcribing';
	/** Every Piece is settled: the Model writes its Acta (ActaRun). */
	public const WRITING = 'writing';
	/** Its Acta is saved in its folder. */
	public const READY = 'ready';

	// Null until set: Entity writes only the fields a setter changed.
	protected ?string $secretary = null;
	protected ?string $title = null;
	protected ?int $folder = null;
	protected ?string $state = null;
	protected ?int $startedAt = null;
	protected ?int $endedAt = null;
	protected ?int $actaFile = null;
	protected ?int $readyAt = null;

	public function __construct() {
		$this->addType('folder', 'integer');
		$this->addType('startedAt', 'integer');
		$this->addType('endedAt', 'integer');
		$this->addType('actaFile', 'integer');
		$this->addType('readyAt', 'integer');
	}
}
