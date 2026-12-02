<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Tests\Seam;

/**
 * Readings of the documents only an Automatic action watches (APS-Conecta/ia#42): the night's sweep
 * of the action folders lines them up, the run engine reads them in Off hours as an Editor group
 * member, and «Documentos» shows them with their Reading. A DOCX's expiry date counts when only its
 * page header says it, and its Cargos are the list's names for who its «Alcance» says it applies to
 * (APS-Conecta/ia#71).
 */
final class ReadingRunTest extends SeamTestCase {
	private const API = '/apps/ia/api/v1';
	/** Ana's Cargo first, then Cargos as the suite names them (tests/tools/ReadingQualityTest.php). */
	private const CARGOS = ['Enfermera', 'Médico', 'TENS', 'Abastecimiento y Finanzas', 'Administrativo SOME', 'Cirujano Dentista', 'Director/a de CESFAM',
		'Educador/a de Párvulos', 'Jefe/a de SOME', 'Kinesiólogo/a', 'Matrona/Matrón', 'Nutricionista', 'Podólogo/a', 'Psicólogo/a',
		'Químico Farmacéutico (Dir. Técnico Farmacia)', 'Terapeuta Ocupacional', 'Trabajador/a Social'];
	/** How long a short document's Reading may take behind the other Off-hours Runs, in seconds. */
	private const READING = 600;

	private static string $ana;
	private static string $admin;
	private static string $expires;
	private static string $headerExpires;
	private static string $sentinel;

	public static function setUpBeforeClass(): void {
		// Off hours all day: the sweep and the Readings happen now.
		self::offHoursWindow('00:00', '23:59');
		self::$ana = self::person();
		$editors = self::group(self::$ana, self::person());
		self::$admin = self::admin();
		// Ana is a nurse; the Cargo list is the Cargo groups' ids.
		$cargos = array_map(static fn (string $name): string => self::namedGroup($name), self::CARGOS);
		self::occ('group:adduser', $cargos[0], self::$ana);
		self::occ('config:app:set', 'ia', 'cargos', '--type=array', '--value=' . json_encode($cargos));
		self::editorGroups($editors);

		// The documents are in the folder before its action: no automatic Review, only the sweep reads them.
		$expires = new \DateTimeImmutable('+20 days');
		self::$expires = $expires->format('Y-m-d');
		self::$sentinel = 'centinela-' . bin2hex(random_bytes(4));
		$folder = self::folder(self::$ana, 'Normas');
		self::upload(self::$ana, 'Normas/higiene.txt', "Norma de higiene de manos\nDirigida a: Enfermera y TENS.\n"
			. 'Lavarse las manos antes y después de cada atención (' . self::$sentinel . ").\n"
			. 'Vigencia: esta norma vence el ' . self::spanishDate($expires) . ".\n");
		// The suite's protocols state their expiry date in the page header alone; their «Alcance» names
		// who they apply to in plural common nouns, not in the Cargo list's names, and their signers
		// hold Cargos of the list.
		$headerExpires = new \DateTimeImmutable('+40 days');
		self::$headerExpires = $headerExpires->format('Y-m-d');
		self::upload(self::$ana, 'Normas/curaciones.docx', self::docx(
			'Vigencia: este protocolo vence el ' . self::spanishDate($headerExpires) . '.',
			"Protocolo de curación avanzada de heridas\nElaborado por: Jefe/a de SOME\nAprobado por: Director/a de CESFAM\nAlcance\n"
				. "Se aplica a las enfermeras, los médicos de sector y los TENS del CESFAM que realizan curaciones.\n"
				. 'Lavar la herida por arrastre con suero fisiológico.',
		));
		// The Reading quality test's protocol addressed to no Cargo of the list (PRT-GEN-005).
		self::upload(self::$ana, 'Normas/aseo.txt', "Aseo terminal de salas clínicas por la empresa externa\n\nObjetivo\n"
			. "Estandarizar el aseo terminal de las salas clínicas del CESFAM, para una atención segura.\n\nAlcance\n"
			. "Dirigido a: el personal de la empresa externa de aseo contratada por el establecimiento.\n\nDesarrollo\n"
			. "1. Antes de iniciar, el funcionario responsable revisa que cuente con los insumos y el registro del turno.\n"
			. "2. Toda desviación del procedimiento se informa a la jefatura directa.\n");
		self::upload(self::$ana, 'Normas/escaneado.pdf', (string)file_get_contents(__DIR__ . '/fixtures/escaneado.pdf'));
		self::upload(self::$ana, 'Normas/fotos.png', 'not a document');
		self::shareWithGroup(self::$ana, '/Normas', $editors);
		$created = self::ocs(self::$ana, 'POST', self::API . '/actions', ['name' => 'Revisar normas', 'editorGroup' => $editors, 'folder' => (string)$folder, 'instructions' => '']);
		self::assertSame(201, $created['status'], json_encode($created['data']));
	}

