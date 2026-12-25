<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Tests\Seam;

use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMXPath;
use ZipArchive;

/**
 * The Acta lands in the folder (APS-Conecta/ia#57): once a Meeting has ended and every Piece is
 * settled, the real Model writes its Acta from the Transcript, a pass per chunk and a merge, and
 * the Acta is saved as an ODT, as its Secretario de actas, who is told, in its Destination's
 * «Actas» folder, or in the Destination itself when it is named «Actas» (APS-Conecta/ia#59).
 * The header the Secretario typed on «Nueva acta» is copied word for word, never through the
 * Model (APS-Conecta/ia#58). Only what doesn't depend on the Model's wording is asserted: states,
 * order, headings, typed fields, files and times.
 */
final class ActaTest extends SeamTestCase {
	/** Seconds the Acta of a Transcript of two chunks may take: three asks on a CPU runner. */
	private const WAIT = 1500;
	/**
	 * The characters a chunk holds at most: the Model's context less the answer's ceiling, at 3
	 * characters per token (ModelGateway).
	 */
	private const CHUNK = (8192 - 1000) * 3;
	/** The headings of an Acta, in order, as the carry-over of an Acta anterior reads them (spec ia#53). */
	private const HEADINGS = ['ASISTENTES', 'TABLA', 'DESARROLLO', 'ACUERDOS Y COMPROMISOS', 'PENDIENTES', 'OBSERVACIONES Y ALERTAS', 'PRÓXIMA REUNIÓN'];

	private static string $secretary;
	private static string $name;
	private static string $establishment;
	private static string $logo;
	private static string $zone;
	private static string $admin;
	private static string $transcript;
	private static int $meeting;
	/** A run-unique mark in every typed field of this class's Meeting. */
	private static string $tag;
	/** @var array<string, string> the Meeting's state at each step before its Acta, by step */
	private static array $states = [];
	private static int $settledAt;
	/** @var array<int, string> the input of each «IA» Model task seen while the Acta was being written, by task id */
	private static array $modelTasks = [];
	/** @var array<string, mixed> */
	private static array $ready;
	/** @var list<array{0: bool, 1: string}> */
	private static array $lines;
	private static string $pictures;
	private static ?int $teamFolder = null;

	public static function setUpBeforeClass(): void {
		// A zone whose date differs from UTC's during the run: an Acta dated in UTC fails.
		self::$zone = (int)gmdate('G') < 10 ? 'Pacific/Pago_Pago' : 'Pacific/Kiritimati';
		self::timezone(self::$zone);
		self::$admin = self::admin();
		self::$secretary = self::person();
		self::$name = 'Secretaria ' . bin2hex(random_bytes(3));
		self::occ('user:setting', self::$secretary, 'settings', 'display_name', self::$name);
		[self::$establishment, self::$logo] = self::letterhead();
	}

	public static function tearDownAfterClass(): void {
		self::resetLetterhead();
		if (self::$teamFolder !== null) {
			self::occ('groupfolders:delete', '--force', (string)self::$teamFolder);
		}
		parent::tearDownAfterClass();
	}

