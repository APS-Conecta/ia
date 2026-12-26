<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\BackgroundJob;

use OCA\Ia\Search\Upkeep;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

/** A turn of the index's upkeep (Upkeep::turn), in a job of its own: a scan takes longer than a tick. */
class IndexJob extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private Upkeep $upkeep,
	) {
		parent::__construct($time);
		$this->setInterval(RunJob::INTERVAL);
	}

	protected function run($argument): void {
		$this->upkeep->turn();
	}
}
