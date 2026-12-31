<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Search;

use OCA\Ia\Access\Access;
use OCA\Ia\Db\IndexFile;
use OCA\Ia\Db\IndexFileMapper;
use OCA\Ia\Db\Run;
use OCA\Ia\Db\RunMapper;
use OCA\Ia\Model\ModelGateway;
use OCA\Ia\Refused;
use OCA\Ia\ResponseDefinitions;
use OCA\Ia\Settings\Settings;
use OCA\Ia\Unavailable;

/**
 * «Buscar en documentos» as those who administer «IA» see it in «Configuración»: who uses it, and how its documents are.
 * Turned off, it goes on reading them (Upkeep), so that it answers from all of them once it is on again.
 *
 * @psalm-import-type IaSearchDocuments from ResponseDefinitions
 * @psalm-import-type IaUnreadFile from ResponseDefinitions
 */
class Section {
	public function __construct(
		private Access $access,
		private Settings $settings,
		private PassageIndex $index,
		private IndexFileMapper $files,
		private RunMapper $runs,
		private ModelGateway $model,
	) {
	}

	/**
	 * Saves who uses it, and ends without an Answer the Runs of whoever no longer does: the Model writes nothing for them.
	 *
	 * @param array<mixed> $groups the ids of the groups it is limited to, none for everyone who uses «IA»
	 * @throws Refused when a group doesn't exist
	 */
	public function save(bool $enabled, array $groups): void {
		$this->settings->saveSearch($enabled, $groups);
		foreach ($this->runs->inState(Run::WAITING, Run::WORKING, Run::FAILED) as $run) {
			if ($run->getKind() !== Run::ANSWER || $this->access->search((string)$run->getActor())) {
				continue;
			}
			$task = $run->getTaskId() === null ? null : $this->model->task($run->getTaskId());
			$run->setState(Run::DONE);
			$run->setTaskId(null);
			if ($this->runs->save($run) && $task !== null) {
				$this->model->cancel($task);
			}
		}
	}

	/** @return ?IaSearchDocuments how many documents are in each state, from the index and its line alone; null when Elasticsearch doesn't answer */
	public function documents(): ?array {
		[IndexFile::WAITING => $new, IndexFile::NIGHT => $tonight, IndexFile::UNREAD => $unread] = $this->files->byState();
		$line = [...$new, ...$tonight, ...$unread];
		try {
			// One that changed since it was read is still held, and is not ready.
			$ready = $this->index->files($line);
		} catch (Unavailable) {
			return null;
		}
		return ['ready' => $ready, 'total' => $ready + count($line), 'tonight' => count($tonight), 'new' => count($new), 'unread' => count($unread)];
	}

	/**
	 * The Unread files: by name those $userId can open now, and how many the others are.
	 *
	 * @return array{files: list<IaUnreadFile>, hidden: int}
	 */
	public function unread(string $userId): array {
		$files = [];
		$hidden = 0;
		// shortcut: one live check for each, a few milliseconds; in pages when a centre has thousands.
		foreach ($this->files->inState(IndexFile::UNREAD) as $row) {
			$file = $this->access->file($userId, $row->getFileId());
			if ($file === null) {
				$hidden++;
			} else {
				$files[] = ['fileId' => $row->getFileId(), 'name' => $file->getName(), 'folder' => $this->access->path($userId, $file->getParent()), 'reason' => (string)$row->getReason()];
			}
		}
		return ['files' => $files, 'hidden' => $hidden];
	}

	/** Puts every Unread file back in line, those the administrator can't open too. */
	public function readAgain(): void {
		$this->files->readAgain();
	}
}