	public function testTheActaIsWrittenOnceTheMeetingHasEndedAndEveryPieceIsSettled(): void {
		$folder = self::folder(self::$secretary, 'Consejo técnico');

		self::$tag = bin2hex(random_bytes(3));
		$tag = self::$tag;
		$started = self::startMeeting(self::$secretary, [
			'title' => 'Consejo técnico', 'folder' => $folder, 'consent' => true,
			'place' => " Sala de reuniones $tag ",
			'presides' => "Carolina Fuentes $tag — Directora",
			// Blank lines and the spaces around a line go; a line without « — » is all name, and a
			// plain dash is no separator.
			'attendees' => "  Ana Pérez $tag — Enfermera coordinadora\n\nLuis Soto $tag\r\nMarta Ruiz $tag — Jefa — Sector Sol\nJuan Díaz $tag - TENS  ",
			'excused' => "Pedro Soto $tag — Kinesiólogo (feriado legal)\n \nValentina Ortiz $tag",
		]);
		self::$meeting = $started['data']['meeting']['id'];
		$audio = (string)file_get_contents(__DIR__ . '/fixtures/pregunta-chilena.wav');
		self::putPiece(self::$secretary, self::$meeting, 0, 0, 7_080, $audio);
		self::transcribed(self::$secretary, self::$meeting, 0);
		// The Piece 0 says a whole Consejo técnico, longer than a chunk, so the Model takes it in parts.
		self::$transcript = str_repeat((string)file_get_contents(__DIR__ . '/fixtures/consejo-tecnico.txt'), 18);
		self::transcriptOnDisk(self::$meeting, self::$transcript);
		// The Pieces 1 and 2 are answered, and their texts can't be stored until the folders in the way go.
		self::textInTheWay(self::$meeting, 1, true);
		self::textInTheWay(self::$meeting, 2, true);
		self::putPiece(self::$secretary, self::$meeting, 1, 7_080, 7_080, $audio);
		self::putPiece(self::$secretary, self::$meeting, 2, 14_160, 7_080, $audio);
		self::untakenAnswers(2);
		self::assertSame(200, self::muteMeeting(self::$secretary, self::$meeting, 7_080)['status']);
		self::assertSame(200, self::muteMeeting(self::$secretary, self::$meeting, 67_080, true)['status']);
		self::assertSame([['offset' => 7_080, 'duration' => 60_000, 'mark' => '(silenciado 1 min)']], self::meeting(self::$secretary, self::$meeting)['muted']);

		self::$states['ended'] = self::endMeeting(self::$secretary, self::$meeting)['data']['meeting']['state'];
		self::textInTheWay(self::$meeting, 1, false);
		self::tick();
		self::$states['one Piece left'] = self::meeting(self::$secretary, self::$meeting)['state'];
		self::textInTheWay(self::$meeting, 2, false);
		self::$settledAt = time();
		self::tick();
		self::$states['every Piece settled'] = self::meeting(self::$secretary, self::$meeting)['state'];
		self::$states['Estado'] = (string)(self::estado(self::$admin)['waiting']['acta'] ?? '');

		[self::$ready, self::$modelTasks] = self::written(self::$secretary, self::$meeting, self::WAIT);

		self::assertSame(['ended' => 'transcribing', 'one Piece left' => 'transcribing', 'every Piece settled' => 'writing', 'Estado' => '1'], self::$states);
		self::assertSame('ready', self::$ready['state'], 'the Acta was not saved after ' . self::WAIT . ' s');
		self::assertGreaterThanOrEqual(self::$settledAt, self::$ready['readyAt']);
		self::assertLessThanOrEqual(time(), self::$ready['readyAt']);
		[self::$lines, self::$pictures] = self::odt(self::$secretary, self::$ready['acta']['folder'], self::$ready['acta']['name']);
	}

	/** @depends testTheActaIsWrittenOnceTheMeetingHasEndedAndEveryPieceIsSettled */
	public function testTheModelTakesTheTranscriptInChunksThenMergesThem(): void {
		self::assertGreaterThan(self::CHUNK, mb_strlen(self::$transcript), 'the Transcript fits one chunk: make it longer');
		self::assertLessThan(2 * (self::CHUNK - 2_000), mb_strlen(self::$transcript), 'the Transcript takes more than two chunks');
		self::assertCount(3, self::$modelTasks, 'a pass for each of two chunks, then one merge');
	}

	/** @depends testTheActaIsWrittenOnceTheMeetingHasEndedAndEveryPieceIsSettled */
	public function testTheActaIsSavedInItsDestinationsActasFolderNamedByItsTitleAndLocalDate(): void {
		$date = self::local(self::$ready['startedAt'])->format('Y-m-d');
		self::assertSame("Acta Consejo técnico $date.odt", self::$ready['acta']['name']);
		self::assertSame('Consejo técnico/Actas', self::$ready['acta']['folder']);
		self::assertSame(self::$ready['acta']['fileId'], self::file(self::$secretary, "Consejo técnico/Actas/Acta Consejo técnico $date.odt")['fileId']);
	}

	/** @depends testTheActaIsWrittenOnceTheMeetingHasEndedAndEveryPieceIsSettled */
	public function testTheActaHasTheClassicLayout(): void {
		$text = array_column(self::$lines, 1);
		$start = self::local(self::$ready['startedAt']);
		$end = self::local(self::$ready['endedAt']);
		self::assertSame([
			self::$establishment,
			'ACTA DE REUNIÓN — CONSEJO TÉCNICO',
			'Fecha: ' . self::spanishDate($start),
			'Horario: ' . $start->format('H:i') . ' a ' . $end->format('H:i') . ' h.',
			'Lugar: Sala de reuniones ' . self::$tag,
			'Preside: Carolina Fuentes ' . self::$tag . ' — Directora',
			'Secretario/a de actas: ' . self::$name,
			'Instancia: Consejo técnico',
		], array_slice($text, 0, 8));
		self::assertSame(self::HEADINGS, array_values(array_column(array_filter(self::$lines, static fn (array $line): bool => $line[0]), 1)));
		self::assertSame([
			'Se levanta la sesión a las ' . $end->format('H:i') . ' h.',
			'Borrador redactado con IA a partir de la grabación; revisado por ' . self::$name . '.',
		], array_slice($text, -2));
		foreach ($text as $line) {
			self::assertDoesNotMatchRegularExpression('/firma|N° de acta|Acta N°/iu', $line, 'an Acta has no signature lines and no number');
		}
	}

