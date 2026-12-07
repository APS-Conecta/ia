<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Tests\Tools;

use DOMDocument;
use DOMXPath;
use ZipArchive;

/**
 * The Acta quality check's report (APS-Conecta/ia#67), through its command line: compare.php finds
 * each synthetic meeting's expected Acuerdos and Pendientes in its Acta, an ODT laid out as «IA»
 * writes one (an «Acuerdos» table under «ACUERDOS Y COMPROMISOS», paragraphs under «PENDIENTES»).
 * The quality check with staff (APS-Conecta/ia#69): compare.php's pass mark, and the script page
 * and the checker sheet generate.py writes for each meeting.
 */
final class ActaQualityTest extends ToolTestCase {
	protected const TOOL = __DIR__ . '/../../tools/acta-quality';
	/** What an Acta may say that the report must never print. */
	private const SENTINEL = 'centinela-7f3a';
	/** The key's one Acuerdo and one Pendiente, as generate.py writes them. */
	private const KEY = [
		'acuerdos' => [['about' => ['vacun'], 'responsible' => ['herrera'], 'deadline' => ['9 de diciembre', 'nueve de diciembre', '9/12']]],
		'pendientes' => [['about' => ['refrigerador']]],
	];
	/** A row of the «Acuerdos» table that names KEY's one Acuerdo by topic, responsible and deadline. */
	private const FOUND = ['1', 'Vacunatorio', 'Herrera', '9/12'];
	/** The report's lines for consejo when its Acta's one «Acuerdos» row finds KEY's one Acuerdo and a paragraph finds its one Pendiente. */
	private const ONE_OF_ONE = "Consejo: Acuerdos 1 of 1, Pendientes 1 of 1\n  Acuerdos rows: 1; naming the topic of 1, the responsible of 1, the deadline of 1\n";

	public function testAnActaThatNamesEachItemFindsThemWhateverTheirCaseAndAccents(): void {
		$this->acta('consejo', [['1', 'Coordinar el VACUNATORIO móvil. ' . self::SENTINEL, 'Paula HÉRRERA', 'Nueve de Diciembre']], ['Compra del Refrigerador de vacunas.']);
		[$code, $out] = $this->compare(['consejo' => self::KEY]);
		self::assertSame(0, $code, $out);
		self::assertSame(self::ONE_OF_ONE
			. "Acuerdos: 1 of 1 (100.0 %)\nPendientes: 1 of 1 (100.0 %)\n", $out);
		self::assertStringNotContainsString(self::SENTINEL, $out);
	}

	public function testAnAcuerdoWithAnotherTopicResponsibleOrDeadlineIsNotFoundAndTheBreakdownSaysWhich(): void {
		foreach ([
			'topic' => [['1', 'Revisar las agendas', 'Paula Herrera', '9 de diciembre'], [0, 1, 1]],
			'responsible' => [['1', 'Vacunatorio móvil', 'Paula Herreras', '9 de diciembre'], [1, 0, 1]],
			'deadline' => [['1', 'Vacunatorio móvil', 'Paula Herrera', '19 de diciembre'], [1, 1, 0]],
			'numeric deadline' => [['1', 'Vacunatorio móvil', 'Paula Herrera', '19/12'], [1, 1, 0]],
			'columns swapped' => [['1', 'Vacunatorio móvil con Paula Herrera el 9 de diciembre', '', ''], [1, 0, 0]],
			'a stem inside a word' => [['1', 'Desvacunar', 'Paula Herrera', '9 de diciembre'], [0, 1, 1]],
		] as $case => [$row, [$topic, $responsible, $deadline]]) {
			$this->acta('consejo', [$row], []);
			[$code, $out] = $this->compare(['consejo' => self::KEY]);
			self::assertSame(0, $code, $out);
			self::assertStringStartsWith("Consejo: Acuerdos 0 of 1, Pendientes 0 of 1\n"
				. "  Acuerdos rows: 1; naming the topic of $topic, the responsible of $responsible, the deadline of $deadline\n", $out, $case);
		}
	}

	public function testOneRowOrParagraphIsFoundForOneExpectedItemOnly(): void {
		$twice = ['acuerdos' => [self::KEY['acuerdos'][0], self::KEY['acuerdos'][0]], 'pendientes' => [self::KEY['pendientes'][0], self::KEY['pendientes'][0]]];
		$this->acta('consejo', [self::FOUND], ['Refrigerador']);
		self::assertStringStartsWith("Consejo: Acuerdos 1 of 2, Pendientes 1 of 2\n", $this->compare(['consejo' => $twice])[1]);
		$this->acta('consejo', [self::FOUND, ['2', 'Vacunación', 'Herrera', 'nueve de diciembre']], ['Refrigerador', 'Otro refrigerador']);
		self::assertStringStartsWith("Consejo: Acuerdos 2 of 2, Pendientes 2 of 2\n", $this->compare(['consejo' => $twice])[1]);
	}

