<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Tests\Tools;

use PHPUnit\Framework\TestCase;
use ZipArchive;

/**
 * The Acta quality check's report (APS-Conecta/ia#67), through its command line: compare.php finds
 * each synthetic meeting's expected Acuerdos and Pendientes in its Acta, an ODT laid out as «IA»
 * writes one (an «Acuerdos» table under «ACUERDOS Y COMPROMISOS», paragraphs under «PENDIENTES»).
 */
final class ActaQualityTest extends TestCase {
	private const COMPARE = __DIR__ . '/../../tools/acta-quality/compare.php';
	/** What an Acta may say that the report must never print. */
	private const SENTINEL = 'centinela-7f3a';
	/** The key's one Acuerdo and one Pendiente, as generate.py writes them. */
	private const KEY = [
		'acuerdos' => [['about' => ['vacun'], 'responsible' => ['herrera'], 'deadline' => ['9 de diciembre', 'nueve de diciembre', '9/12']]],
		'pendientes' => [['about' => ['refrigerador']]],
	];

	private string $dir;

	protected function setUp(): void {
		$this->dir = sys_get_temp_dir() . '/acta-quality-' . bin2hex(random_bytes(4));
		mkdir($this->dir);
	}

	protected function tearDown(): void {
		exec('rm -rf ' . escapeshellarg($this->dir));
	}

	public function testAnActaThatNamesEachItemFindsThemWhateverTheirCaseAndAccents(): void {
		$this->acta('consejo', [['1', 'Coordinar el VACUNATORIO móvil. ' . self::SENTINEL, 'Paula HÉRRERA', 'Nueve de Diciembre']], ['Compra del Refrigerador de vacunas.']);
		[$code, $out] = $this->compare(['consejo' => self::KEY]);
		self::assertSame(0, $code, $out);
		self::assertSame("Consejo: Acuerdos 1 of 1, Pendientes 1 of 1\nAcuerdos: 1 of 1 (100.0 %)\nPendientes: 1 of 1 (100.0 %)\n", $out);
		self::assertStringNotContainsString(self::SENTINEL, $out);
	}

	public function testAnAcuerdoWithAnotherTopicResponsibleOrDeadlineIsNotFound(): void {
		foreach ([
			'topic' => ['1', 'Revisar las agendas', 'Paula Herrera', '9 de diciembre'],
			'responsible' => ['1', 'Vacunatorio móvil', 'Paula Herreras', '9 de diciembre'],
			'deadline' => ['1', 'Vacunatorio móvil', 'Paula Herrera', '19 de diciembre'],
			'numeric deadline' => ['1', 'Vacunatorio móvil', 'Paula Herrera', '19/12'],
			'columns swapped' => ['1', 'Vacunatorio móvil con Paula Herrera el 9 de diciembre', '', ''],
			'a stem inside a word' => ['1', 'Desvacunar', 'Paula Herrera', '9 de diciembre'],
		] as $case => $row) {
			$this->acta('consejo', [$row], []);
			[$code, $out] = $this->compare(['consejo' => self::KEY]);
			self::assertSame(0, $code, $out);
			self::assertStringStartsWith("Consejo: Acuerdos 0 of 1, Pendientes 0 of 1\n", $out, $case);
		}
	}

	public function testOneRowOrParagraphIsFoundForOneExpectedItemOnly(): void {
		$twice = ['acuerdos' => [self::KEY['acuerdos'][0], self::KEY['acuerdos'][0]], 'pendientes' => [self::KEY['pendientes'][0], self::KEY['pendientes'][0]]];
		$this->acta('consejo', [['1', 'Vacunatorio', 'Herrera', '9/12']], ['Refrigerador']);
		self::assertStringStartsWith("Consejo: Acuerdos 1 of 2, Pendientes 1 of 2\n", $this->compare(['consejo' => $twice])[1]);
		$this->acta('consejo', [['1', 'Vacunatorio', 'Herrera', '9/12'], ['2', 'Vacunación', 'Herrera', 'nueve de diciembre']], ['Refrigerador', 'Otro refrigerador']);
		self::assertStringStartsWith("Consejo: Acuerdos 2 of 2, Pendientes 2 of 2\n", $this->compare(['consejo' => $twice])[1]);
	}