	/** @depends testTheActaIsWrittenOnceTheMeetingHasEndedAndEveryPieceIsSettled */
	public function testTheAsistentesAreANombreCargoTableSplitOnTheDashFollowedBySeExcusan(): void {
		$tag = self::$tag;
		self::assertSame([
			'Nombre', 'Cargo',
			"Ana Pérez $tag", 'Enfermera coordinadora',
			"Luis Soto $tag", '',
			"Marta Ruiz $tag", 'Jefa — Sector Sol',
			"Juan Díaz $tag - TENS", '',
			"Se excusan: Pedro Soto $tag — Kinesiólogo (feriado legal); Valentina Ortiz $tag",
		], self::section('ASISTENTES'));
	}

	/** @depends testTheActaIsWrittenOnceTheMeetingHasEndedAndEveryPieceIsSettled */
	public function testAMutedStretchNeverReachesTheModelOrTheActa(): void {
		self::assertNotSame([], self::$modelTasks);
		foreach (self::$modelTasks as $id => $input) {
			self::assertStringNotContainsString('silenciado', $input, "the Model task $id was sent the mark of a muted stretch");
		}
		foreach (self::$lines as [, $text]) {
			self::assertStringNotContainsString('silenciado', $text, 'the Acta says something of a muted stretch');
		}
	}

	/** @depends testTheActaIsWrittenOnceTheMeetingHasEndedAndEveryPieceIsSettled */
	public function testTheTypedHeaderNeverReachesTheModel(): void {
		self::assertNotSame([], self::$modelTasks);
		foreach (self::$modelTasks as $id => $input) {
			self::assertStringNotContainsString(self::$tag, $input, "the Model task $id was sent a typed field");
		}
	}

	/** @depends testTheActaIsWrittenOnceTheMeetingHasEndedAndEveryPieceIsSettled */
	public function testTheTablaNumbersTheTopicsTheDesarrolloFollows(): void {
		$tabla = self::section('TABLA');
		self::assertNotSame([], $tabla, 'the Model wrote no Tabla');
		self::assertSame(range(1, count($tabla)), array_map(static fn (string $line): int => (int)$line, $tabla));
		foreach ($tabla as $topic) {
			self::assertMatchesRegularExpression('/^\d+\. \S/u', $topic);
		}
		// Each topic heads its Desarrollo, in the Tabla's order.
		self::assertSame($tabla, array_values(array_filter(self::section('DESARROLLO'), static fn (string $line): bool => in_array($line, $tabla, true))));
	}

	/** @depends testTheActaIsWrittenOnceTheMeetingHasEndedAndEveryPieceIsSettled */
	public function testTheAcuerdosAreATableOfNumberAcuerdoResponsableAndPlazo(): void {
		$cells = self::section('ACUERDOS Y COMPROMISOS');
		self::assertSame(['N°', 'Acuerdo', 'Responsable', 'Plazo'], array_slice($cells, 0, 4));
		self::assertSame(0, count($cells) % 4, 'a row has four cells');
		$numbers = array_column(array_chunk(array_slice($cells, 4), 4), 0);
		self::assertSame(array_map(static fn (int $i): string => (string)($i + 1), array_keys($numbers)), $numbers);
	}

	/** @depends testTheActaIsWrittenOnceTheMeetingHasEndedAndEveryPieceIsSettled */
	public function testTheLetterheadCarriesTheThemingLogo(): void {
		self::assertSame(self::$logo, self::$pictures);
	}

	/** @depends testTheActaIsWrittenOnceTheMeetingHasEndedAndEveryPieceIsSettled */
	public function testTheSecretarioIsToldWithALinkToTheFile(): void {
		$told = self::notifiedOf(self::$secretary, 'El acta está lista', self::$meeting);
		self::assertCount(1, $told);
		self::assertSame('El acta está lista: Consejo técnico', $told[0]['subject']);
		self::assertStringEndsWith('/f/' . self::$ready['acta']['fileId'], $told[0]['link']);
	}