	public function testNothingIsReadBeforeTheNightsSweep(): void {
		self::tick();
		self::assertSame(['aseo.txt' => 'unread', 'curaciones.docx' => 'unread', 'escaneado.pdf' => 'unread', 'higiene.txt' => 'unread'], self::statuses());
		self::assertSame(0, self::estado()['waiting']['reading']);
	}

	/** @depends testNothingIsReadBeforeTheNightsSweep */
	public function testTheNightsSweepReadsEachDocumentOnlyAnActionWatches(): void {
		self::sweep();
		self::assertSame(['aseo.txt' => 'unread', 'curaciones.docx' => 'unread', 'escaneado.pdf' => 'unread', 'higiene.txt' => 'unread'], self::statuses(), 'the sweep only lines them up');
		self::assertSame(4, self::estado()['waiting']['reading']);

		$row = self::shownAs('higiene.txt', 'read', self::READING);
		self::assertSame(self::$expires, $row['expires']);
		// A scan's Reading, without the Model. The sweep lines the two up in the folder listing's
		// order, which Nextcloud leaves to the database: the scan may wait for the other's Reading.
		self::shownAs('escaneado.pdf', 'scan', self::READING);
		$headerRow = self::shownAs('curaciones.docx', 'read', self::READING);
		$noCargoRow = self::shownAs('aseo.txt', 'read', self::READING);
		$headerCargos = $headerRow['cargos'];
		sort($headerCargos);
		self::assertSame(
			['curaciones.docx' => ['expires' => self::$headerExpires, 'cargos' => ['Enfermera', 'Médico', 'TENS']], 'aseo.txt' => ['cargos' => []]],
			['curaciones.docx' => ['expires' => $headerRow['expires'], 'cargos' => $headerCargos], 'aseo.txt' => ['cargos' => $noCargoRow['cargos']]],
			'the date its page header says, and the Cargos of the list each «Alcance» names',
		);
		self::assertSame([], array_diff($row['cargos'], self::CARGOS), 'it names only Cargos of the list');
		self::assertContains('higiene.txt', self::names('expiring'), 'it expires within 30 days');
		$forAna = array_keys(array_filter(['aseo.txt' => $noCargoRow, 'curaciones.docx' => $headerRow, 'higiene.txt' => $row], static fn (array $read): bool => in_array('Enfermera', $read['cargos'], true)));
		self::assertEqualsCanonicalizing($forAna, self::names('cargo'), "for Ana's Cargo when it names Enfermera");
		$document = self::ocs(self::$ana, 'GET', self::API . '/documents/' . $row['fileId'])['data']['document'];
		self::assertNotSame('', trim((string)$document['summary']));

		$estado = self::estado();
		self::assertSame(0, $estado['waiting']['reading']);
		self::assertSame(['reading', 'Revisar normas'], [$estado['lastDone']['kind'], $estado['lastDone']['name']]);
		self::assertSame([], self::logsHolding(self::$sentinel), 'the document text reached a log');
		self::assertSame([], self::logsHolding(mb_substr(trim((string)$document['summary']), 0, 60)), "the Model's Reading reached a log");
		self::assertSame([], self::tasks());
	}