	public function testOnlyTheAcuerdosTableAndTheParagraphsUnderPendientesCount(): void {
		// The heading row, another table, and a Pendiente written under another heading.
		$this->acta('consejo', [], ['Refrigerador'], 'OBSERVACIONES Y ALERTAS', ['Vacunatorio', 'Herrera', '9/12']);
		[$code, $out] = $this->compare(['consejo' => self::KEY]);
		self::assertSame(0, $code, $out);
		self::assertStringStartsWith("Consejo: Acuerdos 0 of 1, Pendientes 0 of 1\n", $out);
	}

	public function testAMeetingWithNoReadableActaFindsNothingAndTheTotalsCountIt(): void {
		$this->acta('consejo', [['1', 'Vacunatorio', 'Herrera', '9/12']], ['Refrigerador']);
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
		self::assertSame("Consejo: Acuerdos 1 of 1, Pendientes 1 of 1\n"
			. implode('', array_map(static fn (string $title): string => "$title: no Acta, Acuerdos 0 of 1, Pendientes 0 of 1\n", ['Sector', 'Programa', 'Caso', 'Calidad']))
			. "Acuerdos: 1 of 5 (20.0 %)\nPendientes: 1 of 5 (20.0 %)\n", $out);
	}

	public function testAKeyItCannotUseIsRefusedWithNothingOnStdout(): void {
		$acuerdo = self::KEY['acuerdos'][0];
		foreach ([
			'no meetings' => ['meetings' => []],
			'no title' => ['meetings' => [['slug' => 'a', ...self::KEY]]],
			'no Pendientes' => ['meetings' => [['slug' => 'a', 'title' => 'A', 'acuerdos' => self::KEY['acuerdos'], 'pendientes' => []]]],
			'an Acuerdo with no deadline' => ['meetings' => [['slug' => 'a', 'title' => 'A', 'acuerdos' => [['about' => ['x'], 'responsible' => ['y']]], 'pendientes' => self::KEY['pendientes']]]],
			'an empty responsible' => ['meetings' => [['slug' => 'a', 'title' => 'A', 'acuerdos' => [[...$acuerdo, 'responsible' => []]], 'pendientes' => self::KEY['pendientes']]]],
			'a responsible not a string' => ['meetings' => [['slug' => 'a', 'title' => 'A', 'acuerdos' => [[...$acuerdo, 'responsible' => [3]]], 'pendientes' => self::KEY['pendientes']]]],
		] as $case => $key) {
			file_put_contents("$this->dir/key.json", json_encode($key));
			[$code, $out] = $this->command(["$this->dir/key.json", "$this->dir/actas"]);
			self::assertSame([2, ''], [$code, $out], $case);
		}
		self::assertSame([2, ''], $this->command([]), 'no arguments');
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
	 * Runs compare.php on a key of $meetings, each slug's title its own, capitalized.
	 *
	 * @param array<string, array<string, mixed>> $meetings
	 * @return array{int, string}
	 */
	private function compare(array $meetings): array {
		$key = ['meetings' => array_map(static fn (string $slug, array $items): array => ['slug' => $slug, 'title' => ucfirst($slug), ...$items], array_keys($meetings), $meetings)];
		file_put_contents("$this->dir/key.json", json_encode($key));
		@mkdir("$this->dir/actas");
		return $this->command(["$this->dir/key.json", "$this->dir/actas"]);
	}

	/**
	 * compare.php's exit code and stdout with $args.
	 *
	 * @param list<string> $args
	 * @return array{int, string}
	 */
	private function command(array $args): array {
		exec(implode(' ', array_map('escapeshellarg', [PHP_BINARY, self::COMPARE, ...$args])) . ' 2>/dev/null', $lines, $code);
		return [$code, $lines === [] ? '' : implode("\n", $lines) . "\n"];
	}
}
