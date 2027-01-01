<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Search;

use OCA\Ia\Access\Access;
use OCA\Ia\Access\ProtectedFolders;
use OCA\Ia\AppInfo\Application;
use OCA\Ia\BackgroundJob\Lock;
use OCA\Ia\BackgroundJob\RunJob;
use OCA\Ia\Db\CorrectedTypes;
use OCA\Ia\Db\IndexFile;
use OCA\Ia\Db\IndexFileMapper;
use OCA\Ia\Db\Places;
use OCA\Ia\Model\Health;
use OCA\Ia\Refused;
use OCA\Ia\Run\Runs;
use OCA\Ia\Settings\Settings;
use OCA\Ia\Unavailable;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\Cache\ICacheEntry;
use OCP\IAppConfig;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Keeps the index of passages up with the files, with nobody asking (ADR 0008), a turn at a time (IndexJob). What is left
 * to do is in the database (IndexFile), so a restart loses nothing. A turn:
 *
 * 1. **Looks** at each file or folder noted since the last one (IndexListener), and at each team folder protected or allowed
 *    since: what nobody can open now, or is in «Recursos Humanos» or a protected folder, is erased from the index; what
 *    moved gets its new place; what the index lacks goes in line.
 * 2. **Compares**, once a night, every file with what the index holds, for what no event told: the first pass and an index
 *    that was lost are this too. An update that changes the index's format has the same night compared again. What it
 *    finds waits for Off hours. It also forgets the corrected type of a file that is gone for good, out of the trash
 *    bins too.
 * 3. **Reads** the files in line one at a time, behind all other work of «IA» (Runs::busy), by day only those that were
 *    noted and no scan of over SCANNED_BY_DAY pages. No file is begun during the nightly backup's pause (Health::paused).
 * 4. **Embeds**, with no file left to read and under the same rules, the passages that lack their vector, one at a time;
 *    by day only when they are few. Until then their words find them. A vector is made of the document's name too: those of
 *    a renamed file, which the first two steps find, are made again, and so is its type (Indexer::renamed).
 *
 * When Elasticsearch, the reader or the Engine doesn't answer the turn ends, and the next one goes on. A server
 * without the first two does nothing, and one without an embedding model only leaves out the last step.
 */
class Upkeep {
	/** Seconds in which a turn begins to read files: it ends before the next one. */
	private const TURN = RunJob::INTERVAL - 60;
	/** Pages with no text layer that a file read by day may have; the reader takes 3 to 5 seconds for each. */
	private const SCANNED_BY_DAY = 5;
	/** Passages without a vector that wait for Off hours when there are more: a day's documents have less, a first pass and another model more. */
	private const EMBEDDED_BY_DAY = 100;
	/** The date of the last night whose comparison ended, as Settings::offHoursDate gives it. */
	private const COMPARED = 'index_compared'; // And then the name of the index it was compared with (compareAll).
	/** The protected folders as the last turn that looked at them found them. */
	private const PROTECTED = 'index_protected';

	public function __construct(
		private Access $access,
		private ProtectedFolders $protected,
		private Indexer $indexer,
		private PassageIndex $index,
		private Embeddings $embeddings,
		private IndexFileMapper $files,
		private CorrectedTypes $corrected,
		private Places $places,
		private Runs $runs,
		private Health $health,
		private Settings $settings,
		private IAppConfig $config,
		private Lock $lock,
		private ITimeFactory $time,
		private LoggerInterface $logger,
	) {
	}

	public function turn(): void {
		$lock = $this->settings->searches() ? $this->lock->take('index') : null;
		if ($lock === null) {
			return;
		}
		$until = $this->time->getTime() + self::TURN;
		try {
			$this->noteProtection();
			do {
				$this->look();
			} while (($this->read() || $this->embed()) && $this->time->getTime() < $until);
		} catch (Unavailable) {
			// It is in the log already.
		} catch (Throwable $e) {
			// By class only, as a message may name the file.
			$this->logger->error('The index\'s upkeep ended its turn: {error}', ['error' => $e::class]);
		}
	}

	/** Notes the team folders protected or allowed since the last turn: no event tells of their list. */
	private function noteProtection(): void {
		$this->protected->refresh();
		$now = $this->protected->all();
		$was = $this->config->getValueArray(Application::APP_ID, self::PROTECTED);
		$changed = [...array_diff($now, $was), ...array_diff($was, $now)];
		if ($changed === []) {
			return;
		}
		foreach ($this->access->teamFolders($changed) as $folder) {
			$this->files->note($folder);
		}
		$this->config->setValueArray(Application::APP_ID, self::PROTECTED, $now);
	}

