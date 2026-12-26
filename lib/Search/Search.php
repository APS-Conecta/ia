<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Search;

use OCA\Ia\Access\Access;
use OCA\Ia\Refused;
use OCA\Ia\ResponseDefinitions;
use OCA\Ia\Unavailable;
use OCP\AppFramework\Db\DoesNotExistException;

/**
 * A question answered with passages of the documents its person can open (ADR 0008): the index is asked only for what is
 * under their Files, and each file is then checked live, as them, before any of its text leaves. What the check drops
 * is not told, and the next best takes its place.
 *
 * @psalm-import-type IaPassage from ResponseDefinitions
 * @psalm-import-type IaPassageText from ResponseDefinitions
 */
class Search {
	/** The passages an answer holds at most (spec ia#208). */
	private const PASSAGES = 6;
	/** Passages asked of the index at a time: some of them are dropped. */
	private const PAGE = 50;
	/** Characters a question may have. */
	private const LONGEST = 1000;
	/** Passages shown on each side of a quote. */
	private const AROUND = 2;
	/** Bytes at a passage's end within which the reader takes what the next one repeats: up to 52 tokens. */
	private const REPEATED = 600;
	/** The name of its article that a passage opens with, as the reader writes it: «Artículo 13.-», «Artículo 5 bis.-». */
	private const ARTICLE = '(?:Art[íi]culo|ART[ÍI]CULO)\s[^\n.\-–]+(?:\.º[^\n.\-–]*)?[.\-–]+';

	public function __construct(
		private Access $access,
		private PassageIndex $index,
	) {
	}

	/**
	 * @return list<IaPassage> the best first
	 * @throws Refused when $question is empty, no text in UTF-8, or too long
	 * @throws Unavailable when Elasticsearch doesn't answer, or no document was read yet
	 */
	public function ask(string $userId, #[\SensitiveParameter] string $question): array {
		if (!mb_check_encoding($question, 'UTF-8') || trim($question) === '') {
			throw new Refused('Escribe tu pregunta.');
		}
		if (mb_strlen($question) > self::LONGEST) {
			throw new Refused('Tu pregunta puede tener hasta ' . self::LONGEST . ' caracteres.');
		}
		$files = [];
		$passages = [];
		foreach ($this->index->search($question, $this->access->roots($userId), self::PAGE) as $hit) {
			$file = $files[$hit['file']] ??= $this->access->file($userId, $hit['file']) ?? false;
			// A file changed since it was read may no longer say this.
			if ($file === false || $file->getEtag() !== $hit['etag']) {
				continue;
			}
			$passages[] = [
				'quote' => $hit['text'],
				'fileId' => $hit['file'],
				'position' => $hit['position'],
				'etag' => $hit['etag'],
				'name' => $file->getName(),
				'folder' => $this->access->path($userId, $file->getParent()),
				'place' => $hit['place'],
				'scanned' => $hit['scanned'],
				'date' => $hit['date'],
			];
			if (count($passages) === self::PASSAGES) {
				break;
			}
		}
		return $passages;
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
