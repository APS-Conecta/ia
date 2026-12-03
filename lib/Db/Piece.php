<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Db;

use OCP\AppFramework\Db\Entity;

/**
 * A Piece (CONTEXT.md) of a Meeting's Recording: its sequence number, where it starts in recording
 * time and how long it lasts, in milliseconds, its state and the task that transcribes it. Its
 * audio and text are files in the Recordings account's home (ADR 0005), never columns here.
 *
 * @method int getMeetingId()
 * @method void setMeetingId(int $meetingId)
 * @method int getSequence()
 * @method void setSequence(int $sequence)
 * @method int getOffsetMs()
 * @method void setOffsetMs(int $offsetMs)
 * @method int getDurationMs()
 * @method void setDurationMs(int $durationMs)
 * @method string getState()
 * @method void setState(string $state)
 * @method int|null getTaskId()
 * @method void setTaskId(?int $taskId)
 */
class Piece extends Entity {
	public const TRANSCRIBING = 'transcribing';
	public const DONE = 'done';
	public const FAILED = 'failed';

	// Null until set: Entity writes only the fields a setter changed.
	protected ?int $meetingId = null;
	protected ?int $sequence = null;
	protected ?int $offsetMs = null;
	protected ?int $durationMs = null;
	protected ?string $state = null;
	protected ?int $taskId = null;

	public function __construct() {
		$this->addType('meetingId', 'integer');
		$this->addType('sequence', 'integer');
		$this->addType('offsetMs', 'integer');
		$this->addType('durationMs', 'integer');
		$this->addType('taskId', 'integer');
	}
}
