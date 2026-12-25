<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Reading;

use OCA\Ia\Refused;
use OCA\Ia\Vendor\Smalot\PdfParser\Config;
use OCA\Ia\Vendor\Smalot\PdfParser\Parser;
use OCP\Files\File;
use OCP\ITempManager;
use Psr\Log\LoggerInterface;
use Throwable;
use XMLReader;
use ZipArchive;

/**
 * A file version as a Document: its text by page or section, and its page count (gestion-aio#162,
 * TextReader).
 *
 * - **TXT and MD** as they are; an MD heading starts a section.
 * - **PDF** through smalot/pdfparser, vendored with a prefix (scripts/vendor-pdfparser.sh). A PDF
 *   whose pages are mostly without text is a scan, which «IA» doesn't read in v1 (no OCR).
 * - **DOCX and ODT** through PHP's zip and XML readers; a heading starts a section; text boxes are
 *   read once, deleted changes and comments not at all; an ODT table's row is one line. A DOCX's
 *   page headers come first, each different one once: they may hold what the body doesn't say,
 *   such as the expiry date (APS-Conecta/ia#71). The page count is the larger of the file's own
 *   statistics and CHARS_PER_PAGE characters a page.
 * - **JSON** only as an IntraVox page (APS-Conecta/ia#148): its title, then its text, heading,
 *   news and links widgets' words, row by row; a heading starts a section.
 * - A file that won't open, or holds no text, is refused in Spanish; why is logged by its class
 *   and the file's id only, never its text.
 */
class TextReader {
	/** A page of text, about 500 words: what "about 10 pages" counts in when a file doesn't say. */
	private const CHARS_PER_PAGE = 3000;

	/** Letters below which a PDF page is a scanned image, not text; a PDF is a scan when most pages are. */
	private const SCAN_LETTERS = 40;

	private const READS = ['txt', 'md', 'pdf', 'docx', 'odt', 'json'];
	private const FORMATS = 'Por ahora «IA» revisa archivos PDF, DOCX, ODT, TXT y MD.';
	private const UNREADABLE = 'No se pudo leer el archivo: puede estar dañado o protegido con contraseña.';
	private const SCANNED = 'Es un documento escaneado: «IA» todavía no lee escaneos. Sube una versión con texto (PDF de texto, DOCX u ODT).';
	private const NO_TEXT = 'El archivo no tiene texto que «IA» pueda leer: puede estar vacío, ser un escaneo o estar protegido con contraseña.';
	/** A paragraph style that makes a DOCX heading: Word's own ids, in English or Spanish. */
	private const HEADING = '/^(heading|t[ií]?tulo|title)\s*\d*$/iu';

	public function __construct(
		private ITempManager $temp,
		private LoggerInterface $logger,
	) {
	}