	public function testATypedTablaIsCopiedNumberedAndTheModelWritesTheDesarrolloOfEachOfItsItems(): void {
		$tag = bin2hex(random_bytes(3));
		$tabla = ["Campaña de influenza $tag", "Lista de espera cardiovascular $tag", "Refrigerador >>> de vacunas $tag"];
		$folder = self::folder(self::$secretary, 'Con tabla');
		$id = self::startMeeting(self::$secretary, ['title' => 'Consejo técnico', 'folder' => $folder, 'consent' => true, 'tabla' => " \n{$tabla[0]}\n\n  {$tabla[1]}\n{$tabla[2]}\n"])['data']['meeting']['id'];
		self::putPiece(self::$secretary, $id, 0, 0, 7_080, (string)file_get_contents(__DIR__ . '/fixtures/pregunta-chilena.wav'));
		self::transcribed(self::$secretary, $id, 0);
		// The Piece 0 says a whole Consejo técnico, in one chunk.
		self::transcriptOnDisk($id, (string)file_get_contents(__DIR__ . '/fixtures/consejo-tecnico.txt'));
		self::endMeeting(self::$secretary, $id);
		[$ready, $asked] = self::written(self::$secretary, $id, self::WAIT);
		self::assertSame('ready', $ready['state'], 'the Acta was not saved after ' . self::WAIT . ' s');
		self::assertCount(1, $asked, 'one chunk, one ask');
		self::assertStringContainsString("3. Refrigerador de vacunas $tag", (string)reset($asked), 'an item names its topic without the marks around the Transcript');

		[$lines] = self::odt(self::$secretary, 'Con tabla/Actas', $ready['acta']['name']);
		$numbered = ["1. {$tabla[0]}", "2. {$tabla[1]}", "3. {$tabla[2]}"];
		self::assertSame($numbered, self::sectionOf($lines, 'TABLA'));
		// Each item heads its Desarrollo, in the Tabla's order, its Desarrollo the line after it.
		$desarrollo = self::sectionOf($lines, 'DESARROLLO');
		$shape = json_encode(array_map('mb_strlen', $desarrollo));
		self::assertCount(6, $desarrollo, "the Desarrollo's lines, by length: $shape");
		self::assertSame($numbered, [$desarrollo[0], $desarrollo[2], $desarrollo[4]], "the Desarrollo's lines, by length: $shape");
		self::assertNotContains('', [$desarrollo[1], $desarrollo[3], $desarrollo[5]], "the Desarrollo's lines, by length: $shape");
	}

	/** @depends testTheActaIsWrittenOnceTheMeetingHasEndedAndEveryPieceIsSettled */
	public function testTheModelsTasksAreGoneAndNeitherALogNorATableHoldsTheActa(): void {
		self::assertSame([], self::tasks());
		$tabla = self::section('TABLA');
		$desarrollo = array_reduce(self::section('DESARROLLO'), static fn (string $longest, string $line): string => !in_array($line, $tabla, true) && mb_strlen($line) > mb_strlen($longest) ? $line : $longest, '');
		// The section's shape, never its words, says what the Model gave when it gave no Desarrollo.
		self::assertNotSame('', $desarrollo, 'the Model wrote no Desarrollo: ' . json_encode(['topics' => count($tabla), 'lines' => array_map('mb_strlen', self::section('DESARROLLO'))]));
		self::assertSame([], self::logsHolding($desarrollo), 'the Acta reached a log');
		self::assertSame([], self::tablesHolding($desarrollo), 'the Acta reached the database');
		$said = strtok(self::$transcript, "\n");
		self::assertSame([], self::logsHolding($said), 'the Transcript reached a log');
		self::assertSame([], self::tablesHolding($said), 'the Transcript reached the database');
	}

