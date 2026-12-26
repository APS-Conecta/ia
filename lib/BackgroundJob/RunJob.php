<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\BackgroundJob;

use OCA\Ia\Model\ModelSwitch;
use OCA\Ia\Run\Runs;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\BackgroundJob\TimedJob;

/**
 * The run engine's tick, every scheduler interval: 5 minutes (gestion-aio#162, Limits). It asks for the Model switch's job
 * too while that has work left, and puts the index's job in line again: Nextcloud holds a job that a restart cut for 12 hours.
 */
class RunJob extends TimedJob {
	public const INTERVAL = 5 * 60;

	public function __construct(
		ITimeFactory $time,
		private Runs $runs,
		private ModelSwitch $switch,
		private IJobList $jobs,
	) {
		parent::__construct($time);
		$this->setInterval(self::INTERVAL);
	}

	protected function run($argument): void {
		$this->switch->schedule();
		$this->runs->tick();
		$this->jobs->add(IndexJob::class);
	}
}
