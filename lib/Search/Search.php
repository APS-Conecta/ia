<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Search;

use OCA\Ia\Access\Access;
use OCA\Ia\Db\IndexFile;
use OCA\Ia\Db\IndexFileMapper;
use OCA\Ia\Refused;
use OCA\Ia\ResponseDefinitions;
use OCA\Ia\Unavailable;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Files\File;

/**
 * A question answered with passages of the documents its person can open (ADR 0008), found by its words and by its
 * meaning: the index is asked only for what is under their Files, and each file is then checked live, as them, before any
 * of its text leaves. What the check drops is not told, and the next best takes its place. Without the question's vector
 * the words alone answer, and ask() says so. What waits for Off hours is counted under the same check.
 *
 * @psalm-import-type IaPassage from ResponseDefinitions
 * @psalm-import-type IaPassageText from ResponseDefinitions
 * @psalm-import-type IaWaitingCount from ResponseDefinitions
 * @psalm-import-type IaWaitingDocuments from ResponseDefinitions
 * @psalm-import-type Hit from PassageIndex
 */
class Search {
	/** The passages a question gets at most, as measured (spec ia#309). */
	private const PASSAGES = 20;
	/** What meaning weighs against words, from 0 to 1, as measured (APS-Conecta/ia#209). */
	public const MEANING = 0.8;
	/** The least likeness, a cosine, of a question's nearest passage for it to find by meaning: it keeps out most questions on another matter, not all (APS-Conecta/ia#317). */
	public const LIKENESS = 0.47;
	/** The constant of reciprocal rank fusion: how fast a rank's share falls (Cormack et al., 2009). */
	private const FUSION = 60;
	/** Characters a question may have. */
	private const LONGEST = 1000;
	/** Passages shown on each side of a quote. */
	private const AROUND = 2;
	/** Bytes at a passage's end within which the reader takes what the next one repeats: up to 52 tokens. */
	private const REPEATED = 600;
	/** Documents that wait for Off hours counted at most, so that thousands take no longer. */
	private const COUNTED = 100;
	/** Passages without a vector that a turn makes by day, as Upkeep::EMBEDDED_BY_DAY says: with more, they wait for Off hours. */
	private const EMBEDDED_BY_DAY = 100;
	/** An article's number, as a question names it and as a passage opens with it: «artículo 35 bis». */
	private const NUMBER = 'art[íi]culo\s+(\d+)(?:\s*[º°])?(?:\s+(bis|ter|qu[áa]ter|quinquies|sexies|septies|octies|nonies|decies))?\b';
	/** The name of its article that a passage opens with, as the reader writes it: «Artículo 13.-», «Artículo 5 bis.-». */
	private const ARTICLE = '(?:Art[íi]culo|ART[ÍI]CULO)\s[^\n.\-–]+(?:\.º[^\n.\-–]*)?[.\-–]+';

	public function __construct(
		private Access $access,
		private PassageIndex $index,
		private Embeddings $embeddings,
		private IndexFileMapper $files,
	) {
	}

	/**
	 * What is searched for $question: its own words and, when it follows $opening, the Question that opened its Topic, those too.
	 *
	 * @throws Refused when $question is empty, no text in UTF-8, or too long
	 */
	public static function words(#[\SensitiveParameter] string $question, #[\SensitiveParameter] ?string $opening): string {
		if (!mb_check_encoding($question, 'UTF-8') || trim($question) === '') {
			throw new Refused('Escribe tu pregunta.');
		}
		if (mb_strlen($question) > self::LONGEST) {
			throw new Refused('Tu pregunta puede tener hasta ' . self::LONGEST . ' caracteres.');
		}
		return $opening === null ? $question : "$question $opening";
	}

	/**
	 * @param string $question as words() gives it
	 * @param ?list<int> $within the ids of the team folders to look in alone, or null for all that is theirs
	 * @return array{list<IaPassage>, bool} the best first, and whether the words alone found them, as there was no vector
	 * @throws Unavailable when Elasticsearch doesn't answer, or no document was read yet
	 */
	public function ask(string $userId, #[\SensitiveParameter] string $question, ?array $within): array {
		$roots = $within ?? $this->access->roots($userId);
		$vector = $this->embeddings->ofQuestion($question);
		$files = [];
		do {
			$passages = [];
			$dropped = array_keys($files, false, true);
			foreach (self::namedFirst($question, self::joined(
				$this->index->byWords($question, $roots, $dropped),
				$vector === null ? [] : $this->near($userId, $vector, $roots, $files),
			)) as $hit) {
				$file = $this->opened($userId, $hit, $files);
				if ($file === null) {
					continue;
				}
				$passages[] = $this->passage($userId, $hit, $file);
				if (count($passages) === self::PASSAGES) {
					return [$passages, $vector === null];
				}
			}
			// Too few: again, without the files that were dropped.
		} while ($dropped !== array_keys($files, false, true));
		return [$passages, $vector === null];
	}