	public function testAMeetingWithNoTextHasItsActaAtOnceWithoutTheModelAndAClashGetsANumber(): void {
		$folder = self::folder(self::$secretary, 'Sin texto');
		$fields = ['title' => 'Reunión de sector', 'folder' => $folder, 'consent' => true];
		// The first Meeting's optional fields are blank, the second's Tabla is typed, the third sends none.
		$headers = [
			['place' => '  ', 'presides' => '', 'attendees' => " \n\n", 'excused' => "\n", 'tabla' => ' '],
			['tabla' => "Extensión horaria de diciembre\nVarios"],
			[],
		];
		$names = [];
		foreach ($headers as $header) {
			$id = self::startMeeting(self::$secretary, $fields + $header)['data']['meeting']['id'];
			$ended = self::endMeeting(self::$secretary, $id)['data']['meeting'];
			self::assertSame('ready', $ended['state']);
			self::assertSame('Sin texto/Actas', $ended['acta']['folder']);
			$names[] = $ended['acta']['name'];
			$date = self::local($ended['startedAt'])->format('Y-m-d');
		}
		self::assertSame(["Acta Reunión de sector $date.odt", "Acta Reunión de sector $date (2).odt", "Acta Reunión de sector $date (3).odt"], $names);
		[$lines] = self::odt(self::$secretary, 'Sin texto/Actas', $names[0]);
		self::assertSame(self::HEADINGS, array_values(array_column(array_filter($lines, static fn (array $line): bool => $line[0]), 1)));
		// An empty optional field leaves its line out: no Lugar, no Preside, no Asistentes table, no «Se excusan».
		self::assertSame(['ACTA DE REUNIÓN — REUNIÓN DE SECTOR', 'Secretario/a de actas: ' . self::$name], [$lines[1][1], $lines[4][1]]);
		self::assertSame([], self::sectionOf($lines, 'ASISTENTES'));
		self::assertSame([], self::sectionOf($lines, 'TABLA'));
		self::assertSame([], self::sectionOf($lines, 'DESARROLLO'));
		self::assertSame(['N°', 'Acuerdo', 'Responsable', 'Plazo'], self::sectionOf($lines, 'ACUERDOS Y COMPROMISOS'));
		// A typed Tabla needs no Model: its items are the Tabla, each one heading an empty Desarrollo.
		[$lines] = self::odt(self::$secretary, 'Sin texto/Actas', $names[1]);
		self::assertSame(['1. Extensión horaria de diciembre', '2. Varios'], self::sectionOf($lines, 'TABLA'));
		self::assertSame(['1. Extensión horaria de diciembre', '', '2. Varios', ''], self::sectionOf($lines, 'DESARROLLO'));
	}

	public function testAPausedMeetingsActaKeepsItsHorarioFromStartToEndAndSaysNothingOfThePause(): void {
		$folder = self::folder(self::$secretary, 'Con descanso');
		$started = self::startMeeting(self::$secretary, ['title' => 'Reunión de sector', 'folder' => $folder, 'consent' => true])['data']['meeting'];
		foreach (['pause', 'resume', 'pause'] as $step) {
			$answer = $step === 'pause' ? self::pauseMeeting(self::$secretary, $started['id']) : self::resumeMeeting(self::$secretary, $started['id']);
			self::assertSame(200, $answer['status'], "$step: " . json_encode($answer['data']));
		}
		$ended = self::endMeeting(self::$secretary, $started['id'])['data']['meeting'];
		self::assertSame(['ready', $started['startedAt']], [$ended['state'], $ended['startedAt']]);
		$text = array_column(self::odt(self::$secretary, 'Con descanso/Actas', $ended['acta']['name'])[0], 1);
		self::assertContains('Horario: ' . self::local($ended['startedAt'])->format('H:i') . ' a ' . self::local($ended['endedAt'])->format('H:i') . ' h.', $text);
		foreach ($text as $line) {
			self::assertDoesNotMatchRegularExpression('/paus|reanud/iu', $line, 'the Acta mentions the pause');
		}
	}

	public function testAPieceThatFailedLeavesNoTextAndTheActaIsWrittenWithoutIt(): void {
		$folder = self::folder(self::$secretary, 'Pieza fallida');
		$id = self::startMeeting(self::$secretary, ['title' => 'Reunión de sector', 'folder' => $folder, 'consent' => true])['data']['meeting']['id'];
		self::putPiece(self::$secretary, $id, 0, 0, 1_000, self::noAudio());
		self::assertSame('failed', self::transcribed(self::$secretary, $id, 0)['state']);
		self::assertSame('recording', self::meeting(self::$secretary, $id)['state'], 'a Piece settled while recording wrote the Acta');
		self::assertSame('ready', self::endMeeting(self::$secretary, $id)['data']['meeting']['state']);
	}

	public function testATitleWithASlashGetsAFileNameWithADashAndTheLongestTitleOneToo(): void {
		$folder = self::folder(self::$secretary, 'Con barra');
		$id = self::startMeeting(self::$secretary, ['title' => 'Consejo 1/2', 'folder' => $folder, 'consent' => true])['data']['meeting']['id'];
		$ended = self::endMeeting(self::$secretary, $id)['data']['meeting'];
		self::assertSame('Acta Consejo 1-2 ' . self::local($ended['startedAt'])->format('Y-m-d') . '.odt', $ended['acta']['name']);
		self::assertSame('Con barra/Actas', $ended['acta']['folder']);
		// The longest title a Meeting takes, 200 characters, still makes a file name.
		$id = self::startMeeting(self::$secretary, ['title' => str_repeat('a', 200), 'folder' => $folder, 'consent' => true])['data']['meeting']['id'];
		$ended = self::endMeeting(self::$secretary, $id)['data']['meeting'];
		self::assertSame('Acta ' . str_repeat('a', 200) . ' ' . self::local($ended['startedAt'])->format('Y-m-d') . '.odt', $ended['acta']['name']);
	}