	public function testOnlyTheAcuerdosTableAndTheParagraphsUnderPendientesCount(): void {
		// The heading row, another table, and a Pendiente written under another heading.
		$this->acta('consejo', [], ['Refrigerador'], 'OBSERVACIONES Y ALERTAS', array_slice(self::FOUND, 1));
		[$code, $out] = $this->compare(['consejo' => self::KEY]);
		self::assertSame(0, $code, $out);
		self::assertStringStartsWith("Consejo: Acuerdos 0 of 1, Pendientes 0 of 1\n  Acuerdos rows: 0; naming the topic of 0, the responsible of 0, the deadline of 0\n", $out);
	}

	public function testAMeetingWithNoReadableActaFindsNothingAndTheTotalsCountIt(): void {
		$this->acta('consejo', [self::FOUND], ['Refrigerador']);
		// Not a zip; a zip with no content.xml; a content.xml that is not XML; and no file (calidad).
		file_put_contents("$this->dir/actas/sector.odt", 'not a zip');
		foreach (['programa' => ['mimetype' => 'application/vnd.oasis.opendocument.text'], 'caso' => ['content.xml' => '<office:document-content']] as $slug => $entries) {
			$zip = new ZipArchive();
			$zip->open("$this->dir/actas/$slug.odt", ZipArchive::CREATE);
			array_walk($entries, static fn (string $content, string $name): bool => $zip->addFromString($name, $content));
			$zip->close();
		}
		[$code, $out] = $this->compare(['consejo' => self::KEY, 'sector' => self::KEY, 'programa' => self::KEY, 'caso' => self::KEY, 'calidad' => self::KEY]);
		self::assertSame(0, $code, $out);
		self::assertSame(self::ONE_OF_ONE
			. implode('', array_map(static fn (string $title): string => "$title: no Acta, Acuerdos 0 of 1, Pendientes 0 of 1\n", ['Sector', 'Programa', 'Caso', 'Calidad']))
			. "Acuerdos: 1 of 5 (20.0 %)\nPendientes: 1 of 5 (20.0 %)\n", $out);
	}

	public function testAKeyItCannotUseIsRefusedWithNothingOnStdout(): void {
		$acuerdo = self::KEY['acuerdos'][0];
		// A key of one meeting titled A, its Acuerdos and Pendientes changed by $items.
		$one = static fn (array $items): array => ['meetings' => [['slug' => 'a', 'title' => 'A', ...self::KEY, ...$items]]];
		foreach ([
			'no meetings' => ['meetings' => []],
			'no title' => ['meetings' => [['slug' => 'a', ...self::KEY]]],
			'no Pendientes' => $one(['pendientes' => []]),
			'an Acuerdo with no deadline' => $one(['acuerdos' => [['about' => ['x'], 'responsible' => ['y']]]]),
			'an empty responsible' => $one(['acuerdos' => [[...$acuerdo, 'responsible' => []]]]),
			'a responsible not a string' => $one(['acuerdos' => [[...$acuerdo, 'responsible' => [3]]]]),
		] as $case => $key) {
			file_put_contents("$this->dir/key.json", json_encode($key));
			[$code, $out] = self::script('compare.php', "$this->dir/key.json", "$this->dir/actas");
			self::assertSame([2, ''], [$code, $out], $case);
		}
		self::assertSame([2, ''], array_slice(self::script('compare.php'), 0, 2), 'no arguments');
		self::assertSame([2, ''], array_slice(self::script('compare.php', '--pass-mark'), 0, 2), 'the pass mark with no key');
	}

