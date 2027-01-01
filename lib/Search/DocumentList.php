<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Search;

use OCA\Ia\Access\Access;
use OCA\Ia\Access\TeamFolders;
use OCA\Ia\Db\CorrectedTypes;
use OCA\Ia\Db\IndexFileMapper;
use OCA\Ia\Refused;
use OCA\Ia\ResponseDefinitions;
use OCA\Ia\Unavailable;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Files\File;

/**
 * The Document list (CONTEXT.md): the documents of the team folders a person can open now, each with its type, team and
 * date, and how many there are. It starts from what Access lets them open and asks the index only for those, so nothing in
 * it, its time included, tells of any other (ADR 0008). A document that changed since it was read keeps the type and the date
 * it had until a turn of the index takes it. A scan with more pages than are read by day (Upkeep::SCANNED_BY_DAY) is then off
 * the list until it is read in Off hours: Indexer::index removes its passages and keeps no reason. One that waits to be read
 * for the first time isn't there.
 *
 * @psalm-import-type IaDocumentList from ResponseDefinitions
 * @psalm-import-type IaListedDocument from ResponseDefinitions
 * @psalm-type Listed = array{file: File, type: value-of<DocumentType::ALL>, corrected: bool, team: int, year: int, date: string}
 */
class DocumentList {
	/** Documents given at a time. */
	private const PART = 50;

	public function __construct(
		private Access $access,
		private TeamFolders $teamFolders,
		private PassageIndex $index,
		private IndexFileMapper $files,
		private DocumentDate $dates,
		private CorrectedTypes $corrected,
		private DocumentListFile $excel,
	) {
	}

	/**
	 * What $type, $team, $year and $name leave of the list in $picked, null for any: how many documents they are, all of them
	 * counted, and those from the number $offset on, the newest first. Of each type, team and year it says how many the other
	 * filters leave, and of the types together too. And the folders left out, whatever the filters (TeamFolders::split).
	 *
	 * @param ?int $team the id of the team's folder
	 * @param string $name words that are all in the document's name, whole or in part, whatever their capitals and accents
	 * @param ?list<int> $picked the ids of the team folders to list alone; one that isn't among those of $userId leaves nothing, and isn't told
	 * @return IaDocumentList
	 * @throws Refused when there is no such type
	 * @throws Unavailable when Elasticsearch doesn't answer, or no document was read yet
	 */
	public function part(string $userId, ?string $type, ?int $team, ?int $year, #[\SensitiveParameter] string $name, int $offset, ?array $picked): array {
		['leftOut' => $leftOut, 'names' => $names, 'all' => $all, 'named' => $named, 'filters' => $filters, 'kept' => $kept] = $this->left($userId, $type, $team, $year, $name, $picked);
		$count = static fn (string $field): array => array_count_values(array_column(self::kept($named, array_diff_key($filters, [$field => true])), $field))
			+ array_fill_keys(array_column($all, $field), 0);
		$types = $count('type');
		$years = $count('year');
		krsort($years);
		return [
			'count' => count($kept),
			'ofAnyType' => array_sum($types),
			'types' => array_replace(array_fill_keys(DocumentType::ALL, 0), $types),
			'teams' => self::teams($count('team'), $names),
			'years' => array_map(static fn (int $year, int $count): array => compact('year', 'count'), array_keys($years), $years),
			'documents' => $this->shown($userId, $names, array_slice($kept, max(0, $offset), self::PART)),
			'leftOut' => $leftOut,
		];
	}

	/**
	 * How many of $all the same filters leave, and how many of them each team has, the most first.
	 *
	 * @param list<Listed> $all as all() gives them, read once for several counts
	 * @param array<int, string> $names what each team is called, as names() gives it
	 * @param value-of<DocumentType::ALL> $type
	 * @return array{total: int, teams: list<array{id: int, name: string, count: int}>}
	 */
	public static function count(array $all, array $names, string $type, ?int $team, ?int $year): array {
		$kept = self::kept($all, self::given($type, $team, $year));
		$teams = self::teams(array_count_values(array_column($kept, 'team')), $names);
		usort($teams, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);
		return ['total' => count($kept), 'teams' => $teams];
	}

	/**
	 * The documents that the same filters leave of the list, all of them in its order, as an Excel file.
	 *
	 * @param ?list<int> $picked
	 * @throws Refused when there is no such type
	 * @throws Unavailable when Elasticsearch doesn't answer, or no document was read yet
	 */
	public function file(string $userId, ?string $type, ?int $team, ?int $year, #[\SensitiveParameter] string $name, ?array $picked): string {
		['names' => $names, 'kept' => $kept] = $this->left($userId, $type, $team, $year, $name, $picked);
		return $this->excel->content($this->shown($userId, $names, $kept));
	}

	/**
	 * Has the document $fileId be of $type from now on, whatever the rules say, or with null of the type that they say.
	 *
	 * @return ?value-of<DocumentType::ALL> the type it had been corrected to until now
	 * @throws Refused when there is no such type
	 * @throws DoesNotExistException when it isn't on the list of $userId now, without telling whether there is such a file
	 * @throws Unavailable
	 */
	public function correct(string $userId, int $fileId, ?string $type): ?string {
		self::check($type);
		foreach ($this->all($userId, array_keys($this->teamFolders->split($userId)['used'])) as $one) {
			if ($one['file']->getId() === $fileId) {
				if ($type === null) {
					$this->corrected->forget($fileId);
				} else {
					$this->corrected->keep($fileId, $type);
				}
				return $one['corrected'] ? $one['type'] : null;
			}
		}
		throw new DoesNotExistException('not on the list');
	}