	public function testTheHeaderNamesTheKindAndNameOfTheDestinationOfTheMeetingsFolder(): void {
		$tag = bin2hex(random_bytes(3));
		$teams = [];
		foreach ([['programa', 'Cardiovascular'], ['sector', 'Norte'], ['unidad', 'Urgencias'], ['equipo', 'Dirección']] as [$kind, $name]) {
			self::folder(self::$secretary, "$name $tag");
			$teams[] = ['id' => "$kind-$tag", 'kind' => $kind, 'name' => $name, 'folder' => "$name $tag", 'jefatura' => self::$secretary];
		}
		self::contract($teams);
		$destinations = array_column(self::ocs(self::$secretary, 'GET', '/apps/ia/api/v1/destinations')['data']['destinations'], 'folder', 'name');
		$comite = self::folder(self::$secretary, 'Comité de calidad');

		self::assertSame(
			['Programa: Cardiovascular', 'Sector: Norte', 'Unidad: Urgencias', 'Equipo: Dirección'],
			array_map(static fn (string $name): ?string => self::bareActa($destinations[$name])['row'], ['Cardiovascular', 'Norte', 'Urgencias', 'Dirección']),
		);
		self::assertSame('Instancia: Comité de calidad', self::bareActa($comite)['row']);
	}

	public function testADestinationRemovedBeforeTheActaIsWrittenLeavesTheRowOutAndARenamedOneIsNamedAsItIsThen(): void {
		$tag = bin2hex(random_bytes(3));
		self::folder(self::$secretary, "Respiratorio $tag");
		self::contract([['id' => "prog-$tag", 'kind' => 'programa', 'name' => 'Respiratorio', 'folder' => "Respiratorio $tag", 'jefatura' => self::$secretary]]);
		$destination = array_column(self::ocs(self::$secretary, 'GET', '/apps/ia/api/v1/destinations')['data']['destinations'], null, 'name')['Respiratorio'];
		self::assertSame(200, self::ocs(self::$secretary, 'PUT', '/apps/ia/api/v1/destinations/' . $destination['id'], ['name' => 'Respiratorio adulto'])['status']);

		$first = self::bareActa($destination['folder']);
		self::assertSame('Programa: Respiratorio adulto', $first['row']);
		self::assertSame(200, self::ocs(self::$secretary, 'PUT', '/apps/ia/api/v1/destinations/' . $destination['id'], ['name' => 'Respiratorio infantil'])['status']);
		self::assertSame('Programa: Respiratorio infantil', self::redoneRow($first['meeting']));

		self::assertSame(200, self::ocs(self::$secretary, 'DELETE', '/apps/ia/api/v1/destinations/' . $destination['id'])['status']);
		self::assertNull(self::redoneRow($first['meeting']));
	}

	/** @return ?string the row of the Acta «Rehacer acta» writes again for the Meeting $meeting */
	private static function redoneRow(int $meeting): ?string {
		self::assertSame(200, self::redo(self::$secretary, $meeting)['status']);
		[$redone] = self::written(self::$secretary, $meeting, self::WAIT);
		return self::rowOf(self::odt(self::$secretary, $redone['acta']['folder'], $redone['acta']['name'])[0]);
	}

	/**
	 * Starts a Meeting with no text in the Destination $folder and ends it: its Acta needs no Model.
	 *
	 * @return array{meeting: int, row: ?string} the Meeting and the row its Acta's header holds after the Secretario's line
	 */
	private static function bareActa(int $folder): array {
		$id = self::startMeeting(self::$secretary, ['title' => 'Reunión de equipo', 'folder' => $folder, 'consent' => true])['data']['meeting']['id'];
		$ended = self::endMeeting(self::$secretary, $id)['data']['meeting'];
		self::assertSame('ready', $ended['state']);
		return ['meeting' => $id, 'row' => self::rowOf(self::odt(self::$secretary, $ended['acta']['folder'], $ended['acta']['name'])[0])];
	}

