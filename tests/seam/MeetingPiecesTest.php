<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Tests\Seam;

use PDO;

/**
 * «Escriba Virtual»'s tracer (APS-Conecta/ia#55): a Secretario de actas starts a Meeting, uploads a
 * Piece as the browser would, and reads its text back, written by the real Speech model through
 * TaskProcessing. The Piece's task carries the Recordings account, whose home holds the audio and
 * the text (ADR 0005). Only what doesn't depend on the Speech model's wording is asserted.
 */
final class MeetingPiecesTest extends SeamTestCase {
	private const API = '/apps/ia/api/v1';
	/** The Recordings account, as ADR 0005 names it. */
	private const ACCOUNT = 'ia-grabaciones';
	/** Seconds a Piece may take to come back on a CPU runner. */
	private const WAIT = 300;
	/** The longest Piece, in milliseconds, and the largest body, in bytes, an upload takes. */
	private const MAX_DURATION = 30_000;
	private const MAX_BYTES = 2 * 1024 * 1024;

	private static string $secretary;
	private static int $folder;
	private static string $audio;
	private static string $sentinel;
	/** @var array{status: int, data: mixed} */
	private static array $started;
	private static int $meeting;
	/** @var array{status: int, data: mixed} */
	private static array $uploaded;
	/** @var array<string, mixed> */
	private static array $piece;

	public static function setUpBeforeClass(): void {
		self::$secretary = self::person();
		self::$folder = self::folder(self::$secretary, 'Actas del equipo');
		self::$sentinel = 'IA-SENTINEL-' . bin2hex(random_bytes(6));
		self::$audio = self::withChunk((string)file_get_contents(__DIR__ . '/fixtures/pregunta-chilena.wav'), self::$sentinel);
		self::$started = self::start(self::$secretary, ['title' => 'Consejo técnico', 'folder' => self::$folder, 'consent' => true]);
		self::$meeting = self::$started['data']['meeting']['id'] ?? 0;
		self::$uploaded = self::put(self::$secretary, self::$meeting, 0, 0, 7_080, self::$audio);
		self::$piece = self::transcribed(self::$meeting, 0);
	}

	public function testAMeetingStartsRecording(): void {
		self::assertSame(201, self::$started['status'], json_encode(self::$started['data']));
		$meeting = self::$started['data']['meeting'];
		self::assertSame('Consejo técnico', $meeting['title']);
		self::assertSame(self::$folder, $meeting['folder']);
		self::assertSame('recording', $meeting['state']);
		self::assertNull($meeting['endedAt']);
		self::assertSame([], $meeting['pieces']);
	}

	public function testAPieceComesBackAsText(): void {
		self::assertSame(201, self::$uploaded['status'], json_encode(self::$uploaded['data']));
		self::assertSame(['sequence' => 0, 'offset' => 0, 'duration' => 7_080, 'state' => 'transcribing', 'text' => null], self::$uploaded['data']['piece']);
		self::assertSame('done', self::$piece['state']);
		self::assertNotSame('', trim((string)self::$piece['text']), 'spoken Spanish came back without text');
	}

	public function testTheRecordingsAccountIsDisabledForLoginAndHoldsTheAudioAndTheText(): void {
		$account = json_decode(self::occ('user:info', self::ACCOUNT, '--output=json'), true);
		self::assertFalse($account['enabled']);
		self::assertSame('none', $account['quota']);
		$folder = self::recordings() . '/' . self::$meeting;
		self::assertSame(self::$audio, file_get_contents("$folder/0.wav"));
		self::assertSame(self::$piece['text'], file_get_contents("$folder/0.txt"));
	}

	public function testThePieceTaskIsNeitherTheSecretariosNorKeptOnceTheTextIsStored(): void {
		$mine = self::ocs(self::$secretary, 'GET', '/taskprocessing/tasks');
		self::assertSame(200, $mine['status']);
		self::assertSame([], $mine['data']['tasks']);
		self::assertSame([], self::tasks());
	}

