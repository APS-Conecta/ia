<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Search;

use OCA\Ia\Access\Access;
use OCA\Ia\Db\IndexFileMapper;
use OCA\Ia\Refused;
use OCA\Ia\Unavailable;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;

/**
 * Reads files into the index of passages: the team folders, shared files and personal files of everyone, each file as a
 * person who can open it (ADR 0008). Which file is read when is Upkeep's to say.
 */
class Indexer {
	/** Passages that hold a document's first lines: a title or a letterhead can be one of its own. */
	private const OPENING = 3;

	public function __construct(
		private Access $access,
		private DocumentReader $reader,
		private PassageIndex $index,
		private IndexFileMapper $files,
		private DocumentDate $dates,
		private ITimeFactory $time,
	) {
	}

	/**
	 * Reads the file $fileId and stores its passages in place of those it had; one that doesn't enter the index, or
	 * can't be read, only loses them. One that can't is kept with its reason.
	 *
	 * @param ?int $scanned the most pages with no text layer it may have; one with more is left for Off hours. Null for any number
	 * @return ?int how many passages it has, or null when it doesn't enter the index, or not yet
	 * @throws Refused with the reason, in a few words, when it can't be read
	 * @throws Unavailable when the reader or Elasticsearch doesn't answer
	 */
	public function index(int $fileId, ?int $scanned = null): ?int {
		// Before the reader spends up to an hour on it.
		$this->index->ready();
		$row = $this->files->byFile($fileId);
		$file = $this->access->anyones($fileId);
		if (!$file instanceof File || !DocumentReader::reads($file->getName())) {
			$this->index->remove($fileId);
			$this->files->done($row);
			return null;
		}
		$etag = $file->getEtag();
		try {
			$passages = $this->reader->passages($file, $scanned);
		} catch (Refused $e) {
			$this->index->remove($fileId);
			$this->files->asked($fileId, $row, $etag, $e->getMessage());
			throw $e;
		}
		if ($passages === null) {
			$this->index->remove($fileId);
			$this->files->asked($fileId, $row, $etag, null);
			return null;
		}
		// A scan takes minutes, in which the file can change or go where «IA» doesn't read.
		if ($this->access->anyones($fileId)?->getEtag() !== $etag) {
			$this->index->remove($fileId);
			throw new Refused('cambió mientras se leía');
		}
		$date = $this->dates->of(implode("\n", array_column($passages, 'text')), $file->getMTime());
		$title = self::title($file->getName());
		$this->index->put($fileId, $etag, $this->access->above($fileId), $date, self::type($title, $passages), self::mark($title), $this->time->getTime(), $passages);
		$this->files->done($row);
		return count($passages);
	}

	/**
	 * Has the index follow the new name $title of the file $fileId, which it holds, without reading it again: its type is
	 * found again, and its vectors are made again.
	 *
	 * @throws Unavailable when Elasticsearch doesn't answer
	 */
	public function renamed(int $fileId, #[\SensitiveParameter] string $title): void {
		$this->index->rename($fileId, self::type($title, $this->index->between($fileId, 0, self::OPENING - 1)), self::mark($title));
	}

	/** @param list<array{text: string, ...}> $passages the first ones of the document $title, or all */
	private static function type(#[\SensitiveParameter] string $title, #[\SensitiveParameter] array $passages): string {
		return DocumentType::of($title, implode("\n", array_column(array_slice($passages, 0, self::OPENING), 'text')));
	}

	/** The file's name $name as it is kept, without its ending: the document's. */
	public static function title(#[\SensitiveParameter] string $name): string {
		return pathinfo($name, PATHINFO_FILENAME);
	}

	/** What tells the name $title from another, without telling the name. */
	public static function mark(#[\SensitiveParameter] string $title): string {
		return substr(hash('sha256', $title), 0, 8);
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
		foreach ($this->access->everyones() as $fileId => $file) {
			if (isset($seen[$fileId]) || !DocumentReader::reads($file->getName())) {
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