	public function testThePassLineCountsAcuerdosAndPendientesTogetherAndPassesAt90PercentButNotJustUnder(): void {
		foreach ([
			'at 90 %' => [9, 10, 0, "Pendientes 8 of 9\n", "Pendientes: 8 of 9 (88.9 %)\nAcuerdos and Pendientes: 9 of 10 (90.0 %), pass mark 90 %: passes\n"],
			// The share just under 90 % that a whole percent rounds up to it.
			'just under 90 %' => [26, 29, 1, "Pendientes 25 of 28\n", "Pendientes: 25 of 28 (89.3 %)\nAcuerdos and Pendientes: 26 of 29 (89.7 %), pass mark 90 %: fails\n"],
		] as $case => [$found, $of, $exit, $meetingLine, $totals]) {
			// KEY's one Acuerdo, found, and $of - 1 Pendientes, of which the Acta names the first $found - 1.
			$pendientes = array_map(static fn (int $n): string => sprintf('tema%03d', $n), range(1, $of - 1));
			$this->acta('consejo', [self::FOUND], array_slice($pendientes, 0, $found - 1));
			[$code, $out] = $this->compare(['consejo' => [...self::KEY, 'pendientes' => array_map(static fn (string $about): array => ['about' => [$about]], $pendientes)]], '--pass-mark');
			self::assertSame($exit, $code, $case);
			self::assertSame("Consejo: Acuerdos 1 of 1, $meetingLine  Acuerdos rows: 1; naming the topic of 1, the responsible of 1, the deadline of 1\n"
				. "Acuerdos: 1 of 1 (100.0 %)\n$totals", $out, $case);
		}
	}

	public function testAMeetingWithNoActaCountsAgainstThePassMark(): void {
		$this->acta('consejo', [self::FOUND], ['Refrigerador']);
		[$code, $out] = $this->compare(['consejo' => self::KEY, 'sector' => self::KEY], '--pass-mark');
		self::assertSame(1, $code, $out);
		self::assertSame(self::ONE_OF_ONE . "Sector: no Acta, Acuerdos 0 of 1, Pendientes 0 of 1\n"
			. "Acuerdos: 1 of 2 (50.0 %)\nPendientes: 1 of 2 (50.0 %)\nAcuerdos and Pendientes: 2 of 4 (50.0 %), pass mark 90 %: fails\n", $out);
	}

	public function testEachScriptPageHoldsItsCastAndItsLinesInOrderAndNoExpectedItemOutsideThem(): void {
		$meetings = $this->pages();
		foreach ($meetings as $slug => $meeting) {
			$page = self::page("$this->dir/guion-$slug.html")->query('//body')->item(0)->textContent;
			self::assertStringContainsString($meeting['title'], $page);
			foreach ($meeting['people'] as $name => [, $role]) {
				self::assertStringContainsString("$name — $role", $page);
			}
			$at = 0;
			foreach ($meeting['lines'] as $n => [$speaker, $line]) {
				$found = strpos($page, "$speaker: $line", $at);
				self::assertNotFalse($found, "$slug: line $n, by $speaker, in order");
				$at = $found + 1;
			}
			// The page without its lines, as the one «Acuerdos» row and the one Pendiente of an Acta.
			$rest = str_replace(array_column($meeting['lines'], 1), '', $page);
			$this->acta($slug, [['1', $rest, $rest, $rest]], [$rest]);
		}
		// Outside its lines, no page names a topic or a deadline of its key's Acuerdos, nor a Pendiente, as compare.php finds them.
		$out = $this->compare($meetings)[1];
		foreach ($meetings as $meeting) {
			self::assertMatchesRegularExpression('/^' . preg_quote(self::found($meeting, 0), '/')
				. '\n  Acuerdos rows: 1; naming the topic of 0, the responsible of \d+, the deadline of 0$/m', $out);
		}
	}

	public function testEachCheckerSheetHoldsEveryExpectedItemInARowOfItsOwnWithABoxToTick(): void {
		$meetings = $this->pages();
		foreach ($meetings as $slug => $meeting) {
			$path = self::page("$this->dir/revision-$slug.html");
			$rows = array_map(static fn ($row): array => array_map(static fn ($cell): string => trim($cell->textContent), iterator_to_array($path->query('td', $row))), iterator_to_array($path->query('//tr[td]')));
			self::assertCount(count($meeting['acuerdos']) + count($meeting['pendientes']), $rows, $slug);
			self::assertSame(array_fill(0, count($rows), '☐'), array_column($rows, 0), "$slug: a box to tick on each row");
			self::assertStringContainsString('Marcados: ____ de ' . count($rows), $path->query('//body')->item(0)->textContent);
			$acuerdos = array_slice($rows, 0, count($meeting['acuerdos']));
			foreach ($acuerdos as [, , $responsible]) {
				self::assertArrayHasKey($responsible, $meeting['people'], "$slug: each responsible by their name in the cast");
			}
			// The sheet typed into an Acta: its Acuerdos as the «Acuerdos» table, its Pendientes under «PENDIENTES».
			$this->acta($slug, $acuerdos, array_column(array_slice($rows, count($acuerdos)), 1));
		}
		// compare.php finds every expected item of each key in the Acta typed from its sheet.
		$out = $this->compare($meetings)[1];
		foreach ($meetings as $meeting) {
			self::assertStringContainsString(self::found($meeting, 1) . "\n", $out);
		}
	}

