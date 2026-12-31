<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Db;

use OCP\AppFramework\Db\Entity;

/**
 * A Meeting (CONTEXT.md) its Secretario de actas records: its title and the rest of the header
 * they typed (place, who presides, Asistentes, «Se excusan» and the Tabla, each possibly empty;
 * a list one item per line), its Destination's folder (by file id), its state, when it started, when its recording
 * page last answered (its heartbeat, where an Interrumpida one was cut), the last cut its Secretario was reminded of, when it ended, its Acta's file and when that file was saved, and when and by
 * whom it was Finalizada. Its Recording and Transcript are files in the Recordings account's home (ADR 0005), never
 * columns here.
 *
 * @method string getSecretary()
 * @method void setSecretary(string $secretary)
 * @method string getTitle()
 * @method void setTitle(string $title)
 * @method ?string getPlace()
 * @method void setPlace(string $place)
 * @method ?string getPresides()
 * @method void setPresides(string $presides)
 * @method ?string getAttendees()
 * @method void setAttendees(string $attendees)
 * @method ?string getExcused()
 * @method void setExcused(string $excused)
 * @method ?string getTabla()
 * @method void setTabla(string $tabla)
 * @method int getFolder()
 * @method void setFolder(int $folder)
 * @method string getState()
 * @method void setState(string $state)
 * @method int getStartedAt()
 * @method void setStartedAt(int $startedAt)
 * @method ?int getHeartbeatAt()
 * @method void setHeartbeatAt(int $heartbeatAt)
 * @method ?int getRemindedCut()
 * @method void setRemindedCut(int $remindedCut)
 * @method ?int getEndedAt()
 * @method void setEndedAt(?int $endedAt)
 * @method ?int getActaFile()
 * @method void setActaFile(?int $actaFile)
 * @method ?int getReadyAt()
 * @method void setReadyAt(?int $readyAt)
 * @method ?int getFinalizedAt()
 * @method void setFinalizedAt(int $finalizedAt)
 * @method ?string getFinalizedBy()
 * @method void setFinalizedBy(string $finalizedBy)
 * @method ?string getMuted()
 * @method void setMuted(string $muted)
 */
class Meeting extends Entity {
	public const RECORDING = 'recording';
	/** Its Secretario paused it: nothing is captured until they resume it. */
	public const PAUSED = 'paused';
	/** Interrumpida (CONTEXT.md): while it was recording or paused, its recording page fell silent or its Secretario de actas stopped using «IA»; its Pieces stay. */
	public const INTERRUPTED = 'interrupted';
	public const TRANSCRIBING = 'transcribing';
	/** Every Piece is settled: the Model writes its Acta (ActaRun). */
	public const WRITING = 'writing';
	/** Its Acta is saved in its Destination. */
	public const READY = 'ready';
	/** Its Recording and Transcript are gone; only its Acta's file remains. */
	public const FINALIZADA = 'finalizada';
	/** Finalizada by its Secretario de actas' «Finalizar». */
	public const BY_SECRETARY = 'secretary';
	/** Finalizada by the retention job, a day after its Acta was saved. */
	public const BY_RETENTION = 'retention';

	// Null until set: Entity writes only the fields a setter changed.
	protected ?string $secretary = null;
	protected ?string $title = null;
	protected ?string $place = null;
	protected ?string $presides = null;
	protected ?string $attendees = null;
	protected ?string $excused = null;
	protected ?string $tabla = null;
	protected ?int $folder = null;
	protected ?string $state = null;
	protected ?int $startedAt = null;
	protected ?int $heartbeatAt = null;
	protected ?int $remindedCut = null;
	protected ?int $endedAt = null;
	protected ?int $actaFile = null;
	protected ?int $readyAt = null;
	protected ?int $finalizedAt = null;
	protected ?string $finalizedBy = null;
	/** Its muted stretches, JSON: a list of [offset ms, duration ms or null while open, server time it began]. */
	protected ?string $muted = null;

	public function __construct() {
		$this->addType('folder', 'integer');
		$this->addType('startedAt', 'integer');
		$this->addType('heartbeatAt', 'integer');
		$this->addType('remindedCut', 'integer');
		$this->addType('endedAt', 'integer');
		$this->addType('actaFile', 'integer');
		$this->addType('readyAt', 'integer');
		$this->addType('finalizedAt', 'integer');
	}
}