	/**
	 * The passages nearest to a question, however far they are, or none when the nearest that $userId can open is under
	 * LIKENESS: one that they can't open must not decide what they get.
	 *
	 * @param list<float> $vector the question's
	 * @param list<int> $roots
	 * @param array<int, File|false> $files as opened() keeps it
	 * @return array<string, Hit> by the passage's id, the best first, those of files that they can't open among them
	 * @throws Unavailable
	 */
	public function near(string $userId, #[\SensitiveParameter] array $vector, array $roots, array &$files = []): array {
		do {
			$near = $this->index->byMeaning($vector, (string)$this->embeddings->model(), $roots, array_keys($files, false, true));
			foreach ($near as $hit) {
				if ($hit['likeness'] < self::LIKENESS) {
					return [];
				}
				if ($this->opened($userId, $hit, $files) !== null) {
					return $near;
				}
			}
			// They can open none of these: again, without their files.
		} while ($near !== []);
		return [];
	}

	/**
	 * The file of $hit, or null when $userId can't open it now or it changed since it was read, as it may no longer say this.
	 *
	 * @param array{file: int, etag: string, ...} $hit
	 * @param array<int, File|false> $files what this search found of each file so far, false for one it drops
	 */
	private function opened(string $userId, #[\SensitiveParameter] array $hit, array &$files): ?File {
		$file = $files[$hit['file']] ??= $this->access->file($userId, $hit['file']) ?? false;
		if ($file === false || $file->getEtag() !== $hit['etag']) {
			$files[$hit['file']] = false;
			return null;
		}
		return $file;
	}

	/**
	 * How many of the documents that $userId can open now wait for Off hours: to get their vectors, and until then only
	 * their words find them, or to be read, and until then nothing does. It tells of no other document.
	 *
	 * @return IaWaitingDocuments
	 * @throws Unavailable when Elasticsearch doesn't answer
	 */
	public function waiting(string $userId): array {
		$roots = $this->access->roots($userId);
		return ['toPrepare' => self::counted($this->toPrepare($userId, $roots)), 'toRead' => self::counted($this->toRead($userId, $roots))];
	}

	/**
	 * @param list<int> $roots
	 * @return iterable<File> those read as they are now that lack a vector, when there are too many for the day
	 * @throws Unavailable
	 */
	private function toPrepare(string $userId, array $roots): iterable {
		$model = $this->embeddings->model();
		if ($model === null || $this->index->countUnembedded($model) <= self::EMBEDDED_BY_DAY) {
			return;
		}
		$files = [];
		// shortcut: one live check for each, also of those under their roots that they can't open; narrower when a centre has thousands of these.
		foreach ($this->index->unembeddedFiles($model, $roots) as $passage) {
			$file = $this->opened($userId, $passage, $files);
			if ($file !== null) {
				yield $file;
			}
		}
	}

	/**
	 * @param list<int> $roots
	 * @return iterable<File>
	 */
	private function toRead(string $userId, array $roots): iterable {
		$night = array_flip($this->files->byState()[IndexFile::NIGHT]);
		// From their own files: those in line can be everybody's.
		foreach ($night === [] ? [] : $roots as $root) {
			foreach ($this->access->filesAt($root) as $id => $entry) {
				$file = isset($night[$id]) ? $this->access->file($userId, $id) : null;
				// Two of the roots can hold it.
				unset($night[$id]);
				if ($file !== null) {
					yield $file;
				}
			}
		}
	}

	/**
	 * @param iterable<File> $files
	 * @return IaWaitingCount
	 */
	private static function counted(iterable $files): array {
		$count = 0;
		foreach ($files as $file) {
			if ($count === self::COUNTED) {
				return ['count' => $count, 'more' => true];
			}
			$count++;
		}
		return ['count' => $count, 'more' => false];
	}

	/**
	 * The passages $sources, those of an earlier answer, that $userId can still open as they were read, each at its place in $sources.
	 *
	 * @param list<array{fileId: int, position: int, etag: string}> $sources
	 * @return array<int, IaPassage>
	 * @throws Unavailable when Elasticsearch doesn't answer, or no document was read yet
	 */
	public function again(string $userId, array $sources): array {
		$hits = $sources === [] ? [] : $this->index->at($sources);
		$passages = $files = [];
		foreach ($sources as $at => ['fileId' => $fileId, 'position' => $position, 'etag' => $etag]) {
			$hit = $hits["$fileId-$position"] ?? null;
			$file = $hit !== null && $hit['etag'] === $etag ? $this->opened($userId, $hit, $files) : null;
			if ($file !== null) {
				$passages[$at] = $this->passage($userId, $hit, $file);
			}
		}
		return $passages;
	}

	/**
	 * @param Hit $hit
	 * @return IaPassage
	 */
	private function passage(string $userId, #[\SensitiveParameter] array $hit, File $file): array {
		return [
			'quote' => $hit['text'],
			'fileId' => $hit['file'],
			'position' => $hit['position'],
			'etag' => $hit['etag'],
			'name' => $file->getName(),
			'folder' => $this->access->path($userId, $file->getParent()),
			'place' => $hit['place'],
			'scanned' => $hit['scanned'],
			'date' => $hit['date'],
			// An Answer's note says it (Answers::noted).
			'age' => null,
		];
	}

