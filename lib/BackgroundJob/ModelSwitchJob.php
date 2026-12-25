<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\BackgroundJob;

use OCA\Ia\Model\ModelSwitch;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;

/** The Model switch's work (ModelSwitch::run), in a job of its own: a download takes longer than a tick. */
class ModelSwitchJob extends QueuedJob {
	public function __construct(
		ITimeFactory $time,
		private ModelSwitch $switch,
	) {
		parent::__construct($time);
	}

	protected function run($argument): void {
		$this->switch->run();
	}
}