	public function testTheDatabaseHoldsNeitherTheAudioNorTheText(): void {
		self::assertSame([], self::tablesHolding(self::$sentinel), 'the audio reached the database');
		self::assertSame([], self::tablesHolding(self::$piece['text']), 'the text reached the database');
	}

	public function testNoLogHoldsTheAudioOrTheText(): void {
		self::assertSame([], self::logsHolding(self::$sentinel), 'the audio reached a log');
		self::assertSame([], self::logsHolding(self::$piece['text']), 'the text reached a log');
	}

	public function testTheSameSequenceUploadedAgainIsThePieceAlreadyThere(): void {
		$again = self::put(self::$secretary, self::$meeting, 0, 0, 7_080, self::withChunk(self::$audio, 'otra'));
		self::assertSame(200, $again['status'], json_encode($again['data']));
		self::assertSame(self::$piece, $again['data']['piece']);
		self::assertSame([self::$piece], self::meeting(self::$secretary, self::$meeting)['pieces']);
		self::assertSame(self::$audio, file_get_contents(self::recordings() . '/' . self::$meeting . '/0.wav'));
	}

	public function testSinceListsOnlyThePiecesAfterIt(): void {
		$meeting = self::startMeeting();
		self::assertSame(201, self::put(self::$secretary, $meeting, 0, 0, 7_080, self::$audio)['status']);
		self::assertSame(201, self::put(self::$secretary, $meeting, 1, 7_080, 7_080, self::$audio)['status']);
		self::transcribed($meeting, 1);
		self::assertSame([0, 1], array_column(self::meeting(self::$secretary, $meeting)['pieces'], 'sequence'));
		self::assertSame([1], array_column(self::meeting(self::$secretary, $meeting, 0)['pieces'], 'sequence'));
		self::assertSame([], self::meeting(self::$secretary, $meeting, 1)['pieces']);
	}

	public function testAPieceTheSpeechModelCannotReadFails(): void {
		$meeting = self::startMeeting();
		$noAudio = 'RIFF' . pack('V', 4 + 110) . 'WAVE' . str_repeat('no es audio', 10);
		self::assertSame(201, self::put(self::$secretary, $meeting, 0, 0, 1_000, $noAudio)['status']);
		$piece = self::transcribed($meeting, 0);
		self::assertSame('failed', $piece['state']);
		self::assertNull($piece['text']);
		self::assertSame([], self::tasks());
	}

	public function testAnUploadWhoseAudioCannotBeStoredOrTaskScheduledLeavesNoPieceAndTheSameSequenceIsTakenAgain(): void {
		$meeting = self::startMeeting();
		self::occ('user:setting', self::ACCOUNT, 'files', 'quota', '1 B');
		try {
			self::assertSame(500, self::put(self::$secretary, $meeting, 0, 0, 7_080, self::$audio)['status']);
		} finally {
			self::occ('user:setting', self::ACCOUNT, 'files', 'quota', 'none');
		}
		self::assertSame([], self::meeting(self::$secretary, $meeting)['pieces']);
		self::speechTasks(false);
		try {
			self::assertSame(500, self::put(self::$secretary, $meeting, 0, 0, 7_080, self::$audio)['status']);
		} finally {
			self::speechTasks(true);
		}
		self::assertSame([], self::meeting(self::$secretary, $meeting)['pieces']);
		self::assertFileDoesNotExist(self::recordings() . "/$meeting/0.wav");
		self::assertSame(201, self::put(self::$secretary, $meeting, 0, 0, 7_080, self::$audio)['status']);
		$piece = self::transcribed($meeting, 0);
		self::assertSame('done', $piece['state']);
		self::assertNotSame('', trim((string)$piece['text']), 'spoken Spanish came back without text');
	}