	/**
	 * $ranking with the articles whose number $question names before the rest: to a vector, «35» and «35 bis» are the same.
	 *
	 * @param array<string, Hit> $ranking
	 * @return list<Hit>
	 */
	private static function namedFirst(#[\SensitiveParameter] string $question, #[\SensitiveParameter] array $ranking): array {
		$numbers = static function (string $pattern, string $text): array {
			preg_match_all("/$pattern/iu", $text, $found, PREG_SET_ORDER);
			return array_map(static fn (array $one): string => $one[1] . str_replace('á', 'a', mb_strtolower($one[2] ?? '')), $found);
		};
		$asked = $numbers(self::NUMBER, $question);
		$named = array_filter($ranking, static fn (array $hit): bool => array_intersect($numbers('^' . self::NUMBER, $hit['text']), $asked) !== []);
		return array_values($named + $ranking);
	}

	/**
	 * Two rankings of passages joined by reciprocal rank fusion, «IA»'s own as Elasticsearch's is not in its free licence.
	 *
	 * @template T
	 * @param array<string, T> $words by the passage's id, the best first
	 * @param array<string, T> $meaning the same
	 * @param float $weight the meaning's, from 0 to 1; the words' is the rest
	 * @return array<string, T> the same
	 */
	public static function joined(#[\SensitiveParameter] array $words, #[\SensitiveParameter] array $meaning, float $weight = self::MEANING): array {
		$scores = [];
		foreach ([[$words, 1 - $weight], [$meaning, $weight]] as [$ranking, $share]) {
			foreach (array_keys($ranking) as $rank => $id) {
				$scores[$id] = ($scores[$id] ?? 0) + $share / (self::FUSION + $rank + 1);
			}
		}
		arsort($scores);
		return array_replace($scores, $words + $meaning);
	}

	/**
	 * The passage at $position of the file $fileId, and the text around it, under the same live check: the person can open
	 * the file now, and it is still the version $etag.
	 *
	 * @return IaPassageText
	 * @throws DoesNotExistException the same for a file that is not theirs, one that changed and one that doesn't exist
	 * @throws Unavailable when Elasticsearch doesn't answer, or no document was read yet
	 */
	public function around(string $userId, int $fileId, int $position, string $etag): array {
		if ($this->access->file($userId, $fileId)?->getEtag() !== $etag) {
			throw new DoesNotExistException('No such passage');
		}
		$hits = array_filter($this->index->between($fileId, $position - self::AROUND, $position + self::AROUND), static fn (array $hit): bool => $hit['etag'] === $etag);
		$texts = array_column($hits, 'text', 'position');
		$quote = $texts[$position] ?? throw new DoesNotExistException('No such passage');
		$before = $after = $last = '';
		foreach ($texts as $at => $text) {
			[$repeated, $goesOn] = self::repeated($last, $text);
			$break = $last === '' || $repeated > 0 ? '' : "\n";
			if ($at < $position) {
				$before .= $break . substr($text, $goesOn);
			} elseif ($at === $position) {
				// The quote stays whole, as its source shows it.
				$before = substr($before, 0, strlen($before) - $repeated) . $break;
			} else {
				$after .= $break . substr($text, $goesOn);
			}
			$last = $text;
		}
		return ['before' => $before, 'quote' => $quote, 'after' => $after];
	}

	/**
	 * The reader opens a passage with the last sentences or lines of the one before it, after the name of their article.
	 * A stretch counts as repeated only when nothing else stands before it in $next, it starts a sentence or a line of
	 * $text, and in $next a line ends after it or, when it ends a sentence, a space follows. Any other likeness is the
	 * document's own words: nothing is trimmed, and a line break joins the two.
	 *
	 * @return array{int, int} how many bytes of $text's end $next repeats, and where in $next they end
	 */
	private static function repeated(#[\SensitiveParameter] string $text, #[\SensitiveParameter] string $next): array {
		$end = mb_strcut($text, -self::REPEATED, null, 'UTF-8');
		// From each sentence or line on, the longest stretch first.
		preg_match_all('/\n\K.|[.!?;:]\s\K[A-ZÁÉÍÓÚÑ¿¡«"(]/u', $end, $starts, PREG_OFFSET_CAPTURE);
		foreach ($starts[0] as [, $start]) {
			$stretch = substr($end, $start);
			$ends = preg_match('/[.!?;:]$/D', $stretch) ? '\s' : '\n';
			if (preg_match('/^(?:(' . self::ARTICLE . ')\s)?' . preg_quote($stretch, '/') . "(?=$ends|\\z)/u", $next, $opening) && str_contains($text, $opening[1] ?? '')) {
				return [strlen($stretch), strlen($opening[0])];
			}
		}
		return [0, 0];
	}
}
