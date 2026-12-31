<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Access;

use OCA\Ia\AppInfo\Application;
use OCP\IAppConfig;

/**
 * The protected folders (ADR 0009): the team folders that «IA» doesn't read by itself, by their mount points
 * («Unidades/Dirección»), in the contract's `protected_folders`. No list and an empty one are the same: none is protected.
 */
class ProtectedFolders {
	private const LIST = 'protected_folders';

	public function __construct(
		private IAppConfig $appConfig,
	) {
	}

	/** @return list<string> the mount points, without a slash at either end */
	public function all(): array {
		$folders = array_filter($this->appConfig->getValueArray(Application::APP_ID, self::LIST), is_string(...));
		return array_values(array_map(static fn (string $folder): string => trim($folder, '/'), $folders));
	}

	/** Has the list read afresh: a job and TaskProcessing's worker keep app config from their start. */
	public function refresh(): void {
		$this->appConfig->clearCache();
	}
}
