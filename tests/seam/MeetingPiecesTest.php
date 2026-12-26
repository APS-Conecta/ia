<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Tests\Seam;

/**
 * «Escriba Virtual»'s tracer (APS-Conecta/ia#55): a Secretario de actas starts a Meeting, uploads a
 * Piece as the browser would, and reads its text back, written by the real Speech model through
 * TaskProcessing. The Piece's task carries the Recordings account, whose home holds the audio and
 * the text (ADR 0005). Only what doesn't depend on the Speech model's wording is asserted.
 */
final class MeetingPiecesTest extends SeamTestCase {
	private const API = '/apps/ia/api/v1';
	/** The longest Piece, in milliseconds, and the largest body, in bytes, an upload takes. */
	private const MAX_DURATION = 30_000;
	private const MAX_BYTES = 2 * 1024 * 1024;
	/** The longest Recording, in milliseconds of recording time: 3 hours. */
	private const MAX_RECORDING = 3 * 3600 * 1000;
	/** The most characters a typed Lugar or Preside takes, and Asistentes, «Se excusan» or a Tabla. */
	private const MAX_LINE = 200;
	private const MAX_LIST = 4000;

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
		self::$started = self::startMeeting(self::$secretary, ['title' => 'Consejo técnico', 'folder' => self::$folder, 'consent' => true]);
		self::$meeting = self::$started['data']['meeting']['id'] ?? 0;
		self::$uploaded = self::putPiece(self::$secretary, self::$meeting, 0, 0, 7_080, self::$audio);
		self::$piece = self::transcribed(self::$secretary, self::$meeting, 0);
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
		$account = self::accountInfo(self::ACCOUNT);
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

	public function testEstadoHoldsNothingOfTheMeeting(): void {
		$estado = (string)json_encode(self::estado(self::admin()), JSON_UNESCAPED_UNICODE);
		self::assertStringNotContainsString(self::$piece['text'], $estado, 'the text reached «Estado»');
		self::assertStringNotContainsString(self::$sentinel, $estado, 'the audio reached «Estado»');
	}

	public function testNoLogHoldsTheAudioOrTheText(): void {
		self::assertSame([], self::logsHolding(self::$sentinel), 'the audio reached a log');
		self::assertSame([], self::logsHolding(self::$piece['text']), 'the text reached a log');
	}

	public function testTheSameSequenceUploadedAgainIsThePieceAlreadyThere(): void {
		$again = self::putPiece(self::$secretary, self::$meeting, 0, 0, 7_080, self::withChunk(self::$audio, 'otra'));
		self::assertSame(200, $again['status'], json_encode($again['data']));
		self::assertSame(self::$piece, $again['data']['piece']);
		self::assertSame([self::$piece], self::meeting(self::$secretary, self::$meeting)['pieces']);
		self::assertSame(self::$audio, file_get_contents(self::recordings() . '/' . self::$meeting . '/0.wav'));
	}

	public function testSinceListsOnlyThePiecesAfterIt(): void {
		[$secretary, $meeting] = self::freshMeeting();
		self::assertSame(201, self::putPiece($secretary, $meeting, 0, 0, 7_080, self::$audio)['status']);
		self::assertSame(201, self::putPiece($secretary, $meeting, 1, 7_080, 7_080, self::$audio)['status']);
		self::transcribed($secretary, $meeting, 1);
		self::assertSame([0, 1], array_column(self::meeting($secretary, $meeting)['pieces'], 'sequence'));
		self::assertSame([1], array_column(self::meeting($secretary, $meeting, 0)['pieces'], 'sequence'));
		self::assertSame([], self::meeting($secretary, $meeting, 1)['pieces']);
	}

	public function testAPieceTheSpeechModelCannotReadFails(): void {
		[$secretary, $meeting] = self::freshMeeting();
		self::backupHalfADayAway();
		self::assertSame(201, self::putPiece($secretary, $meeting, 0, 0, 1_000, self::noAudio())['status']);
		$piece = self::transcribed($secretary, $meeting, 0);
		self::assertSame('failed', $piece['state']);
		self::assertNull($piece['text']);
		self::assertSame([], self::tasks());
	}

