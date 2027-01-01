<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Access;

use OCA\Ia\Forbidden;
use OCA\Ia\Refused;
use OCA\Ia\ResponseDefinitions;
use OCA\Ia\Settings\Settings;
use OCA\Ia\Unavailable;
use OCP\AppFramework\Db\DoesNotExistException;

/**
 * «Carpetas» of «Configuración» (ADR 0009): the team folders a person can open, and who protects or allows each. A
 * team's folder is its jefatura's, as the contract names it (Settings::escribaTeams); Dirección is responsible for its own
 * and Subdirección's (kind `equipo` there) and for those of no team, and both change any. To someone who can't open a
 * folder, there is none. A Question's person picks from the same ones, and is told which were left out (split, ADR 0008).
 *
 * @psalm-import-type IaTeamFolder from ResponseDefinitions
 */
class TeamFolders {
	public function __construct(
		private Access $access,
		private ProtectedFolders $protected,
		private Settings $settings,
	) {
	}

	/** @return list<IaTeamFolder> those $userId can open now, by path */
	public function visible(string $userId): array {
		$teams = [];
		foreach ($this->settings->escribaTeams() as $team) {
			$teams[trim($team['folder'], '/')] = $team;
		}
		$manager = $this->settings->isManager($userId);
		// Read afresh: another person may have just changed it.
		$this->protected->refresh();
		$protected = $this->protected->all();
		$folders = [];
		foreach ($this->access->teamFoldersOf($userId) as $id => $path) {
			$team = $teams[$path] ?? null;
			$always = $path === Access::RECURSOS_HUMANOS;
			$folders[] = [
				'id' => $id,
				'path' => $path,
				'responsible' => $always ? null : ($team === null || $team['kind'] === 'equipo' ? 'Dirección' : 'Jefatura de ' . preg_replace('#^.*/#', '', $path)),
				'protected' => $always || in_array($path, $protected, true),
				'manages' => !$always && ($manager || ($team['jefatura'] ?? null) === $userId),
			];
		}
		usort($folders, static fn (array $a, array $b): int => mb_strtolower($a['path']) <=> mb_strtolower($b['path']));
		return $folders;
	}

	/**
	 * The same folders, by path: those that «IA» uses, by their ids, and those left out of all that it does by itself, the
	 * protected ones and «Recursos Humanos».
	 *
	 * @return array{used: array<int, string>, leftOut: list<string>}
	 */
	public function split(string $userId): array {
		$folders = $this->visible($userId);
		return [
			'used' => array_column(array_filter($folders, static fn (array $folder): bool => !$folder['protected']), 'path', 'id'),
			'leftOut' => array_column(array_filter($folders, static fn (array $folder): bool => $folder['protected']), 'path'),
		];
	}

	/**
	 * Protects the team folder $id, or allows it.
	 *
	 * @return list<IaTeamFolder> the folders $userId sees now
	 * @throws DoesNotExistException when $userId can open no team folder $id
	 * @throws Refused for the «Recursos Humanos» folder
	 * @throws Forbidden unless $userId changes it
	 * @throws Unavailable while somebody else's change takes too long
	 */
	public function change(string $userId, int $id, bool $protect): array {
		$folder = array_column($this->visible($userId), null, 'id')[$id] ?? throw new DoesNotExistException('no team folder');
		if ($folder['responsible'] === null) {
			throw new Refused(Access::RECURSOS_HUMANOS_REFUSED);
		}
		if (!$folder['manages']) {
			throw new Forbidden('Esta carpeta la cambian solo quien responde por ella, Dirección y Subdirección.');
		}
		$this->protected->change($folder['path'], $protect);
		return $this->visible($userId);
	}
}
