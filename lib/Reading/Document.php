<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Reading;

/**
 * A file version as TextReader read it: its text, its length in pages, and where each part of
 * the text stands: a page of a PDF, a section of a DOCX, ODT, MD or IntraVox page (its heading), otherwise the
 * line.
 */
final class Document {
	/**
	 * @param array<int, string> $marks the byte offset where each page or section starts, and its name
	 */
	public function __construct(
		public readonly string $text,
		public readonly int $pages,
		private readonly array $marks = [],
	) {
	}

	/** The mark of a section that starts at the heading $text: «Sección «Alcance»». */
	public static function heading(string $text): string {
		return "Sección «{$text}»";
	}

	/** Where the text at byte $offset stands, as a person finds it: «Página 2», «Sección «Alcance»», «Línea 14». */
	public function where(int $offset): string {
		$name = null;
		foreach ($this->marks as $start => $mark) {
			if ($start > $offset) {
				break;
			}
			$name = $mark;
		}
		return $name ?? 'Línea ' . (substr_count($this->text, "\n", 0, $offset) + 1);
	}

	/**
	 * The text under the heading that reads $heading, up to the next heading or page, without the
	 * heading's own line; null when no heading reads $heading.
	 */
	public function section(string $heading): ?string {
		$start = array_search(self::heading($heading), $this->marks, true);
		if ($start === false) {
			return null;
		}
		$next = array_filter(array_keys($this->marks), static fn (int $at): bool => $at > $start);
		$section = substr($this->text, $start, ($next === [] ? strlen($this->text) : min($next)) - $start);
		return (string)strstr($section, "\n");
	}
}