	public function testAnUploadWhoseAudioCannotBeStoredOrThatNoProviderTakesLeavesNoPieceAndTheSameSequenceIsTakenAgain(): void {
		[$secretary, $meeting] = self::freshMeeting();
		self::occ('user:setting', self::ACCOUNT, 'files', 'quota', '1 B');
		try {
			self::assertSame(500, self::putPiece($secretary, $meeting, 0, 0, 7_080, self::$audio)['status']);
		} finally {
			self::occ('user:setting', self::ACCOUNT, 'files', 'quota', 'none');
		}
		self::assertSame([], self::meeting($secretary, $meeting)['pieces']);
		$admin = self::admin();
		[$refused, $speech] = self::withoutSpeech(static function () use ($secretary, $meeting, $admin): array {
			$refused = self::putPiece($secretary, $meeting, 0, 0, 7_080, self::$audio);
			// Ticks less than Health::GAP (15 minutes) apart, past Health::ALERT (30 minutes).
			foreach ([1, 15, 29, 32] as $minutes) {
				self::later($minutes);
			}
			return [$refused, self::health($admin, 'speech')];
		});
		self::assertSame(503, $refused['status'], 'with no provider the browser keeps the Piece and sends it again');
		self::assertSame('El modelo de voz no está disponible. La pieza se enviará de nuevo en unos segundos.', $refused['data']['message']);
		self::assertFalse($speech['provider'], '«Estado» says no provider takes the Speech model\'s tasks');
		self::assertNotSame('down', $speech['state'], 'with no provider the Speech model is not probed');
		self::assertSame([], self::notified($admin, 'El modelo de voz de «IA» no responde'), 'nor are the admins told it is down');
		self::assertSame([], self::meeting($secretary, $meeting)['pieces']);
		self::assertFileDoesNotExist(self::recordings() . "/$meeting/0.wav");
		self::assertSame(201, self::putPiece($secretary, $meeting, 0, 0, 7_080, self::$audio)['status']);
		$piece = self::transcribed($secretary, $meeting, 0);
		self::assertSame('done', $piece['state']);
		self::assertNotSame('', trim((string)$piece['text']), 'spoken Spanish came back without text');
	}

	public function testAnAnswerThePieceCouldNotTakeOutlivesRetentionAndIsTakenAtTheNextTick(): void {
		[$secretary, $meeting] = self::freshMeeting();
		self::textInTheWay($meeting, 0, true);
		self::assertSame(201, self::putPiece($secretary, $meeting, 0, 0, 7_080, self::$audio)['status']);
		self::untakenAnswers(1);
		self::assertSame('transcribing', self::meeting($secretary, $meeting)['pieces'][0]['state'], 'the answer was taken with the folder in the way');
		self::tick();
		self::assertSame('transcribing', self::meeting($secretary, $meeting)['pieces'][0]['state'], 'a tick that could not take the answer changed the Piece');
		self::textInTheWay($meeting, 0, false);

		self::retention(0);
		self::tick();
		$piece = self::meeting($secretary, $meeting)['pieces'][0];
		self::assertSame('done', $piece['state']);
		self::assertNotSame('', trim((string)$piece['text']), 'spoken Spanish came back without text');
		self::assertSame($piece['text'], file_get_contents(self::recordings() . "/$meeting/0.txt"));
		self::assertSame([], self::tasks());
	}

	public function testMyMeetingsAreListedNewestFirstWithTheirStatesAndToNoOneElse(): void {
		$secretary = self::person();
		$folder = self::folder($secretary, 'Actas');
		$first = self::startMeeting($secretary, ['title' => 'Reunión de sector', 'folder' => $folder, 'consent' => true])['data']['meeting']['id'];
		self::assertSame(200, self::endMeeting($secretary, $first)['status']);
		$second = self::startMeeting($secretary, ['title' => 'Consejo técnico', 'folder' => $folder, 'consent' => true])['data']['meeting']['id'];

		$listed = self::ocs($secretary, 'GET', self::API . '/meetings');
		self::assertSame(200, $listed['status'], json_encode($listed['data']));
		self::assertSame(
			[[$second, 'Consejo técnico', 'recording'], [$first, 'Reunión de sector', 'ready']],
			array_map(static fn (array $meeting): array => [$meeting['id'], $meeting['title'], $meeting['state']], $listed['data']['meetings']),
		);
		self::assertArrayNotHasKey('pieces', $listed['data']['meetings'][0]);
		self::assertSame([], self::ocs(self::person(), 'GET', self::API . '/meetings')['data']['meetings']);
	}

