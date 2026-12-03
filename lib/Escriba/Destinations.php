<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Escriba;

use OCA\Ia\Access\Access;
use OCA\Ia\Action\Actions;
use OCA\Ia\Db\Destination;
use OCA\Ia\Db\DestinationMapper;
use OCA\Ia\Refused;
use OCA\Ia\ResponseDefinitions;
use OCP\AppFramework\Db\DoesNotExistException;

/**
 * A person's Destinations (spec ia#53, Destinations): the folders they keep for their Actas, one of
 * them the default while they have any. A Destination is its person's alone: to anyone else it
 * does not exist.
 *
 * @psalm-import-type IaDestination from ResponseDefinitions
 */
class Destinations {
	public function __construct(
		private DestinationMapper $destinations,
		private Access $access,
	) {
	}

	/**
	 * $userId's Destinations, in the order they added them.
	 *
	 * @return list<IaDestination>
	 */
	public function mine(string $userId): array {
		return array_map($this->view(...), $this->destinations->byPerson($userId));
	}

	/**
	 * Adds the folder $folder to $userId's Destinations, the default when it is their first; a folder
	 * already among them is that Destination, unchanged.
	 *
	 * @return array{destination: IaDestination, created: bool}
	 * @throws Refused for a folder they can't open or create files in, or one in the «Recursos Humanos» folder
	 */
	public function add(string $userId, int $folder): array {
		$node = $this->access->chosen($userId, $folder, 'folder');
		if ($node === null) {
			throw new Refused(Actions::NO_FOLDER);
		}
		if (!$node->isCreatable()) {
			throw new Refused('Elige una carpeta donde puedas crear archivos.');
		}
		$mine = $this->destinations->byPerson($userId);
		foreach ($mine as $destination) {
			if ($destination->getFolder() === $folder) {
				return ['destination' => $this->view($destination), 'created' => false];
			}
		}
		$destination = new Destination();
		$destination->setPerson($userId);
		$destination->setFolder($folder);
		$destination->setIsDefault($mine === []);
		$this->destinations->insert($destination);
		return ['destination' => $this->view($destination), 'created' => true];
	}

	/**
	 * Makes $userId's Destination $id their default, and no other.
	 *
	 * @return list<IaDestination>
	 * @throws DoesNotExistException when it is not theirs
	 */
	public function makeDefault(string $userId, int $id): array {
		$this->destinations->ofPerson($userId, $id);
		foreach ($this->destinations->byPerson($userId) as $destination) {
			if ($destination->getIsDefault() !== ($destination->getId() === $id)) {
				$destination->setIsDefault($destination->getId() === $id);
				$this->destinations->update($destination);
			}
		}
		return $this->mine($userId);
	}

	/**
	 * Removes $userId's Destination $id; when it was the default, the first of those left becomes it.
	 * The Actas in its folder stay.
	 *
	 * @return list<IaDestination>
	 * @throws DoesNotExistException when it is not theirs
	 */
	public function remove(string $userId, int $id): array {
		$removed = $this->destinations->ofPerson($userId, $id);
		$this->destinations->delete($removed);
		$left = $this->destinations->byPerson($userId);
		if ($removed->getIsDefault() && $left !== []) {
			$left[0]->setIsDefault(true);
			$this->destinations->update($left[0]);
		}
		return $this->mine($userId);
	}

	/** @return IaDestination with the folder's path as its person finds it now; null once they can no longer open it */
	private function view(Destination $destination): array {
		$folder = $this->access->node($destination->getPerson(), $destination->getFolder(), 'folder');
		return [
			'id' => $destination->getId(),
			'folder' => $destination->getFolder(),
			'path' => $folder === null ? null : $this->access->path($destination->getPerson(), $folder),
			'default' => $destination->getIsDefault(),
		];
	}
}