	/**
	 * @param list<array{0: bool, 1: string}> $lines
	 * @return ?string the paragraph that follows the Secretario's line, null when a heading does
	 */
	private static function rowOf(array $lines): ?string {
		foreach ($lines as $i => [, $text]) {
			if (str_starts_with($text, 'Secretario/a de actas:')) {
				return $lines[$i + 1][0] ? null : $lines[$i + 1][1];
			}
		}
		self::fail('the Acta has no Secretario line');
	}

	public function testADestinationThatIsGoneFailsTheActaIntoEstadoTellsTheSecretarioAndReintentarTriesAgain(): void {
		$folder = self::folder(self::$secretary, 'Se borra');
		$id = self::startMeeting(self::$secretary, ['title' => 'Reunión de sector', 'folder' => $folder, 'consent' => true])['data']['meeting']['id'];
		self::remove(self::$secretary, 'Se borra');
		$before = self::failedActas(self::$admin);
		$ended = self::endMeeting(self::$secretary, $id)['data']['meeting'];
		self::assertSame(['writing', null, null], [$ended['state'], $ended['acta'], $ended['readyAt']]);
		$failed = array_values(array_diff_key(self::failedActas(self::$admin), $before));
		self::assertCount(1, $failed);
		self::assertSame([null, null, 'No se pudo guardar el acta en su carpeta.'], [$failed[0]['name'], $failed[0]['date'], $failed[0]['error']]);
		self::assertSame([], self::notifiedOf(self::$secretary, 'El acta está lista', $id), 'the Secretario was told of an Acta not saved');
		self::assertToldItFailed($id, 'Reunión de sector');

		self::assertSame(200, self::ocs(self::$admin, 'POST', '/apps/ia/api/v1/admin/runs/' . $failed[0]['id'] . '/retry')['status']);
		self::assertArrayNotHasKey($failed[0]['id'], self::failedActas(self::$admin), 'back in line');
		self::tick();
		self::assertArrayHasKey($failed[0]['id'], self::failedActas(self::$admin));
		self::assertSame('writing', self::meeting(self::$secretary, $id)['state']);
	}

	public function testWriteAccessLostBeforeWritingFailsTheActaIntoEstadoAndTellsTheSecretario(): void {
		// A team folder the Secretario can create files in when the Meeting starts, and only read when its Acta is saved.
		$team = self::group(self::$secretary);
		$name = 'Sector ' . bin2hex(random_bytes(3));
		self::$teamFolder = (int)self::occ('groupfolders:create', $name);
		self::occ('groupfolders:group', (string)self::$teamFolder, $team, 'read', 'write', 'delete');
		$id = self::startMeeting(self::$secretary, ['title' => 'Reunión de sector', 'folder' => self::file(self::$secretary, $name)['fileId'], 'consent' => true])['data']['meeting']['id'];
		self::occ('groupfolders:group', (string)self::$teamFolder, $team, 'read');
		$before = self::failedActas(self::$admin);

		$ended = self::endMeeting(self::$secretary, $id)['data']['meeting'];

		self::assertSame(['writing', null, null], [$ended['state'], $ended['acta'], $ended['readyAt']]);
		$failed = array_values(array_diff_key(self::failedActas(self::$admin), $before));
		self::assertSame(['Ya no puedes crear archivos en la carpeta del acta.'], array_column($failed, 'error'));
		self::assertSame([], self::notifiedOf(self::$secretary, 'El acta está lista', $id), 'the Secretario was told of an Acta not saved');
		self::assertToldItFailed($id, 'Reunión de sector');
		self::assertSame(404, self::dav(self::$secretary, 'PROPFIND', '/remote.php/dav/files/' . self::$secretary . '/' . rawurlencode($name) . '/Actas', ''), 'no «Actas» folder was made');
	}

	public function testADestinationNamedActasTakesTheActaItselfAndAnActasFolderAlreadyThereIsUsed(): void {
		self::folder(self::$secretary, 'Programa');
		$actas = self::folder(self::$secretary, 'Programa/Actas');
		$named = self::startMeeting(self::$secretary, ['title' => 'Comité', 'folder' => $actas, 'consent' => true])['data']['meeting']['id'];
		$first = self::endMeeting(self::$secretary, $named)['data']['meeting']['acta'];
		self::assertSame('Programa/Actas', $first['folder']);
		self::assertSame(404, self::dav(self::$secretary, 'PROPFIND', '/remote.php/dav/files/' . self::$secretary . '/Programa/Actas/Actas', ''), 'no «Actas» folder inside «Actas»');

		$above = self::startMeeting(self::$secretary, ['title' => 'Comité', 'folder' => self::file(self::$secretary, 'Programa')['fileId'], 'consent' => true])['data']['meeting']['id'];
		$second = self::endMeeting(self::$secretary, $above)['data']['meeting']['acta'];

		self::assertSame('Programa/Actas', $second['folder']);
		self::assertSame(preg_replace('/\.odt$/', ' (2).odt', $first['name']), $second['name'], 'both Actas are in the one «Actas» folder');
		self::assertSame($second['fileId'], self::file(self::$secretary, 'Programa/Actas/' . $second['name'])['fileId']);
	}