	/** Whether «IA» reads files of $name's format. */
	public static function reads(string $name): bool {
		return in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), self::READS, true);
	}

	/** @throws Refused when «IA» can't read it */
	public function read(File $file): Document {
		$format = strtolower(pathinfo($file->getName(), PATHINFO_EXTENSION));
		if (!self::reads($file->getName())) {
			throw new Refused(self::FORMATS);
		}
		$content = (string)$file->getContent();
		try {
			$document = match ($format) {
				'txt' => self::plain($content, []),
				'md' => self::markdown($content),
				'json' => self::page($content),
				'pdf' => self::pdf($content),
				'docx' => $this->zipped($content, 'word/document.xml', 'docProps/app.xml', self::docx(...), '~<Pages>(\d+)</Pages>~', '~^word/header\d+\.xml$~'),
				'odt' => $this->zipped($content, 'content.xml', 'meta.xml', self::odt(...), '~meta:page-count="(\d+)"~', null),
			};
		} catch (Refused $e) {
			throw $e;
		} catch (Throwable $e) {
			$this->logger->warning('Could not read the file {id}: {class}', ['id' => $file->getId(), 'class' => $e::class]);
			throw new Refused(self::UNREADABLE);
		}
		if (preg_match('/\pL/u', $document->text) !== 1) {
			throw new Refused(self::NO_TEXT);
		}
		return $document;
	}

	/** @param array<int, string> $marks */
	private static function plain(string $content, array $marks): Document {
		$text = self::utf8($content);
		return new Document($text, self::pagesOf($text), $marks);
	}

	private static function markdown(string $content): Document {
		$text = self::utf8($content);
		preg_match_all('/^#{1,6}[ \t]+(.+?)[ \t#]*$/m', $text, $headings, PREG_OFFSET_CAPTURE);
		$marks = [];
		foreach ($headings[1] as $i => [$title]) {
			$marks[$headings[0][$i][1]] = Document::heading($title);
		}
		return new Document($text, self::pagesOf($text), $marks);
	}

	/**
	 * An IntraVox page: the header row's widgets, each row's, then the side columns', each area's
	 * by column and order. Text may be HTML: its tags go, a block's end being a line's.
	 *
	 * @throws Refused when the JSON is no page
	 * @throws Blank when its widgets hold no text
	 */
	private static function page(string $content): Document {
		$page = json_decode(self::utf8($content), true);
		if (!is_array($page['layout']['rows'] ?? null)) {
			throw new Refused(self::FORMATS);
		}
		$layout = $page['layout'];
		$areas = [$layout['headerRow'] ?? [], ...$layout['rows'], $layout['sideColumns']['left'] ?? [], $layout['sideColumns']['right'] ?? []];
		[$text, $marks] = self::paragraph('', [], (string)($page['title'] ?? ''), true);
		$titled = strlen($text);
		foreach ($areas as $area) {
			$widgets = $area['widgets'] ?? [];
			usort($widgets, static fn (array $a, array $b): int => [$a['column'] ?? 1, $a['order'] ?? 1] <=> [$b['column'] ?? 1, $b['order'] ?? 1]);
			foreach ($widgets as $widget) {
				$type = $widget['type'] ?? null;
				$words = match ($type) {
					'text', 'heading' => [$widget['content'] ?? ''],
					'news' => [$widget['title'] ?? ''],
					'links' => array_merge([$widget['title'] ?? ''], ...array_map(static fn (array $link): array => [$link['title'] ?? '', $link['text'] ?? ''], $widget['items'] ?? [])),
					default => [],
				};
				foreach ($words as $html) {
					$line = html_entity_decode(strip_tags((string)preg_replace('~<(br|/p|/li|/h[1-6]|/tr|/div|/td|/th|/blockquote|/pre)\b[^>]*>~i', "$0\n", $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
					if (trim($line) !== '') {
						[$text, $marks] = self::paragraph($text, $marks, $line, $type === 'heading');
					}
				}
			}
		}
		if (strlen($text) === $titled) {
			throw new Blank(self::NO_TEXT);
		}
		$text = rtrim($text);
		return new Document($text, self::pagesOf($text), $marks);
	}

	private static function pdf(string $content): Document {
		$config = new Config();
		$config->setRetainImageContent(false);
		$pages = (new Parser([], $config))->parseContent($content)->getPages();
		if ($pages === []) {
			throw new Refused(self::UNREADABLE);
		}
		$text = '';
		$marks = [];
		$images = 0;
		foreach (array_values($pages) as $i => $page) {
			$pageText = trim(self::utf8($page->getText()));
			$images += (int)preg_match_all('/\pL/u', $pageText) < self::SCAN_LETTERS ? 1 : 0;
			$marks[strlen($text)] = 'Página ' . ($i + 1);
			$text .= $pageText . "\n\n";
		}
		if ($images * 2 > count($pages)) {
			throw new Scanned(self::SCANNED);
		}
		return new Document(rtrim($text), count($pages), $marks);
	}

	/**
	 * A DOCX or ODT: $body's XML read by $read into text and section marks, after the text of the
	 * parts whose names $headers matches, each different one once; and the page count from
	 * $statistics when $pageCount finds one there.
	 *
	 * @param callable(string): array{0: string, 1: array<int, string>} $read
	 */
	private function zipped(string $content, string $body, string $statistics, callable $read, string $pageCount, ?string $headers): Document {
		$path = $this->temp->getTemporaryFile();
		$above = [];
		try {
			file_put_contents($path, $content);
			$zip = new ZipArchive();
			if ($zip->open($path, ZipArchive::RDONLY) !== true) {
				throw new Refused(self::UNREADABLE);
			}
			$xml = $zip->getFromName($body);
			$stats = (string)$zip->getFromName($statistics);
			for ($i = 0; $i < $zip->numFiles; $i++) {
				$name = (string)$zip->getNameIndex($i);
				if ($headers !== null && preg_match($headers, $name) === 1) {
					$above[$name] = (string)$zip->getFromIndex($i);
				}
			}
			$zip->close();
		} finally {
			unlink($path);
		}
		if ($xml === false) {
			throw new Refused(self::UNREADABLE);
		}
		ksort($above, SORT_NATURAL);
		$errors = libxml_use_internal_errors(true);
		try {
			[$text, $marks] = $read($xml);
			$header = implode("\n", array_unique(array_filter(array_map(static fn (string $part): string => $read($part)[0], $above), static fn (string $part): bool => $part !== '')));
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors($errors);
		}
		if ($header !== '') {
			$shift = strlen($header) + 1;
			$marks = array_combine(array_map(static fn (int $at): int => $at + $shift, array_keys($marks)), $marks);
			$text = "$header\n$text";
		}
		$stated = preg_match($pageCount, $stats, $count) === 1 ? (int)$count[1] : 0;
		return new Document($text, max($stated, self::pagesOf($text)), $marks);
	}

	/**
	 * word/document.xml's paragraphs, or a page header's. A paragraph styled as a heading, or with
	 * an outline level above body text, starts a section; a paragraph inside another (a text box)
	 * joins it, and mc:Fallback, which repeats a text box for older readers, is skipped.
	 *
	 * @return array{0: string, 1: array<int, string>}
	 */
	private static function docx(string $xml): array {
		$reader = self::reader($xml);
		$text = '';
		$marks = [];
		$paragraph = '';
		$heading = false;
		$depth = 0;
		$skip = 0;
		while ($reader->read()) {
			$name = $reader->localName;
			$element = $reader->nodeType === XMLReader::ELEMENT;
			$end = $reader->nodeType === XMLReader::END_ELEMENT;
			if ($name === 'Fallback' && (($element && !$reader->isEmptyElement) || $end)) {
				$skip += $element ? 1 : -1;
				continue;
			}
			if ($skip > 0) {
				continue;
			}
			if ($name === 'p' && (($element && !$reader->isEmptyElement) || $end)) {
				if ($element && $depth++ === 0) {
					[$paragraph, $heading] = ['', false];
				} elseif ($end && --$depth === 0) {
					[$text, $marks] = self::paragraph($text, $marks, $paragraph, $heading);
				} elseif ($end) {
					$paragraph .= "\n";
				}
				continue;
			}
			if ($depth === 0 || !$element) {
				continue;
			}
			$paragraph .= match ($name) {
				't' => $reader->readString(),
				'tab' => "\t",
				'br', 'cr' => "\n",
				default => '',
			};
			$value = (string)$reader->getAttributeNs('val', $reader->namespaceURI);
			$heading = $heading || ($depth === 1 && (($name === 'pStyle' && preg_match(self::HEADING, $value) === 1) || ($name === 'outlineLvl' && (int)$value < 9)));
		}
		return [rtrim($text), $marks];
	}

	/**
	 * content.xml's paragraphs and headings (text:h starts a section), their spaces, tabs and
	 * line breaks; tracked deletions and comments are skipped. A table's row is one line: its
	 * cells apart by a tab, an empty one included, each cell's paragraphs joined by a space.
	 *
	 * @return array{0: string, 1: array<int, string>}
	 */
	private static function odt(string $xml): array {
		$reader = self::reader($xml);
		$text = '';
		$marks = [];
		$paragraph = '';
		$heading = false;
		$depth = 0;
		$skip = 0;
		/** @var ?list<string> $row the cells of the table row being read */
		$row = null;
		$cell = null;
		while ($reader->read()) {
			$name = $reader->localName;
			$element = $reader->nodeType === XMLReader::ELEMENT;
			$end = $reader->nodeType === XMLReader::END_ELEMENT;
			if (($name === 'tracked-changes' || $name === 'annotation') && (($element && !$reader->isEmptyElement) || $end)) {
				$skip += $element ? 1 : -1;
				continue;
			}
			if ($skip > 0) {
				continue;
			}
			if ($name === 'table-row' && $depth === 0 && (($element && !$reader->isEmptyElement) || $end)) {
				if ($element) {
					$row = [];
				} else {
					$text .= implode("\t", $row ?? []) . "\n";
					$row = null;
				}
				continue;
			}
			if ($name === 'table-cell' && $depth === 0 && $row !== null && ($element || $end)) {
				if ($element && $reader->isEmptyElement) {
					$row[] = '';
				} elseif ($element) {
					$cell = '';
				} else {
					$row[] = (string)$cell;
					$cell = null;
				}
				continue;
			}
			if (($name === 'p' || $name === 'h') && (($element && !$reader->isEmptyElement) || $end)) {
				if ($element && $depth++ === 0) {
					[$paragraph, $heading] = ['', $name === 'h'];
				} elseif ($end && --$depth === 0 && $cell !== null) {
					$cell = trim($cell . ' ' . trim($paragraph));
				} elseif ($end && $depth === 0) {
					[$text, $marks] = self::paragraph($text, $marks, $paragraph, $heading);
				} elseif ($end) {
					$paragraph .= "\n";
				}
				continue;
			}
			if ($depth === 0) {
				continue;
			}
			if ($reader->nodeType === XMLReader::TEXT || $reader->nodeType === XMLReader::SIGNIFICANT_WHITESPACE) {
				$paragraph .= $reader->value;
			} elseif ($element) {
				$paragraph .= match ($name) {
					's' => str_repeat(' ', max(1, (int)$reader->getAttributeNs('c', $reader->namespaceURI))),
					'tab' => "\t",
					'line-break' => "\n",
					default => '',
				};
			}
		}
		return [rtrim($text), $marks];
	}

	/**
	 * $text with $paragraph added as its own line; a heading's line starts a section.
	 *
	 * @param array<int, string> $marks
	 * @return array{0: string, 1: array<int, string>}
	 */
	private static function paragraph(string $text, array $marks, string $paragraph, bool $heading): array {
		$paragraph = trim($paragraph);
		if ($heading && $paragraph !== '') {
			$marks[strlen($text)] = Document::heading($paragraph);
		}
		return [$text . $paragraph . "\n", $marks];
	}

	private static function reader(string $xml): XMLReader {
		$reader = new XMLReader();
		if (!$reader->XML($xml, null, LIBXML_NONET | LIBXML_COMPACT)) {
			throw new Refused(self::UNREADABLE);
		}
		return $reader;
	}

	/** $content in UTF-8 with \n line ends, without a byte order mark. */
	private static function utf8(string $content): string {
		if (str_starts_with($content, "\u{FEFF}")) {
			$content = substr($content, 3);
		}
		if (!mb_check_encoding($content, 'UTF-8')) {
			$content = (string)mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
		}
		return str_replace(["\r\n", "\r"], "\n", $content);
	}

	private static function pagesOf(string $text): int {
		return max(1, (int)ceil(mb_strlen($text) / self::CHARS_PER_PAGE));
	}
}