	public function testEndingStopsTheRecordingOnceAndOnlyForItsSecretario(): void {
		[$secretary, $meeting] = self::freshMeeting();
		self::assertSame(404, self::endMeeting(self::person(), $meeting)['status']);
		self::assertSame(404, self::endMeeting($secretary, $meeting + 1000)['status']);
		self::assertSame('recording', self::meeting($secretary, $meeting)['state'], 'another person ended the Meeting');

		$before = time();
		$ended = self::endMeeting($secretary, $meeting);
		self::assertSame(200, $ended['status'], json_encode($ended['data']));
		// With no Piece to wait for, its Acta is saved at once (ActaTest).
		self::assertSame('ready', $ended['data']['meeting']['state']);
		self::assertGreaterThanOrEqual($before, $ended['data']['meeting']['endedAt']);
		self::assertLessThanOrEqual(time(), $ended['data']['meeting']['endedAt']);
		self::assertSame($ended['data']['meeting'], self::meeting($secretary, $meeting));

		$again = self::endMeeting($secretary, $meeting);
		self::assertSame(422, $again['status']);
		self::assertNotSame('', trim($again['data']['message']));
		self::assertSame($ended['data']['meeting']['endedAt'], self::meeting($secretary, $meeting)['endedAt'], 'a second end moved the end time');
	}

	public function testAnyoneButItsSecretarioGetsNotFound(): void {
		$other = self::person();
		self::assertSame(404, self::ocs($other, 'GET', self::API . '/meetings/' . self::$meeting)['status']);
		self::assertSame(404, self::putPiece($other, self::$meeting, 5, 0, 7_080, self::$audio)['status']);
		self::assertSame(404, self::ocs(self::$secretary, 'GET', self::API . '/meetings/' . (self::$meeting + 1000))['status']);
		self::assertSame([0], array_column(self::meeting(self::$secretary, self::$meeting)['pieces'], 'sequence'));
	}

	public function testAStartIsRefusedWithoutConsentATitleOrAFolderTheSecretarioCanOpenOrWithATypedFieldOverItsLimit(): void {
		$secretary = self::person();
		$other = self::person();
		$fields = ['title' => 'Consejo técnico', 'folder' => self::folder($secretary, 'Actas'), 'consent' => true];
		$refused = [
			'no consent' => ['consent' => false] + $fields,
			'an empty title' => ['title' => '  '] + $fields,
			'a title over 200 characters' => ['title' => str_repeat('a', 201)] + $fields,
			"someone else's folder" => ['folder' => self::folder($other, 'Ajena')] + $fields,
			'a file for a folder' => ['folder' => self::upload($secretary, 'nota.txt', "Nota\n")] + $fields,
			'a Lugar over its limit' => ['place' => str_repeat('á', self::MAX_LINE + 1)] + $fields,
			'a Preside over its limit' => ['presides' => str_repeat('á', self::MAX_LINE + 1)] + $fields,
			'Asistentes over their limit' => ['attendees' => str_repeat('á', self::MAX_LIST + 1)] + $fields,
			'a «Se excusan» over its limit' => ['excused' => str_repeat('á', self::MAX_LIST + 1)] + $fields,
			'a Tabla over its limit' => ['tabla' => str_repeat('á', self::MAX_LIST + 1)] + $fields,
		];
		foreach ($refused as $case => $body) {
			$answer = self::startMeeting($secretary, $body);
			self::assertSame(422, $answer['status'], $case);
			self::assertNotSame('', $answer['data']['message'], $case);
		}
		self::assertSame(201, self::startMeeting($secretary, ['title' => str_repeat('a', 200)] + $fields)['status'], 'a title of 200 characters');
		// Characters, not bytes: «á» takes two. Each start is another person's: a person records one Meeting at a time.
		foreach ([0, 1] as $under) {
			$person = self::person();
			$typed = [
				'place' => str_repeat('á', self::MAX_LINE - $under),
				'presides' => str_repeat('á', self::MAX_LINE - $under),
				'attendees' => str_repeat('á', self::MAX_LIST - $under),
				'excused' => str_repeat('á', self::MAX_LIST - $under),
				'tabla' => str_repeat('á', self::MAX_LIST - $under),
				'folder' => self::folder($person, 'Actas'),
			];
			self::assertSame(201, self::startMeeting($person, $typed + $fields)['status'], "typed fields $under under their limits");
		}
	}

	public function testAPersonRecordsOneMeetingAtATimeAndASecondStartLinksToTheRunningOne(): void {
		[$secretary, $running] = self::freshMeeting();
		$fields = ['title' => 'Consejo técnico', 'folder' => self::folder($secretary, 'Consejo'), 'consent' => true];
		$second = self::startMeeting($secretary, $fields);
		self::assertSame(409, $second['status'], json_encode($second['data']));
		self::assertSame($running, $second['data']['meeting']);
		self::assertStringContainsString('«Reunión de sector»', $second['data']['message']);

		self::assertSame(200, self::pauseMeeting($secretary, $running)['status']);
		$paused = self::startMeeting($secretary, $fields);
		self::assertSame([409, $running], [$paused['status'], $paused['data']['meeting'] ?? null], 'a second start while paused');
		self::assertSame([$running], array_column(self::ocs($secretary, 'GET', self::API . '/meetings')['data']['meetings'], 'id'), 'a refused start left a Meeting');

		[$other] = self::freshMeeting();
		self::assertNotSame($secretary, $other, 'another person records at the same time');
		self::assertSame(200, self::endMeeting($secretary, $running)['status']);
		self::assertSame(201, self::startMeeting($secretary, $fields)['status'], 'a start once the Meeting has ended');
	}

