<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Search;

use DateTimeZone;
use OCA\Ia\Access\Access;
use OCA\Ia\Refused;
use OCA\Ia\Settings\Settings;
use OCA\Ia\Unavailable;
use OCP\AppFramework\Utility\ITimeFactory;

/**
 * Keeps the index of passages: reads the team folders, shared files and personal files of everyone, each file as a
 * person who can open it (ADR 0008).
 */
class Indexer {
	public function __construct(
		private Access $access,
		private DocumentReader $reader,
		private PassageIndex $index,
		private Settings $settings,
		private ITimeFactory $time,
	) {
	}

	/**
	 * Reads the file $fileId and stores its passages in place of those it had; one that doesn't enter the index, or
	 * can't be read, only loses them.
	 *
	 * @return ?int how many passages it has, or null when it doesn't enter the index
	 * @throws Refused with the reason, in a few words, when it can't be read
	 * @throws Unavailable when the reader or Elasticsearch doesn't answer
	 */
	public function index(int $fileId): ?int {
		$file = $this->access->anyones($fileId);
		if ($file === null || !DocumentReader::reads($file->getName())) {
			$this->index->remove($fileId);
			return null;
		}
		$etag = $file->getEtag();
		try {
			$passages = $this->reader->passages($file);
			// A scan takes minutes, in which the file can change or go where «IA» doesn't read.
			if ($this->access->anyones($fileId)?->getEtag() !== $etag) {
				throw new Refused('cambió mientras se leía');
			}
		} catch (Refused $e) {
			$this->index->remove($fileId);
			throw $e;
		}
		$date = $this->time->getDateTime('@' . $file->getMTime())->setTimezone(new DateTimeZone($this->settings->timezone()))->format('Y-m-d');
		$this->index->put($fileId, $etag, $this->access->above($fileId), $date, $this->time->getTime(), $passages);
		return count($passages);
	}

	/**
	 * Reads every file, and erases what is left of those that are gone.
	 *
	 * @return array{files: int, unread: array<int, string>} how many files are in the index, and why each of the others can't be read, by its id
	 * @throws Unavailable when the reader or Elasticsearch doesn't answer
	 */
	public function all(): array {
		$started = $this->time->getTime();
		$seen = [];
		$files = 0;
		$unread = [];
		foreach ($this->access->everyones() as $fileId => $name) {
			if (isset($seen[$fileId]) || !DocumentReader::reads($name)) {
				continue;
			}
			$seen[$fileId] = true;
			try {
				$files += $this->index($fileId) === null ? 0 : 1;
			} catch (Refused $e) {
				$unread[$fileId] = $e->getMessage();
			}
		}
		$this->index->removeBefore($started);
		return ['files' => $files, 'unread' => $unread];
	}
}