	public function testAnAnswerThePieceCouldNotTakeOutlivesRetentionAndIsTakenAtTheNextTick(): void {
		$meeting = self::startMeeting();
		// A folder where the Piece's text goes, made on disk as an operator could: storing the text fails.
		$inTheWay = self::recordings() . "/$meeting/0.txt";
		mkdir($inTheWay, 0770, true);
		self::occ('files:scan', '--path=/' . self::ACCOUNT . '/files');
		self::assertSame(201, self::put(self::$secretary, $meeting, 0, 0, 7_080, self::$audio)['status']);
		$pieceTasks = static fn (): array => array_column(array_filter(self::tasks(), static fn (array $task): bool => str_starts_with((string)$task['customId'], 'piece:')), 'status');
		$until = time() + self::WAIT;
		while ($pieceTasks() !== ['STATUS_SUCCESSFUL'] && time() < $until) {
			sleep(2);
		}
		self::assertSame(['STATUS_SUCCESSFUL'], $pieceTasks(), 'the Speech model did not answer');
		// The worker hands the answer to «IA» right after it marks the task successful.
		sleep(5);
		self::assertSame('transcribing', self::meeting(self::$secretary, $meeting)['pieces'][0]['state'], 'the answer was taken with the folder in the way');
		self::tick();
		self::assertSame('transcribing', self::meeting(self::$secretary, $meeting)['pieces'][0]['state'], 'a tick that could not take the answer changed the Piece');
		rmdir($inTheWay);
		self::occ('files:scan', '--path=/' . self::ACCOUNT . '/files');

		self::retention(0);
		self::tick();
		$piece = self::meeting(self::$secretary, $meeting)['pieces'][0];
		self::assertSame('done', $piece['state']);
		self::assertNotSame('', trim((string)$piece['text']), 'spoken Spanish came back without text');
		self::assertSame($piece['text'], file_get_contents(self::recordings() . "/$meeting/0.txt"));
		self::assertSame([], self::tasks());
	}

	public function testMyMeetingsAreListedNewestFirstWithTheirStatesAndToNoOneElse(): void {
		$secretary = self::person();
		$folder = self::folder($secretary, 'Actas');
		$first = self::start($secretary, ['title' => 'Reunión de sector', 'folder' => $folder, 'consent' => true])['data']['meeting']['id'];
		$second = self::start($secretary, ['title' => 'Consejo técnico', 'folder' => $folder, 'consent' => true])['data']['meeting']['id'];
		self::assertSame(200, self::end($secretary, $first)['status']);

		$listed = self::ocs($secretary, 'GET', self::API . '/meetings');
		self::assertSame(200, $listed['status'], json_encode($listed['data']));
		self::assertSame(
			[[$second, 'Consejo técnico', 'recording'], [$first, 'Reunión de sector', 'transcribing']],
			array_map(static fn (array $meeting): array => [$meeting['id'], $meeting['title'], $meeting['state']], $listed['data']['meetings']),
		);
		self::assertArrayNotHasKey('pieces', $listed['data']['meetings'][0]);
		self::assertSame([], self::ocs(self::person(), 'GET', self::API . '/meetings')['data']['meetings']);
	}

	public function testEndingStopsTheRecordingOnceAndOnlyForItsSecretario(): void {
		$meeting = self::startMeeting();
		self::assertSame(404, self::end(self::person(), $meeting)['status']);
		self::assertSame(404, self::end(self::$secretary, $meeting + 1000)['status']);
		self::assertSame('recording', self::meeting(self::$secretary, $meeting)['state'], 'another person ended the Meeting');

		$before = time();
		$ended = self::end(self::$secretary, $meeting);
		self::assertSame(200, $ended['status'], json_encode($ended['data']));
		self::assertSame('transcribing', $ended['data']['meeting']['state']);
		self::assertGreaterThanOrEqual($before, $ended['data']['meeting']['endedAt']);
		self::assertLessThanOrEqual(time(), $ended['data']['meeting']['endedAt']);
		self::assertSame($ended['data']['meeting'], self::meeting(self::$secretary, $meeting));

		$again = self::end(self::$secretary, $meeting);
		self::assertSame(422, $again['status']);
		self::assertNotSame('', trim($again['data']['message']));
		self::assertSame($ended['data']['meeting']['endedAt'], self::meeting(self::$secretary, $meeting)['endedAt'], 'a second end moved the end time');
	}