	public function testPauseAndResumeMoveTheMeetingOnlyForItsSecretarioAndAPausedMeetingEnds(): void {
		[$secretary, $meeting] = self::freshMeeting();
		$startedAt = self::meeting($secretary, $meeting)['startedAt'];
		self::assertSame(404, self::pauseMeeting(self::person(), $meeting)['status']);
		self::assertSame(404, self::pauseMeeting($secretary, $meeting + 1000)['status']);
		self::assertSame(422, self::resumeMeeting($secretary, $meeting)['status'], 'a resume while recording');

		$paused = self::pauseMeeting($secretary, $meeting);
		self::assertSame(200, $paused['status'], json_encode($paused['data']));
		self::assertSame('paused', $paused['data']['meeting']['state']);
		self::assertSame(['paused'], array_column(self::ocs($secretary, 'GET', self::API . '/meetings')['data']['meetings'], 'state'));
		self::assertSame(422, self::pauseMeeting($secretary, $meeting)['status'], 'a second pause');
		self::assertSame(404, self::resumeMeeting(self::person(), $meeting)['status']);
		// The Piece the browser cut when it paused arrives after the pause.
		self::assertSame(201, self::putPiece($secretary, $meeting, 0, 0, 1_000, self::noAudio())['status']);
		self::transcribed($secretary, $meeting, 0);

		$resumed = self::resumeMeeting($secretary, $meeting);
		self::assertSame(200, $resumed['status'], json_encode($resumed['data']));
		self::assertSame('recording', $resumed['data']['meeting']['state']);
		self::assertSame(200, self::pauseMeeting($secretary, $meeting)['status']);
		$ended = self::endMeeting($secretary, $meeting);
		self::assertSame(200, $ended['status'], json_encode($ended['data']));
		self::assertNotContains($ended['data']['meeting']['state'], ['recording', 'paused']);
		self::assertSame($startedAt, $ended['data']['meeting']['startedAt'], 'a pause moved the start');
		self::assertSame(422, self::pauseMeeting($secretary, $meeting)['status'], 'a pause once ended');
		self::assertSame(422, self::resumeMeeting($secretary, $meeting)['status'], 'a resume once ended');
	}

	public function testAMutedStretchIsMarkedInTheMeetingAndNeverReachesTheActa(): void {
		[$secretary, $meeting] = self::freshMeeting();
		self::assertSame(422, self::muteMeeting($secretary, $meeting, 0, true)['status'], 'an unmute while not muted');
		self::assertSame(404, self::muteMeeting(self::person(), $meeting, 0)['status']);
		self::assertSame(422, self::muteMeeting($secretary, $meeting, -1)['status'], 'a mute before the start');
		self::assertSame(422, self::muteMeeting($secretary, $meeting, self::MAX_RECORDING + 1)['status'], 'a mute past 3 hours');
		$muted = self::muteMeeting($secretary, $meeting, 5_000);
		self::assertSame(200, $muted['status'], json_encode($muted['data']));
		self::assertSame('recording', $muted['data']['meeting']['state'], 'a mute moved the state');
		self::assertSame([['offset' => 5_000, 'duration' => null, 'mark' => '(silenciado)']], $muted['data']['meeting']['muted']);
		self::assertSame(422, self::muteMeeting($secretary, $meeting, 6_000)['status'], 'a second mute');
		self::assertSame(422, self::muteMeeting($secretary, $meeting, 4_000, true)['status'], 'an unmute before the mute');
		self::assertSame(422, self::muteMeeting($secretary, $meeting, self::MAX_RECORDING + 1, true)['status'], 'a muted stretch ending past 3 hours');
		self::assertSame(200, self::muteMeeting($secretary, $meeting, 5_000 + 125_000, true)['status']);
		self::assertSame([['offset' => 5_000, 'duration' => 125_000, 'mark' => '(silenciado 2 min)']], self::meeting($secretary, $meeting)['muted']);
		self::assertSame(200, self::muteMeeting($secretary, $meeting, 200_000)['status']);
		self::assertSame(200, self::muteMeeting($secretary, $meeting, 200_000 + 59_999, true)['status']);
		self::assertSame('(silenciado menos de 1 min)', self::meeting($secretary, $meeting)['muted'][1]['mark']);
		self::assertSame(200, self::muteMeeting($secretary, $meeting, 300_000)['status']);
		self::assertSame(200, self::muteMeeting($secretary, $meeting, 360_000, true)['status']);
		self::assertSame('(silenciado 1 min)', self::meeting($secretary, $meeting)['muted'][2]['mark'], 'a stretch of exactly 60 s');
		self::assertSame(200, self::muteMeeting($secretary, $meeting, self::MAX_RECORDING - 1_000)['status'], 'a mute just under 3 hours');
		self::assertSame(200, self::muteMeeting($secretary, $meeting, self::MAX_RECORDING, true)['status'], 'an unmute at 3 hours');
		self::assertSame(1_000, self::meeting($secretary, $meeting)['muted'][3]['duration']);
		self::assertSame(200, self::muteMeeting($secretary, $meeting, self::MAX_RECORDING)['status'], 'a mute at 3 hours');
		self::assertSame(200, self::pauseMeeting($secretary, $meeting)['status']);
		self::assertSame(0, self::meeting($secretary, $meeting)['muted'][4]['duration'], 'a pause closed the stretch at 3 hours');
		self::assertSame(422, self::muteMeeting($secretary, $meeting, 0)['status'], 'a mute of a paused Meeting');
		$ended = self::endMeeting($secretary, $meeting);
		self::assertSame(200, $ended['status']);
		self::assertSame(422, self::muteMeeting($secretary, $meeting, 0)['status'], 'a mute of an ended Meeting');
	}

