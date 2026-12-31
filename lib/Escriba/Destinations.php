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
 * can create files in; whoever manages a Destination renames and removes it while they can open its
 * folder, and adds one only where they manage: a team's jefatura inside its team's folder, the managers
 * of everything anywhere. A team's Destination comes from the installer's
 * contract (Settings::escribaTeams): «IA» creates it the first time it sees the team, and a removed
 * one stays removed.
 *
 * @psalm-import-type IaDestination from ResponseDefinitions
 */
class Destinations {
	public const NOT_A_DESTINATION = 'Elige un destino donde puedas guardar el acta.';
	private const NAME_MAX = 255;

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
			$folder = $this->access->node($userId, $destination->getFolder(), 'folder', byHand: true);
			if ($folder !== null) {
				$shown[] = $this->view($userId, $destination, $folder, $teams, $managesAll);
			}
		}
		return $shown;
	}

	/** Whether $userId may add a Destination: one who manages every Destination, or a team's jefatura (inside their team's folder). */
	public function canAdd(string $userId): bool {
		$managesAll = $this->managesAll($userId);
		foreach ($this->settings->escribaTeams() as $team) {
			if ($this->manages($userId, $team, $managesAll)) {
				return true;
			}
		}
		return $managesAll;
	}

	/**
	 * Makes the folder $folder a Destination; a folder that already is one is that Destination,
	 * unchanged. Inside a team's folder it belongs to the team and is named «<team> · <subfolder>»
	 * (the team's own folder, after the team); any other folder is an Instancia, named after it.
	 *
	 * @return array{destination: IaDestination, created: bool}
	 * @throws Forbidden unless $userId manages the team whose folder holds $folder, or every Destination for a folder in none
	 * @throws Refused for a folder they can't open or create files in, or one in the «Recursos Humanos» folder
	 */
	public function add(string $userId, int $folder): array {
		$node = $this->access->chosen($userId, $folder, 'folder', byHand: true);
		$teams = $this->settings->escribaTeams();
		if ($node === null) {
			throw new Refused(Actions::NO_FOLDER);
		}
		$path = $this->access->path($userId, $node);
		$teamId = $this->teamAt($path, $teams);
		$managesAll = $this->managesAll($userId);
		$this->mustManage($this->manages($userId, $teams[$teamId ?? ''] ?? null, $managesAll));
		if (!$node->isCreatable()) {
			throw new Refused('Elige una carpeta donde puedas crear archivos.');
		}
		$destination = $this->destinations->ofFolder($folder);
		if ($destination !== null) {
			return ['destination' => $this->view($userId, $destination, $node, $teams, $managesAll), 'created' => false];
		}
		$destination = new Destination();
		$destination->setFolder($folder);
		$destination->setName($teamId === null ? $node->getName() : $this->nameInTeam($teams[$teamId], $path));
		$destination->setTeam($teamId);
		$this->destinations->insert($destination);
		return ['destination' => $this->view($userId, $destination, $node, $teams, $managesAll), 'created' => true];
	}

	/**
	 * Gives the Destination $id the name $name, trimmed.
	 *
	 * @return IaDestination
	 * @throws Forbidden unless $userId manages it
	 * @throws DoesNotExistException when there is none, or its folder is one $userId can't open
	 * @throws Refused for a name of no characters or more than NAME_MAX (255)
	 */
	public function rename(string $userId, int $id, string $name): array {
		$destination = $this->destinations->one($id);
		$teams = $this->settings->escribaTeams();
		$managesAll = $this->managesAll($userId);
		$this->mustManage($this->manages($userId, $teams[$destination->getTeam() ?? ''] ?? null, $managesAll));
		$folder = $this->folder($userId, $destination);
		$destination->setName(Actions::name($name, 'el destino', self::NAME_MAX));
		$this->destinations->update($destination);
		return $this->view($userId, $destination, $folder, $teams, $managesAll);
	}

	/**
	 * Removes the Destination $id; the Actas in its folder stay.
	 *
	 * @return list<IaDestination> the Destinations $userId sees now
	 * @throws Forbidden unless $userId manages it
	 * @throws DoesNotExistException when there is none, or its folder is one $userId can't open
	 */
	public function remove(string $userId, int $id): array {
		$destination = $this->destinations->one($id);
		$team = $this->settings->escribaTeams()[$destination->getTeam() ?? ''] ?? null;
		$this->mustManage($this->manages($userId, $team, $this->managesAll($userId)));
		$this->folder($userId, $destination);
		$this->destinations->delete($destination);
		return $this->visible($userId);
	}

	/**
	 * The Acta header's row for the Meeting's folder $folder: «<Kind>: <name>» of its Destination as it is now, or null when it is none.
	 */
	public function team(int $folder): ?string {
		$destination = $this->destinations->ofFolder($folder);
		if ($destination === null) {
			return null;
		}
		$team = $this->settings->escribaTeams()[$destination->getTeam() ?? ''] ?? null;
		return ucfirst(self::kind($team)) . ': ' . $destination->getName();
	}

	/**
	 * Checks that $folder is a Destination in which $userId can create files.
	 *
	 * @throws Refused when it is not, or in the «Recursos Humanos» folder, or they can't open it
	 */
	public function writable(string $userId, int $folder): void {
		$node = $this->access->chosen($userId, $folder, 'folder', byHand: true);
		if ($node === null) {
			throw new Refused(Actions::NO_FOLDER);
		}
		if (!$node->isCreatable() || $this->destinations->ofFolder($folder) === null) {
			throw new Refused(self::NOT_A_DESTINATION);
		}
	}

	/**
	 * Whether $userId manages a Destination of $team (null for an Instancia): the managers of everything do,
	 * and a team's jefatura its team's.
	 *
	 * @param array{jefatura: string}|null $team
	 */
	private function manages(string $userId, ?array $team, bool $managesAll): bool {
		return $managesAll || ($team !== null && $team['jefatura'] === $userId);
	}

	/** @throws DoesNotExistException when $userId can't open the folder of $destination: to them, there is no such Destination */
	private function folder(string $userId, Destination $destination): Node {
		return $this->access->node($userId, $destination->getFolder(), 'folder', byHand: true) ?? throw new DoesNotExistException('no folder');
	}

	/** @throws Forbidden unless $manages */
	private function mustManage(bool $manages): void {
		if (!$manages) {
			throw new Forbidden('Solo quien gestiona un destino lo cambia.');
		}
	}

	/**
	 * «<team> · <subfolder>» for the folder at $path inside the team's folder; the team's name for the folder itself.
	 *
	 * @param array{name: string, folder: string} $team
	 */
	private function nameInTeam(array $team, string $path): string {
		$sub = substr($path, strlen($this->teamRoot($team)) + 1);
		return $sub === '' ? $team['name'] : $team['name'] . ' · ' . $sub;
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
	 * The path of the team's folder as an admin finds it.
	 *
	 * @param array{folder: string} $team
	 */
	private function teamRoot(array $team): string {
		return '/' . trim($team['folder'], '/');
	}

	/**
	 * The id of the team whose folder is, or holds, the folder at $path as an admin finds it.
	 *
	 * @param array<string, array{id: string, folder: string}> $teams
	 */
	private function teamAt(string $path, array $teams): ?string {
		foreach ($teams as $team) {
			$root = $this->teamRoot($team);
			if ($path === $root || str_starts_with($path, $root . '/')) {
				return $team['id'];
			}
		}
		return null;
	}

	/**
	 * The kind of a Destination of $team: the team's, «instancia» for none.
	 *
	 * @param array{kind: string}|null $team
	 */
	private static function kind(?array $team): string {
		return $team['kind'] ?? 'instancia';
	}

	/**
	 * @param array<string, array{id: string, name: string, kind: string, jefatura: string}> $teams
	 * @return IaDestination with the folder's path as $userId finds it, whether they can create files in it, its kind, its team and whether they manage it
	 */
	private function view(string $userId, Destination $destination, Node $folder, array $teams, bool $managesAll): array {
		$team = $teams[$destination->getTeam() ?? ''] ?? null;
		return [
			'id' => $destination->getId(),
			'folder' => $destination->getFolder(),
			'name' => $destination->getName(),
			'path' => $this->access->path($userId, $folder),
			'writable' => $folder->isCreatable(),
			'kind' => self::kind($team),
			'team' => $team === null ? null : ['id' => $team['id'], 'name' => $team['name']],
			'manages' => $this->manages($userId, $team, $managesAll),
		];
	}
}
