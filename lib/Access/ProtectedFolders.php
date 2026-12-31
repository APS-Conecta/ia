<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Access;

use OCA\Ia\AppInfo\Application;
use OCA\Ia\BackgroundJob\Lock;
use OCA\Ia\Unavailable;
use OCP\IAppConfig;

/**
 * The protected folders (ADR 0009): the team folders that «IA» doesn't read by itself, by their mount points
 * («Unidades/Dirección»), in the contract's `protected_folders`. No list and an empty one are the same: none is protected.
 * The installer, though, writes the list where there is none, so an empty one stays.
 */
class ProtectedFolders {
	private const LIST = 'protected_folders';
	/** Seconds a change waits for another. */
	private const WAIT = 5;

	public function __construct(
		private IAppConfig $appConfig,
		private Lock $lock,
	) {
	}

	/** @return list<string> the mount points, without a slash at either end */
	public function all(): array {
		return array_values(array_map(static fn (string $folder): string => trim($folder, '/'), $this->appConfig->getValueArray(Application::APP_ID, self::LIST)));
	}

	/**
	 * Puts the folder at the mount point $folder on the list, or takes it off, and leaves the rest of it as it is.
	 *
	 * @throws Unavailable when another change goes on for WAIT seconds
	 */
	public function change(string $folder, bool $protect): void {
		// Held until this returns: of two changes made at once, each on the list both read, one would be lost.
		for ($until = microtime(true) + self::WAIT; ($lock = $this->lock->take('protected-folders')) === null; usleep(20_000)) {
			if (microtime(true) > $until) {
				throw new Unavailable('Otra persona está cambiando las carpetas. Inténtalo de nuevo.');
			}
		}
		$this->refresh();
		$folders = $this->all();
		if (in_array($folder, $folders, true) !== $protect) {
			$this->appConfig->setValueArray(Application::APP_ID, self::LIST, $protect ? [...$folders, $folder] : array_values(array_diff($folders, [$folder])));
		}
	}

	/** Has the list read afresh: a job and TaskProcessing's worker keep app config from their start. */
	public function refresh(): void {
		$this->appConfig->clearCache();
	}
}
