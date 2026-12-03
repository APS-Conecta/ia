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
 * the Acta is saved as an ODT in the Meeting's folder, as its Secretario de actas, who is told.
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

	public static function setUpBeforeClass(): void {
		// A zone whose date differs from UTC's during the run: an Acta dated in UTC fails.
		self::$zone = (int)gmdate('G') < 10 ? 'Pacific/Pago_Pago' : 'Pacific/Kiritimati';
		self::timezone(self::$zone);
		self::$admin = self::admin();
		self::$secretary = self::person();
		self::$name = 'Secretaria ' . bin2hex(random_bytes(3));
		self::occ('user:setting', self::$secretary, 'settings', 'display_name', self::$name);
		self::$establishment = 'CESFAM ' . bin2hex(random_bytes(3));
		self::occ('theming:config', 'name', self::$establishment);
		$image = imagecreatetruecolor(40, 20);
		ob_start();
		imagepng($image);
		self::$logo = (string)ob_get_clean();
		$logo = sys_get_temp_dir() . '/ia-acta-logo.png';
		file_put_contents($logo, self::$logo);
		self::occ('theming:config', 'logo', $logo);
	}

	public static function tearDownAfterClass(): void {
		self::occ('theming:config', 'name', '--reset');
		self::occ('theming:config', 'logo', '--reset');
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
		file_put_contents(self::recordings() . '/' . self::$meeting . '/0.txt', self::$transcript);
		self::occ('files:scan', '--path=/' . self::ACCOUNT . '/files');
		// The Pieces 1 and 2 are answered, and their texts can't be stored until the folders in the way go.
		self::textInTheWay(self::$meeting, 1, true);
		self::textInTheWay(self::$meeting, 2, true);
		self::putPiece(self::$secretary, self::$meeting, 1, 7_080, 7_080, $audio);
		self::putPiece(self::$secretary, self::$meeting, 2, 14_160, 7_080, $audio);
		self::untakenAnswers(2);

		self::$states['ended'] = self::endMeeting(self::$secretary, self::$meeting)['data']['meeting']['state'];
		self::textInTheWay(self::$meeting, 1, false);
		self::tick();
		self::$states['one Piece left'] = self::meeting(self::$secretary, self::$meeting)['state'];
		self::textInTheWay(self::$meeting, 2, false);
		self::$settledAt = time();
		self::tick();
		self::$states['every Piece settled'] = self::meeting(self::$secretary, self::$meeting)['state'];
		self::$states['Estado'] = (string)(self::estado(self::$admin)['waiting']['acta'] ?? '');

		[self::$ready, self::$modelTasks] = self::written(self::$meeting);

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
	public function testTheActaIsSavedInTheMeetingsFolderNamedByItsTitleAndLocalDate(): void {
		$date = self::local(self::$ready['startedAt'])->format('Y-m-d');
		self::assertSame("Acta Consejo técnico $date.odt", self::$ready['acta']['name']);
		self::assertSame('Consejo técnico', self::$ready['acta']['folder']);
		self::assertSame(self::$ready['acta']['fileId'], self::file(self::$secretary, "Consejo técnico/Acta Consejo técnico $date.odt")['fileId']);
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
		], array_slice($text, 0, 7));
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
		$told = array_values(array_filter(self::notified(self::$secretary, 'El acta está lista'), static fn (array $told): bool => $told['object_id'] === (string)self::$meeting));
		self::assertCount(1, $told);
		self::assertSame('El acta está lista: Consejo técnico', $told[0]['subject']);
		self::assertStringEndsWith('/f/' . self::$ready['acta']['fileId'], $told[0]['link']);
	}

	public function testATypedTablaIsCopiedNumberedAndTheModelWritesTheDesarrolloOfEachOfItsItems(): void {
		$tag = bin2hex(random_bytes(3));
		$tabla = ["Campaña de influenza $tag", "Lista de espera cardiovascular $tag", "Refrigerador de vacunas $tag"];
		$folder = self::folder(self::$secretary, 'Con tabla');
		$id = self::startMeeting(self::$secretary, ['title' => 'Consejo técnico', 'folder' => $folder, 'consent' => true, 'tabla' => " \n{$tabla[0]}\n\n  {$tabla[1]}\n{$tabla[2]}\n"])['data']['meeting']['id'];
		self::putPiece(self::$secretary, $id, 0, 0, 7_080, (string)file_get_contents(__DIR__ . '/fixtures/pregunta-chilena.wav'));
		self::transcribed(self::$secretary, $id, 0);
		// The Piece 0 says a whole Consejo técnico, in one chunk.
		file_put_contents(self::recordings() . "/$id/0.txt", (string)file_get_contents(__DIR__ . '/fixtures/consejo-tecnico.txt'));
		self::occ('files:scan', '--path=/' . self::ACCOUNT . '/files');
		self::endMeeting(self::$secretary, $id);
		[$ready, $asked] = self::written($id);
		self::assertSame('ready', $ready['state'], 'the Acta was not saved after ' . self::WAIT . ' s');
		self::assertCount(1, $asked, 'one chunk, one ask');

		[$lines] = self::odt(self::$secretary, 'Con tabla', $ready['acta']['name']);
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
			self::assertSame('Sin texto', $ended['acta']['folder']);
			$names[] = $ended['acta']['name'];
			$date = self::local($ended['startedAt'])->format('Y-m-d');
		}
		self::assertSame(["Acta Reunión de sector $date.odt", "Acta Reunión de sector $date (2).odt", "Acta Reunión de sector $date (3).odt"], $names);
		[$lines] = self::odt(self::$secretary, 'Sin texto', $names[0]);
		self::assertSame(self::HEADINGS, array_values(array_column(array_filter($lines, static fn (array $line): bool => $line[0]), 1)));
		// An empty optional field leaves its line out: no Lugar, no Preside, no Asistentes table, no «Se excusan».
		self::assertSame(['ACTA DE REUNIÓN — REUNIÓN DE SECTOR', 'Secretario/a de actas: ' . self::$name], [$lines[1][1], $lines[4][1]]);
		self::assertSame([], self::sectionOf($lines, 'ASISTENTES'));
		self::assertSame([], self::sectionOf($lines, 'TABLA'));
		self::assertSame([], self::sectionOf($lines, 'DESARROLLO'));
		self::assertSame(['N°', 'Acuerdo', 'Responsable', 'Plazo'], self::sectionOf($lines, 'ACUERDOS Y COMPROMISOS'));
		// A typed Tabla needs no Model: its items are the Tabla, each one heading an empty Desarrollo.
		[$lines] = self::odt(self::$secretary, 'Sin texto', $names[1]);
		self::assertSame(['1. Extensión horaria de diciembre', '2. Varios'], self::sectionOf($lines, 'TABLA'));
		self::assertSame(['1. Extensión horaria de diciembre', '', '2. Varios', ''], self::sectionOf($lines, 'DESARROLLO'));
	}

	public function testAPausedMeetingsActaKeepsItsHorarioFromStartToEndAndSaysNothingOfThePause(): void {
		$folder = self::folder(self::$secretary, 'Con pausa');
		$started = self::startMeeting(self::$secretary, ['title' => 'Reunión de sector', 'folder' => $folder, 'consent' => true])['data']['meeting'];
		foreach (['pause', 'resume', 'pause'] as $step) {
			$answer = $step === 'pause' ? self::pauseMeeting(self::$secretary, $started['id']) : self::resumeMeeting(self::$secretary, $started['id']);
			self::assertSame(200, $answer['status'], "$step: " . json_encode($answer['data']));
		}
		$ended = self::endMeeting(self::$secretary, $started['id'])['data']['meeting'];
		self::assertSame(['ready', $started['startedAt']], [$ended['state'], $ended['startedAt']]);
		$text = array_column(self::odt(self::$secretary, 'Con pausa', $ended['acta']['name'])[0], 1);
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
		self::assertSame('Con barra', $ended['acta']['folder']);
		// The longest title a Meeting takes, 200 characters, still makes a file name.
		$id = self::startMeeting(self::$secretary, ['title' => str_repeat('a', 200), 'folder' => $folder, 'consent' => true])['data']['meeting']['id'];
		$ended = self::endMeeting(self::$secretary, $id)['data']['meeting'];
		self::assertSame('Acta ' . str_repeat('a', 200) . ' ' . self::local($ended['startedAt'])->format('Y-m-d') . '.odt', $ended['acta']['name']);
	}

	public function testAFolderThatIsGoneFailsTheActaIntoEstadoAndReintentarTriesAgain(): void {
		$folder = self::folder(self::$secretary, 'Se borra');
		$id = self::startMeeting(self::$secretary, ['title' => 'Reunión de sector', 'folder' => $folder, 'consent' => true])['data']['meeting']['id'];
		self::remove(self::$secretary, 'Se borra');
		$ended = self::endMeeting(self::$secretary, $id)['data']['meeting'];
		self::assertSame(['writing', null, null], [$ended['state'], $ended['acta'], $ended['readyAt']]);
		$failed = array_values(array_filter(self::estado(self::$admin)['failed'], static fn (array $run): bool => $run['kind'] === 'acta'));
		self::assertCount(1, $failed);
		self::assertSame([null, null, 'No se pudo guardar el acta en su carpeta.'], [$failed[0]['name'], $failed[0]['date'], $failed[0]['error']]);
		self::assertSame([], array_filter(self::notified(self::$secretary, 'El acta está lista'), static fn (array $told): bool => $told['object_id'] === (string)$id), 'the Secretario was told of an Acta not saved');

		self::assertSame(200, self::ocs(self::$admin, 'POST', '/apps/ia/api/v1/admin/runs/' . $failed[0]['id'] . '/retry')['status']);
		self::assertSame(0, count(array_filter(self::estado(self::$admin)['failed'], static fn (array $run): bool => $run['kind'] === 'acta')), 'back in line');
		self::tick();
		self::assertSame([$failed[0]['id']], array_column(array_filter(self::estado(self::$admin)['failed'], static fn (array $run): bool => $run['kind'] === 'acta'), 'id'));
		self::assertSame('writing', self::meeting(self::$secretary, $id)['state']);
	}

	public function testAnActaFileThatIsGoneIsNoLongerShown(): void {
		$folder = self::folder(self::$secretary, 'Se borra el acta');
		$id = self::startMeeting(self::$secretary, ['title' => 'Reunión de sector', 'folder' => $folder, 'consent' => true])['data']['meeting']['id'];
		$ended = self::endMeeting(self::$secretary, $id)['data']['meeting'];
		self::remove(self::$secretary, 'Se borra el acta/' . $ended['acta']['name']);
		self::assertSame(['ready', null], [self::meeting(self::$secretary, $id)['state'], self::meeting(self::$secretary, $id)['acta']]);
	}

	/**
	 * Waits until the Meeting $id is no longer being written, or WAIT has passed, gathering the
	 * input of each «IA» Model task it sees meanwhile.
	 *
	 * @return array{0: array<string, mixed>, 1: array<int, string>} the Meeting, and the inputs by task id
	 */
	private static function written(int $id): array {
		$inputs = [];
		$until = time() + self::WAIT;
		$meeting = self::meeting(self::$secretary, $id);
		while ($meeting['state'] === 'writing' && time() < $until) {
			foreach (self::tasks() as $task) {
				if (!str_starts_with((string)$task['customId'], 'piece:')) {
					$inputs[$task['id']] = json_encode($task['input'], JSON_UNESCAPED_UNICODE);
				}
			}
			sleep(2);
			$meeting = self::meeting(self::$secretary, $id);
		}
		return [$meeting, $inputs];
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
		self::assertTrue($zip->open(trim(self::occ('config:system:get', 'datadirectory')) . "/$person/files/$folder/$name", ZipArchive::RDONLY), "$name is no ODT");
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