	/**
	 * What the filters of part() leave of the list: kept, the newest first. And what the counts of part() need: the folders
	 * left out, what each team is called, every document, those of that name, and the filters given other than the name.
	 *
	 * @param ?list<int> $picked
	 * @return array{leftOut: list<string>, names: array<int, string>, all: list<Listed>, named: array<Listed>, filters: array<string, string|int>, kept: list<Listed>}
	 * @throws Refused when there is no such type
	 * @throws Unavailable
	 */
	private function left(string $userId, ?string $type, ?int $team, ?int $year, #[\SensitiveParameter] string $name, ?array $picked): array {
		self::check($type);
		$folders = $this->teamFolders->split($userId);
		$names = self::names($picked === null ? $folders['used'] : array_intersect_key($folders['used'], array_flip($picked)));
		$all = $this->all($userId, array_keys($names));
		$named = $all;
		foreach (preg_split('/\s+/u', self::folded($name), flags: PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
			$named = array_filter($named, static fn (array $one): bool => str_contains(self::folded($one['file']->getName()), $word));
		}
		$filters = self::given($type, $team, $year);
		$kept = self::kept($named, $filters);
		usort($kept, static fn (array $a, array $b): int => [$b['date'], mb_strtolower($a['file']->getName()), $a['file']->getId()] <=> [$a['date'], mb_strtolower($b['file']->getName()), $b['file']->getId()]);
		return ['leftOut' => $folders['leftOut']] + compact('names', 'all', 'named', 'filters', 'kept');
	}

	/**
	 * What each team is called: as its folder is now, so another name needs no second reading.
	 *
	 * @param array<int, string> $paths its folder's path
	 * @return array<int, string>
	 */
	public static function names(array $paths): array {
		return array_map(static fn (string $path): string => (string)preg_replace('#^.*/#', '', $path), $paths);
	}

	/**
	 * @param array<int, int> $counts how many documents each team has
	 * @param array<int, string> $names
	 * @return list<array{id: int, name: string, count: int}> by name
	 */
	private static function teams(array $counts, array $names): array {
		$teams = array_map(static fn (int $id, int $count): array => ['id' => $id, 'name' => $names[$id], 'count' => $count], array_keys($counts), $counts);
		usort($teams, static fn (array $a, array $b): int => mb_strtolower($a['name']) <=> mb_strtolower($b['name']));
		return $teams;
	}

	/** @return array<string, string|int> those of the filters that are not null */
	private static function given(?string $type, ?int $team, ?int $year): array {
		return array_filter(compact('type', 'team', 'year'), static fn (string|int|null $value): bool => $value !== null);
	}

	/**
	 * @param array<int, string> $names what each team is called
	 * @param list<Listed> $documents
	 * @return list<IaListedDocument> $documents as $userId is shown them
	 */
	private function shown(string $userId, array $names, array $documents): array {
		return array_map(fn (array $one): array => [
			'fileId' => $one['file']->getId(),
			'name' => $one['file']->getName(),
			// From its own path: a file can have thousands of them, and each would ask Nextcloud for its folder.
			'folder' => dirname($this->access->path($userId, $one['file'])),
			'type' => $one['type'],
			'corrected' => $one['corrected'],
			'team' => ['id' => $one['team'], 'name' => $names[$one['team']]],
			'date' => $one['date'],
		], $documents);
	}

	/** @throws Refused when $type, which can be null, is no type */
	private static function check(?string $type): void {
		if ($type !== null && !in_array($type, DocumentType::ALL, true)) {
			throw new Refused('Ese tipo de documento no existe.');
		}
	}

	/**
	 * @param list<int> $teams the ids of the team folders of $userId
	 * @return list<Listed> every document they can open now, in no order
	 * @throws Unavailable
	 */
	public function all(string $userId, array $teams): array {
		$files = $teamOf = [];
		foreach ($teams as $team) {
			foreach ($this->access->filesOfTeam($userId, $team) as $file) {
				if (DocumentReader::reads($file->getName())) {
					$files[$file->getId()] = $file;
					$teamOf[$file->getId()] = $team;
				}
			}
		}
		$read = $this->index->documents(array_keys($files));
		$unread = array_fill_keys($this->files->unread(array_keys(array_diff_key($files, $read))), null);
		$corrected = $this->corrected->all();
		$all = [];
		foreach ($read + $unread as $id => $document) {
			$file = $files[$id];
			$date = $document['date'] ?? $this->dates->of('', $file->getMTime());
			$all[] = [
				'file' => $file,
				// What a person said wins, here alone: the index keeps what the rules say. Of an Unread file there is only its name.
				'type' => $corrected[$id] ?? $document['type'] ?? DocumentType::of(Indexer::title($file->getName())),
				'corrected' => isset($corrected[$id]),
				'team' => $teamOf[$id],
				'year' => (int)substr($date, 0, 4),
				'date' => $date,
			];
		}
		return $all;
	}

	/** $text as a name is looked for. */
	private static function folded(#[\SensitiveParameter] string $text): string {
		return mb_strtolower(DocumentType::unaccented($text));
	}

	/**
	 * @param array<Listed> $all
	 * @param array<string, string|int> $filters what each of these fields must be
	 * @return list<Listed>
	 */
	private static function kept(array $all, array $filters): array {
		return array_values(array_filter($all, static fn (array $one): bool => array_intersect_key($one, $filters) == $filters));
	}
}
