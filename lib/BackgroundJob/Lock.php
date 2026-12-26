<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\BackgroundJob;

use OCP\ITempManager;

/**
 * Keeps two processes from the same long work at once. A lock on a file, not one of Nextcloud's: the system
 * gives it back when a restart kills its holder.
 */
class Lock {
	public function __construct(
		private ITempManager $temp,
	) {
	}

	/**
	 * The one hold on the work $name, given back when the caller lets go of it, or null while another has it.
	 *
	 * @return ?resource
	 */
	public function take(string $name) {
		$file = fopen($this->temp->getTempBaseDir() . "/ia-$name", 'c');
		return flock($file, LOCK_EX | LOCK_NB) ? $file : null;
	}
}