	public function testAMutedStretchOpenWhenTheMeetingEndsIsClosedByIt(): void {
		[$secretary, $meeting] = self::freshMeeting();
		self::assertSame(200, self::muteMeeting($secretary, $meeting, self::MAX_RECORDING - 1_000)['status']);
		self::assertSame(200, self::endMeeting($secretary, $meeting)['status']);
		$stretch = self::meeting($secretary, $meeting)['muted'][0];
		self::assertNotNull($stretch['duration'], 'the end left the stretch open');
		self::assertLessThanOrEqual(1_000, $stretch['duration']);
		self::assertSame('(silenciado menos de 1 min)', $stretch['mark']);
	}

	public function testAnUploadIsRefusedOutsideItsLimits(): void {
		[$secretary, $meeting] = self::freshMeeting();
		$refused = [
			'a negative sequence' => [-1, 0, 7_080, self::$audio],
			'a negative offset' => [0, -1, 7_080, self::$audio],
			'no duration' => [0, 0, 0, self::$audio],
			'a duration over 30 s' => [0, 0, self::MAX_DURATION + 1, self::$audio],
			'no body' => [0, 0, 7_080, ''],
			'a body that is no WAV' => [0, 0, 7_080, 'ID3' . str_repeat("\0", 100)],
			'a body over the limit' => [0, 0, 7_080, self::wav(self::MAX_BYTES - 44 + 1)],
			'a Piece that ends past 3 hours' => [2, self::MAX_RECORDING - self::MAX_DURATION + 1, self::MAX_DURATION, self::wav(32_000)],
		];
		foreach ($refused as $case => [$sequence, $offset, $duration, $body]) {
			$answer = self::putPiece($secretary, $meeting, $sequence, $offset, $duration, $body);
			self::assertSame(422, $answer['status'], $case);
			self::assertNotSame('', $answer['data']['message'], $case);
		}
		self::assertSame([], self::meeting($secretary, $meeting)['pieces']);
		self::assertSame(201, self::putPiece($secretary, $meeting, 0, 0, self::MAX_DURATION, self::$audio)['status'], 'a Piece of 30 s');
		self::assertSame(201, self::putPiece($secretary, $meeting, 1, 0, 7_080, self::wav(self::MAX_BYTES - 44))['status'], 'a body at the limit');
		self::assertSame(201, self::putPiece($secretary, $meeting, 2, self::MAX_RECORDING - self::MAX_DURATION, self::MAX_DURATION, self::wav(32_000))['status'], 'a Piece that ends at 3 hours');
		self::assertSame('done', self::transcribed($secretary, $meeting, 0)['state']);
		self::assertSame('done', self::transcribed($secretary, $meeting, 1)['state']);
	}

	public function testTheRecordingsAccountOutlivesARepair(): void {
		self::occ('maintenance:repair');
		$account = self::accountInfo(self::ACCOUNT);
		self::assertFalse($account['enabled']);
		self::assertSame(self::$audio, file_get_contents(self::recordings() . '/' . self::$meeting . '/0.wav'));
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
}
