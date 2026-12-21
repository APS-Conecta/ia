<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Escriba;

use OCA\Ia\Access\Access;
use OCA\Ia\Action\Actions;
use OCA\Ia\Db\Destination;
use OCA\Ia\Db\DestinationMapper;
use OCA\Ia\Forbidden;
use OCA\Ia\Refused;
use OCA\Ia\ResponseDefinitions;
use OCA\Ia\Settings\Settings;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\Exception;
use OCP\Files\Node;
use OCP\IGroupManager;

/**
 * The Destinations (spec ia#160): the folders the Actas go to, shared by everyone who can open
 * them. A person sees the ones whose folder they can open and starts a Meeting only in one they
 * can create files in; admins add and remove them. A team's Destination comes from the installer's
 * contract (Settings::escribaTeams): «IA» creates it the first time it sees the team, and a removed
 * one stays removed.
 *
 * @psalm-import-type IaDestination from ResponseDefinitions
 */
class Destinations {
	public const NOT_A_DESTINATION = 'Elige un destino donde puedas guardar el acta.';

	public function __construct(
		private DestinationMapper $destinations,
		private Access $access,
		private Settings $settings,
		private IGroupManager $groups,
	) {
	}

	/**
	 * The Destinations whose folder $userId can open, in the order they were added.
	 *
	 * @return list<IaDestination>
	 */
	public function visible(string $userId): array {
		$this->createTeamDestinations();
		$teams = $this->settings->escribaTeams();
		$managesAll = $this->managesAll($userId);
		$shown = [];
		foreach ($this->destinations->all() as $destination) {
			$folder = $this->access->node($userId, $destination->getFolder(), 'folder');
			if ($folder !== null) {
				$shown[] = $this->view($userId, $destination, $folder, $teams, $managesAll);
			}
		}
		return $shown;
	}

	/**
	 * Makes the folder $folder a Destination, named after it; a folder that already is one is that
	 * Destination, unchanged.
	 *
	 * @return array{destination: IaDestination, created: bool}
	 * @throws Forbidden unless $userId is an admin of «IA»
	 * @throws Refused for a folder they can't open or create files in, or one in the «Recursos Humanos» folder
	 */
	public function add(string $userId, int $folder): array {
		$this->admin($userId);
		$node = $this->access->chosen($userId, $folder, 'folder');
		$teams = $this->settings->escribaTeams();
		if ($node === null) {
			throw new Refused(Actions::NO_FOLDER);
		}
		if (!$node->isCreatable()) {
			throw new Refused('Elige una carpeta donde puedas crear archivos.');
		}
		$destination = $this->destinations->ofFolder($folder);
		if ($destination !== null) {
			return ['destination' => $this->view($userId, $destination, $node, $teams, true), 'created' => false];
		}
		$destination = new Destination();
		$destination->setFolder($folder);
		$destination->setName($node->getName());
		$destination->setTeam($this->teamAt($this->access->path($userId, $node), $teams));
		$this->destinations->insert($destination);
		return ['destination' => $this->view($userId, $destination, $node, $teams, true), 'created' => true];
	}

	/**
	 * Removes the Destination $id; the Actas in its folder stay.
	 *
	 * @return list<IaDestination> the Destinations $userId sees now
	 * @throws Forbidden unless $userId is an admin of «IA»
	 * @throws DoesNotExistException when there is none
	 */
	public function remove(string $userId, int $id): array {
		$this->admin($userId);
		$this->destinations->delete($this->destinations->one($id));
		return $this->visible($userId);
	}

	/**
	 * Checks that $folder is a Destination in which $userId can create files.
	 *
	 * @throws Refused when it is not, or in the «Recursos Humanos» folder, or they can't open it
	 */
	public function writable(string $userId, int $folder): void {
		$node = $this->access->chosen($userId, $folder, 'folder');
		if ($node === null) {
			throw new Refused(Actions::NO_FOLDER);
		}
		if (!$node->isCreatable() || $this->destinations->ofFolder($folder) === null) {
			throw new Refused(self::NOT_A_DESTINATION);
		}
	}

	/** @throws Forbidden unless $userId is an admin of «IA» */
	private function admin(string $userId): void {
		if (!$this->access->admin($userId)) {
			throw new Forbidden('Solo quien administra «IA» cambia los destinos.');
		}
	}

	/** Creates the Destination of each team in the contract that «IA» has not seen yet, once. */
	private function createTeamDestinations(): void {
		$seen = $this->settings->teamsSeen();
		// The ids are read from the teams, not their keys: PHP turns a key of only digits into an int.
		foreach ($this->settings->escribaTeams() as $team) {
			$id = $team['id'];
			// The jefatura's Files reach the team's folder; without them it is tried again next time.
			$folder = in_array($id, $seen, true) ? null : $this->access->mounted($team['jefatura'], $team['folder']);
			if ($folder === null) {
				continue;
			}
			$destination = $this->destinations->ofFolder($folder->getId());
			if ($destination === null) {
				$destination = new Destination();
				$destination->setFolder($folder->getId());
				$destination->setName($team['name']);
				$destination->setTeam($id);
				try {
					$this->destinations->insert($destination);
				} catch (Exception $e) {
					// A concurrent listing created it first.
					if ($e->getReason() !== Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
						throw $e;
					}
				}
			} elseif ($destination->getTeam() === null) {
				$destination->setTeam($id);
				$this->destinations->update($destination);
			}
			$this->settings->seeTeam($id);
		}
	}

	/** Whether $userId manages every Destination: an admin of «IA», or a member of a manager group of the contract. */
	private function managesAll(string $userId): bool {
		if ($this->access->admin($userId)) {
			return true;
		}
		foreach ($this->settings->escribaManagers() as $group) {
			if ($this->groups->isInGroup($userId, $group)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The id of the team whose folder is, or holds, the folder at $path as an admin finds it.
	 *
	 * @param array<string, array{id: string, folder: string}> $teams
	 */
	private function teamAt(string $path, array $teams): ?string {
		foreach ($teams as $team) {
			$root = '/' . trim($team['folder'], '/');
			if ($path === $root || str_starts_with($path, $root . '/')) {
				return $team['id'];
			}
		}
		return null;
	}

	/**
	 * @param array<string, array{kind: string, jefatura: string}> $teams
	 * @return IaDestination with the folder's path as $userId finds it, whether they can create files in it, its kind and whether they manage it
	 */
	private function view(string $userId, Destination $destination, Node $folder, array $teams, bool $managesAll): array {
		$team = $teams[$destination->getTeam() ?? ''] ?? null;
		return [
			'id' => $destination->getId(),
			'folder' => $destination->getFolder(),
			'name' => $destination->getName(),
			'path' => $this->access->path($userId, $folder),
			'writable' => $folder->isCreatable(),
			'kind' => $team['kind'] ?? 'instancia',
			'manages' => $managesAll || ($team !== null && $team['jefatura'] === $userId),
		];
	}
}
