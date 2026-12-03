<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Escriba;

use OCA\Ia\Db\Meeting;
use OCA\Ia\Refused;

/** A start refused because its Secretario de actas is still recording $meeting, or has it paused. */
class StillRecording extends Refused {
	public function __construct(
		public readonly Meeting $meeting,
	) {
		parent::__construct('Ya estás grabando «' . $meeting->getTitle() . '». Termínala antes de comenzar otra.');
	}
}