	public function testAnyoneButItsSecretarioGetsNotFound(): void {
		$other = self::person();
		self::assertSame(404, self::ocs($other, 'GET', self::API . '/meetings/' . self::$meeting)['status']);
		self::assertSame(404, self::put($other, self::$meeting, 5, 0, 7_080, self::$audio)['status']);
		self::assertSame(404, self::ocs(self::$secretary, 'GET', self::API . '/meetings/' . (self::$meeting + 1000))['status']);
		self::assertSame([0], array_column(self::meeting(self::$secretary, self::$meeting)['pieces'], 'sequence'));
	}

	public function testAStartIsRefusedWithoutConsentATitleOrAFolderTheSecretarioCanOpen(): void {
		$other = self::person();
		$fields = ['title' => 'Consejo técnico', 'folder' => self::$folder, 'consent' => true];
		$refused = [
			'no consent' => ['consent' => false] + $fields,
			'an empty title' => ['title' => '  '] + $fields,
			'a title over 200 characters' => ['title' => str_repeat('a', 201)] + $fields,
			"someone else's folder" => ['folder' => self::folder($other, 'Ajena')] + $fields,
			'a file for a folder' => ['folder' => self::upload(self::$secretary, 'nota.txt', "Nota\n")] + $fields,
		];
		foreach ($refused as $case => $body) {
			$answer = self::start(self::$secretary, $body);
			self::assertSame(422, $answer['status'], $case);
			self::assertNotSame('', $answer['data']['message'], $case);
		}
		self::assertSame(201, self::start(self::$secretary, ['title' => str_repeat('a', 200)] + $fields)['status'], 'a title of 200 characters');
	}

	public function testAnUploadIsRefusedOutsideItsLimits(): void {
		$meeting = self::startMeeting();
		$refused = [
			'a negative sequence' => [-1, 0, 7_080, self::$audio],
			'a negative offset' => [0, -1, 7_080, self::$audio],
			'no duration' => [0, 0, 0, self::$audio],
			'a duration over 30 s' => [0, 0, self::MAX_DURATION + 1, self::$audio],
			'no body' => [0, 0, 7_080, ''],
			'a body that is no WAV' => [0, 0, 7_080, 'ID3' . str_repeat("\0", 100)],
			'a body over the limit' => [0, 0, 7_080, self::wav(self::MAX_BYTES - 44 + 1)],
		];
		foreach ($refused as $case => [$sequence, $offset, $duration, $body]) {
			$answer = self::put(self::$secretary, $meeting, $sequence, $offset, $duration, $body);
			self::assertSame(422, $answer['status'], $case);
			self::assertNotSame('', $answer['data']['message'], $case);
		}
		self::assertSame([], self::meeting(self::$secretary, $meeting)['pieces']);
		self::assertSame(201, self::put(self::$secretary, $meeting, 0, 0, self::MAX_DURATION, self::$audio)['status'], 'a Piece of 30 s');
		self::assertSame(201, self::put(self::$secretary, $meeting, 1, 0, 7_080, self::wav(self::MAX_BYTES - 44))['status'], 'a body at the limit');
		self::assertSame('done', self::transcribed($meeting, 0)['state']);
		self::assertSame('done', self::transcribed($meeting, 1)['state']);
	}

	public function testTheRecordingsAccountOutlivesARepair(): void {
		self::occ('maintenance:repair');
		$account = json_decode(self::occ('user:info', self::ACCOUNT, '--output=json'), true);
		self::assertFalse($account['enabled']);
		self::assertSame(self::$audio, file_get_contents(self::recordings() . '/' . self::$meeting . '/0.wav'));
	}

	/**
	 * @param array<string, mixed> $body
	 * @return array{status: int, data: mixed}
	 */
	private static function start(string $person, array $body): array {
		return self::ocs($person, 'POST', self::API . '/meetings', $body);
	}

	/** @return array{status: int, data: mixed} $person's answer to ending the Meeting $meeting */
	private static function end(string $person, int $meeting): array {
		return self::ocs($person, 'POST', self::API . "/meetings/$meeting/end");
	}