	/**
	 * Writes $slug's Acta: the «Acuerdos» table with its heading row and $rows, the paragraphs
	 * $pendientes under the heading $heading, and a second table holding $other.
	 *
	 * @param list<list<string>> $rows
	 * @param list<string> $pendientes
	 * @param list<string> $other
	 */
	private function acta(string $slug, array $rows, array $pendientes, string $heading = 'PENDIENTES', array $other = []): void {
		$p = static fn (string $text): string => '<text:p>' . htmlspecialchars($text, ENT_XML1) . '</text:p>';
		$row = static fn (array $cells): string => '<table:table-row>' . implode('', array_map(static fn (string $cell): string => "<table:table-cell>{$p($cell)}</table:table-cell>", $cells)) . '</table:table-row>';
		$content = '<?xml version="1.0" encoding="UTF-8"?><office:document-content xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0" '
			. 'xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0" xmlns:table="urn:oasis:names:tc:opendocument:xmlns:table:1.0"><office:body><office:text>'
			. '<text:h text:outline-level="1">ACUERDOS Y COMPROMISOS</text:h><table:table table:name="Acuerdos">' . $row(['N°', 'Acuerdo', 'Responsable', 'Plazo'])
			. implode('', array_map($row, $rows)) . '</table:table>'
			. '<table:table table:name="Asistentes">' . $row(['Nombre', 'Cargo']) . $row(['1', ...$other]) . '</table:table>'
			. "<text:h text:outline-level=\"1\">$heading</text:h>" . implode('', array_map($p, $pendientes))
			. '<text:h text:outline-level="1">PRÓXIMA REUNIÓN</text:h>' . $p('Refrigerador') . '</office:text></office:body></office:document-content>';
		@mkdir("$this->dir/actas");
		$zip = new ZipArchive();
		$zip->open("$this->dir/actas/$slug.odt", ZipArchive::CREATE | ZipArchive::OVERWRITE);
		$zip->addFromString('mimetype', 'application/vnd.oasis.opendocument.text');
		$zip->addFromString('content.xml', $content);
		$zip->close();
	}

	/**
	 * Runs compare.php, with $flags, on a key of $meetings, each slug's title its own, capitalized.
	 *
	 * @param array<string, array<string, mixed>> $meetings
	 * @return array{int, string, string}
	 */
	private function compare(array $meetings, string ...$flags): array {
		$key = ['meetings' => array_map(static fn (string $slug, array $items): array => ['slug' => $slug, 'title' => ucfirst($slug), ...$items], array_keys($meetings), $meetings)];
		file_put_contents("$this->dir/key.json", json_encode($key));
		@mkdir("$this->dir/actas");
		return self::script('compare.php', ...[...$flags, "$this->dir/key.json", "$this->dir/actas"]);
	}

	/**
	 * Writes each synthetic meeting's pages in the test's directory, as generate.py --pages does.
	 *
	 * @return array<string, array<string, mixed>> generate.py's MEETINGS by slug, each meeting's
	 *                                             script and its key, read without leaving bytecode in tools/
	 */
	private function pages(): array {
		[$code, , $err] = self::script('generate.py', '--pages', $this->dir);
		self::assertSame(0, $code, $err);
		exec('python3 -B -c ' . escapeshellarg('import json, sys; sys.path.insert(0, sys.argv[1]); from generate import MEETINGS; print(json.dumps(MEETINGS))') . ' ' . escapeshellarg(self::TOOL), $json, $code);
		self::assertSame(0, $code, 'generate.py\'s MEETINGS');
		return array_column(json_decode(implode('', $json), true, flags: JSON_THROW_ON_ERROR), null, 'slug');
	}

	/**
	 * The report's line for $meeting when its Acta finds all ($share 1) or none ($share 0) of its
	 * expected Acuerdos and Pendientes.
	 *
	 * @param array<string, mixed> $meeting
	 */
	private static function found(array $meeting, int $share): string {
		[$acuerdos, $pendientes] = [count($meeting['acuerdos']), count($meeting['pendientes'])];
		return "{$meeting['title']}: Acuerdos " . $share * $acuerdos . " of $acuerdos, Pendientes " . $share * $pendientes . " of $pendientes";
	}

	/** The HTML page $file, to query. */
	private static function page(string $file): DOMXPath {
		self::assertFileExists($file);
		$dom = new DOMDocument();
		self::assertTrue(@$dom->loadHTML((string)file_get_contents($file)), $file);
		return new DOMXPath($dom);
	}
}