	public function testAnActasThatIsAFileFailsTheActaIntoEstado(): void {
		$folder = self::folder(self::$secretary, 'Con archivo');
		self::upload(self::$secretary, 'Con archivo/Actas', "No es una carpeta\n");
		$id = self::startMeeting(self::$secretary, ['title' => 'Reunión de sector', 'folder' => $folder, 'consent' => true])['data']['meeting']['id'];
		$before = self::failedActas(self::$admin);

		self::assertSame('writing', self::endMeeting(self::$secretary, $id)['data']['meeting']['state']);

		self::assertSame(['No se pudo guardar el acta en su carpeta.'], array_column(array_values(array_diff_key(self::failedActas(self::$admin), $before)), 'error'));
		self::assertToldItFailed($id, 'Reunión de sector');
	}

	public function testAnActaFileThatIsGoneIsNoLongerShown(): void {
		$folder = self::folder(self::$secretary, 'Se borra el acta');
		$id = self::startMeeting(self::$secretary, ['title' => 'Reunión de sector', 'folder' => $folder, 'consent' => true])['data']['meeting']['id'];
		$ended = self::endMeeting(self::$secretary, $id)['data']['meeting'];
		self::remove(self::$secretary, $ended['acta']['folder'] . '/' . $ended['acta']['name']);
		self::assertSame(['ready', null], [self::meeting(self::$secretary, $id)['state'], self::meeting(self::$secretary, $id)['acta']]);
	}

	/** The Secretario was told once that the Acta of the Meeting $id, titled $title, could not be saved, with a link to the Meeting. */
	private static function assertToldItFailed(int $id, string $title): void {
		$told = self::notifiedOf(self::$secretary, 'No se pudo guardar el acta', $id);
		self::assertCount(1, $told);
		self::assertSame("No se pudo guardar el acta: $title", $told[0]['subject']);
		self::assertStringEndsWith("#escriba/$id", $told[0]['link']);
	}

	/** $time in the zone this class set for the server. */
	private static function local(int $time): DateTimeImmutable {
		return (new DateTimeImmutable("@$time"))->setTimezone(new DateTimeZone(self::$zone));
	}

	/**
	 * The person's ODT $folder/$name, from their Files on disk: its headings and paragraphs in order,
	 * each flagged when it is a heading, and its logo's bytes.
	 *
	 * @return array{0: list<array{0: bool, 1: string}>, 1: string}
	 */
	private static function odt(string $person, string $folder, string $name): array {
		$zip = new ZipArchive();
		self::assertTrue($zip->open(self::home($person) . "/$folder/$name", ZipArchive::RDONLY), "$name is no ODT");
		self::assertSame('application/vnd.oasis.opendocument.text', $zip->getFromIndex(0), 'an ODT starts with its mimetype');
		$content = new DOMDocument();
		$content->loadXML((string)$zip->getFromName('content.xml'));
		$pictures = (string)$zip->getFromName('Pictures/logo');
		$zip->close();
		$xpath = new DOMXPath($content);
		$xpath->registerNamespace('text', 'urn:oasis:names:tc:opendocument:xmlns:text:1.0');
		$lines = [];
		foreach ($xpath->query('//text:h | //text:p') ?: [] as $node) {
			$lines[] = [$node->localName === 'h', trim($node->textContent)];
		}
		return [$lines, $pictures];
	}

	/** @return list<string> the lines of this class's Acta under $heading, up to the next heading */
	private static function section(string $heading): array {
		return self::sectionOf(self::$lines, $heading);
	}

	/**
	 * @param list<array{0: bool, 1: string}> $lines
	 * @return list<string> the lines under $heading, up to the next heading or the closing line
	 */
	private static function sectionOf(array $lines, string $heading): array {
		$found = [];
		$in = false;
		foreach ($lines as [$isHeading, $text]) {
			if ($isHeading || str_starts_with($text, 'Se levanta la sesión')) {
				$in = $isHeading && $text === $heading;
				continue;
			}
			if ($in) {
				$found[] = $text;
			}
		}
		return $found;
	}
}