	/** @depends testTheNightsSweepReadsEachDocumentOnlyAnActionWatches */
	public function testANewVersionWaitsForTheNextNight(): void {
		self::upload(self::$ana, 'Normas/higiene.txt', "Norma de higiene de manos, segunda versión\nDirigida a: Enfermera.\n"
			. "Lavarse las manos antes y después de cada atención, y tras retirarse los guantes.\n");
		self::sweep(false);
		self::assertSame('unread', self::statuses()['higiene.txt']);
		self::assertSame(0, self::estado()['waiting']['reading'], 'tonight was swept already');

		self::sweep();
		self::assertSame(1, self::estado()['waiting']['reading'], 'only the new version');
		$row = self::shownAs('higiene.txt', 'read', self::READING);
		self::assertNull($row['expires'], 'the new version says no date');
	}

	/** A DOCX whose page header is $header and whose body is $body's lines. */
	private static function docx(string $header, string $body): string {
		$w = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"';
		$paragraphs = static fn (string $text): string => implode('', array_map(static fn (string $line): string => '<w:p><w:r><w:t>' . htmlspecialchars($line, ENT_XML1) . '</w:t></w:r></w:p>', explode("\n", $text)));
		$path = tempnam(sys_get_temp_dir(), 'docx');
		$zip = new \ZipArchive();
		$zip->open($path, \ZipArchive::OVERWRITE);
		$zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
			. '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
			. '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
			. '<Override PartName="/word/header1.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.header+xml"/></Types>');
		$zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
			. '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>');
		$zip->addFromString('word/_rels/document.xml.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
			. '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/header" Target="header1.xml"/></Relationships>');
		$zip->addFromString('word/header1.xml', "<?xml version=\"1.0\" encoding=\"UTF-8\"?><w:hdr $w>" . $paragraphs($header) . '</w:hdr>');
		$zip->addFromString('word/document.xml', "<?xml version=\"1.0\" encoding=\"UTF-8\"?><w:document $w><w:body>" . $paragraphs($body)
			. '<w:sectPr><w:headerReference w:type="default" r:id="rId1"/></w:sectPr></w:body></w:document>');
		$zip->close();
		$content = (string)file_get_contents($path);
		unlink($path);
		return $content;
	}

	/** @return list<string> the documents Ana's «Documentos» keeps under $filter */
	private static function names(string $filter): array {
		return array_column(self::ocs(self::$ana, 'GET', self::API . "/documents?filter=$filter")['data']['documents'], 'name');
	}

	/** @return array<string, string> each document's Reading status in Ana's «Documentos», by name */
	private static function statuses(): array {
		$answer = self::ocs(self::$ana, 'GET', self::API . '/documents');
		self::assertSame(200, $answer['status'], json_encode($answer['data']));
		return array_column($answer['data']['documents'], 'status', 'name');
	}

	/**
	 * Ticks as the scheduler would until Ana's «Documentos» shows $name with the Reading status
	 * $status, or fails after $seconds.
	 *
	 * @return array<string, mixed> its row
	 */
	private static function shownAs(string $name, string $status, int $seconds): array {
		$until = time() + $seconds;
		do {
			self::tick();
			$row = array_column(self::ocs(self::$ana, 'GET', self::API . '/documents')['data']['documents'], null, 'name')[$name];
			if ($row['status'] === $status) {
				return $row;
			}
			sleep(5);
		} while (time() < $until);
		self::fail("$name was not $status after $seconds s: " . $row['status']);
	}

	/** @return array<string, mixed> «Estado», as the admin sees it */
	private static function estado(): array {
		$answer = self::ocs(self::$admin, 'GET', self::API . '/admin/estado');
		self::assertSame(200, $answer['status']);
		return $answer['data'];
	}
}
