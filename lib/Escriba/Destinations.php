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
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Files\Node;

/**
 * The Destinations (spec ia#160): the folders the Actas go to, shared by everyone who can open
 * them. A person sees the ones whose folder they can open and starts a Meeting only in one they
 * can create files in; admins add and remove them.
 *
 * @psalm-import-type IaDestination from ResponseDefinitions
 */
class Destinations {
	public const NOT_A_DESTINATION = 'Elige un destino donde puedas guardar el acta.';

	public function __construct(
		private DestinationMapper $destinations,
		private Access $access,
	) {
	}

	/**
	 * The Destinations whose folder $userId can open, in the order they were added.
	 *
	 * @return list<IaDestination>
	 */
	public function visible(string $userId): array {
		$shown = [];
		foreach ($this->destinations->all() as $destination) {
			$folder = $this->access->node($userId, $destination->getFolder(), 'folder');
			if ($folder !== null) {
				$shown[] = $this->view($userId, $destination, $folder);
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
		if ($node === null) {
			throw new Refused(Actions::NO_FOLDER);
		}
		if (!$node->isCreatable()) {
			throw new Refused('Elige una carpeta donde puedas crear archivos.');
		}
		$destination = $this->destinations->ofFolder($folder);
		if ($destination !== null) {
			return ['destination' => $this->view($userId, $destination, $node), 'created' => false];
		}
		$destination = new Destination();
		$destination->setFolder($folder);
		$destination->setName($node->getName());
		$this->destinations->insert($destination);
		return ['destination' => $this->view($userId, $destination, $node), 'created' => true];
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

	/** @return IaDestination with the folder's path as $userId finds it, and whether they can create files in it */
	private function view(string $userId, Destination $destination, Node $folder): array {
		return [
			'id' => $destination->getId(),
			'folder' => $destination->getFolder(),
			'name' => $destination->getName(),
			'path' => $this->access->path($userId, $folder),
			'writable' => $folder->isCreatable(),
		];
	}
}
