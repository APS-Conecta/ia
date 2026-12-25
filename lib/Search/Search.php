<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Search;

use OCA\Ia\Access\Access;
use OCA\Ia\Refused;
use OCA\Ia\ResponseDefinitions;
use OCA\Ia\Unavailable;

/**
 * A question answered with passages of the documents its person can open (ADR 0008): the index is asked only for what is
 * under their Files, and each file is then checked live, as them, before any of its text leaves. What the check drops
 * is not told, and the next best takes its place.
 *
 * @psalm-import-type IaPassage from ResponseDefinitions
 */
class Search {
	/** The passages an answer holds at most (spec ia#208). */
	private const PASSAGES = 6;
	/** Passages asked of the index at a time: some of them are dropped. */
	private const PAGE = 50;
	/** Characters a question may have. */
	private const LONGEST = 1000;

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
				'name' => $file->getName(),
				'folder' => $this->access->path($userId, $file->getParent()),
				'place' => $hit['place'],
				'date' => $hit['date'],
			];
			if (count($passages) === self::PASSAGES) {
				break;
			}
		}
		return $passages;
	}
}