	/** A fresh Meeting of the Secretario's, and its id. */
	private static function startMeeting(): int {
		$answer = self::start(self::$secretary, ['title' => 'Reunión de sector', 'folder' => self::$folder, 'consent' => true]);
		self::assertSame(201, $answer['status'], json_encode($answer['data']));
		return $answer['data']['meeting']['id'];
	}

	/**
	 * Uploads a Piece as the browser does: its WAV as the body.
	 *
	 * @return array{status: int, data: mixed}
	 */
	private static function put(string $person, int $meeting, int $sequence, int $offset, int $duration, string $wav): array {
		return self::ocsBody($person, 'PUT', self::API . "/meetings/$meeting/pieces/$sequence?offset=$offset&duration=$duration", $wav, 'audio/wav');
	}

	/** @return array<string, mixed> the Meeting as $person reads it, with its Pieces after $since */
	private static function meeting(string $person, int $id, ?int $since = null): array {
		$answer = self::ocs($person, 'GET', self::API . "/meetings/$id" . ($since === null ? '' : "?since=$since"));
		self::assertSame(200, $answer['status'], json_encode($answer['data']));
		return $answer['data']['meeting'];
	}

	/**
	 * Asks for the Meeting until its Piece $sequence is no longer being transcribed, or fails after WAIT.
	 *
	 * @return array<string, mixed> the Piece
	 */
	private static function transcribed(int $meeting, int $sequence): array {
		$until = time() + self::WAIT;
		do {
			foreach (self::meeting(self::$secretary, $meeting)['pieces'] as $piece) {
				if ($piece['sequence'] === $sequence && $piece['state'] !== 'transcribing') {
					return $piece;
				}
			}
			sleep(2);
		} while (time() < $until);
		self::fail("the Piece $sequence of the Meeting $meeting was still being transcribed after " . self::WAIT . ' s');
	}

	/** A WAV of $bytes of silence (48 kHz, 16-bit, mono). */
	private static function wav(int $bytes): string {
		$data = str_repeat("\0", $bytes);
		return 'RIFF' . pack('V', 36 + strlen($data)) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, 48_000, 96_000, 2, 16) . 'data' . pack('V', strlen($data)) . $data;
	}

	/** $wav with a chunk of its own after the samples that holds $text: decoders skip it, a log of the bytes would show it. */
	private static function withChunk(string $wav, string $text): string {
		$chunk = 'iaSN' . pack('V', strlen($text)) . $text . (strlen($text) % 2 === 1 ? "\0" : '');
		return 'RIFF' . pack('V', unpack('V', substr($wav, 4, 4))[1] + strlen($chunk)) . substr($wav, 8) . $chunk;
	}

	/** The Recordings account's Files on disk, as the operator's backup sees them. */
	private static function recordings(): string {
		return trim(self::occ('config:system:get', 'datadirectory')) . '/' . self::ACCOUNT . '/files';
	}

	/** @return list<string> the tables of «IA» and TaskProcessing with a row that holds $needle */
	private static function tablesHolding(string $needle): array {
		$config = static fn (string $key): string => trim(self::occ('config:system:get', $key));
		$db = new PDO('pgsql:host=' . $config('dbhost') . ';dbname=' . $config('dbname'), $config('dbuser'), $config('dbpassword'));
		$prefix = $config('dbtableprefix');
		// A JSON column keeps accents escaped: the needle is looked for both ways.
		$forms = [$needle, trim((string)json_encode($needle), '"')];
		$holding = [];
		foreach (['ia_meetings', 'ia_pieces', 'taskprocessing_tasks'] as $table) {
			$values = implode("\n", array_map('strval', array_merge(...array_map('array_values', $db->query("SELECT * FROM {$prefix}{$table}")->fetchAll(PDO::FETCH_ASSOC)))));
			if (array_filter($forms, static fn (string $form): bool => str_contains($values, $form)) !== []) {
				$holding[] = $table;
			}
		}
		return $holding;
	}
}