	private function look(): void {
		foreach ($this->files->inState(IndexFile::NOTED) as $row) {
			$id = $row->getFileId();
			try {
				if ($this->access->anyones($id) === null) {
					$this->index->remove($id);
				} else {
					$this->follow($id);
					$this->compare($this->access->filesAt($id), $this->index->held($id), IndexFile::WAITING);
				}
				$this->files->done($row);
			} catch (Unavailable $e) {
				throw $e;
			} catch (Throwable $e) {
				$this->logger->error('The index\'s upkeep could not look at the file {file}: {error}', ['file' => $id, 'error' => $e::class]);
			}
		}
	}

	/** When the file or folder $id moved, writes its new place on all the index holds of it, in one go. */
	private function follow(int $id): void {
		$above = $this->access->above($id);
		foreach ($this->index->held($id) as [, $was]) {
			// All it holds has the same above it.
			if (array_slice($was, (int)array_search($id, $was, true)) !== $above) {
				$this->index->relocate($id, $above);
			}
			return;
		}
	}

	/**
	 * Puts in line, in $state, the files of $files that the index lacks as they are now, has the index follow those with
	 * another name, and erases those it holds, $held, that are not among them.
	 *
	 * @param iterable<int, ICacheEntry> $files
	 * @param array<int, array{string, list<int>, string}> $held PassageIndex::held
	 * @return array<int, true> the files compared, by id
	 */
	private function compare(iterable $files, array $held, int $state): array {
		$seen = [];
		$above = [];
		foreach ($files as $id => $file) {
			if (isset($seen[$id]) || !DocumentReader::reads($file->getName())) {
				continue;
			}
			$seen[$id] = true;
			[$etag, $was, $named] = $held[$id] ?? [null, null, null];
			$folder = $file->getParentId();
			$above[$folder] ??= $this->access->above($folder);
			if ($etag !== $file->getEtag()) {
				$this->files->lineUp($id, $file->getEtag(), $state);
				continue;
			}
			if ($was !== [$id, ...$above[$folder]]) {
				$this->index->relocate($id, [$id, ...$above[$folder]]);
			}
			$title = Indexer::title($file->getName());
			if ($named !== Indexer::mark($title)) {
				$this->indexer->renamed($id, $title);
			}
		}
		foreach (array_chunk(array_keys(array_diff_key($held, $seen)), PassageIndex::IDS) as $gone) {
			$this->index->remove(...$gone);
		}
		return $seen;
	}

	private function compareAll(): void {
		// With the index's name: an update in the middle of the night can bring another format, whose index holds nothing yet.
		$compared = $this->settings->offHoursDate($this->time->getDateTime()) . ' ' . PassageIndex::name();
		if ($this->config->getValueString(Application::APP_ID, self::COMPARED) === $compared) {
			return;
		}
		$seen = $this->compare($this->access->everyones(), $this->index->held(), IndexFile::NIGHT);
		foreach ($this->files->inState(IndexFile::UNREAD) as $row) {
			if (!isset($seen[$row->getFileId()])) {
				$this->files->note($row->getFileId());
			}
		}
		// One in a trash bin, in a protected folder or of another format still has a place, and can come back.
		$corrected = array_keys($this->corrected->all());
		foreach (array_diff($corrected, array_keys($this->places->of($corrected))) as $gone) {
			$this->corrected->forget($gone);
		}
		$this->config->setValueString(Application::APP_ID, self::COMPARED, $compared);
	}

	/** Reads the next file in line. False when there is none, or «IA» has other work or a backup ahead. */
	private function read(): bool {
		if ($this->health->paused(false)) {
			return false;
		}
		$offHours = $this->settings->isOffHours($this->time->getDateTime());
		if ($offHours) {
			$this->compareAll();
		}
		$row = $this->runs->busy() ? null : $this->files->next($offHours);
		if ($row === null) {
			return false;
		}
		$this->files->tried($row, $this->time->getTime());
		try {
			$this->indexer->index($row->getFileId(), $offHours ? null : self::SCANNED_BY_DAY);
		} catch (Refused) {
			// The indexer kept it with its reason, or it changed and stays in line.
		}
		return true;
	}

	/** Has the vector made of the next passage that lacks it. False when there is none for now, or «IA» has other work or a backup ahead. */
	private function embed(): bool {
		if ($this->health->paused(false) || $this->runs->busy()) {
			return false;
		}
		$most = $this->settings->isOffHours($this->time->getDateTime()) ? null : self::EMBEDDED_BY_DAY;
		// After what reads the app config afresh: the vector is asked of this same model.
		$model = $this->embeddings->model();
		if ($model === null) {
			return false;
		}
		$passage = $this->index->unembedded($model, $most);
		if ($passage === null) {
			$this->embeddings->load();
			return false;
		}
		$id = $passage['_source']['file'];
		$file = iterator_to_array($this->access->filesAt($id))[$id] ?? null;
		if ($file === null) {
			// It is gone, and no event told.
			$this->index->remove($id);
			return true;
		}
		$this->index->embed($passage, $model, $this->embeddings->ofPassage(Indexer::title($file->getName()), $passage['_source']['text']));
		return true;
	}
}
