<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Tests\Seam;

use PHPUnit\Framework\Attributes\Depends;

/**
 * The nightly backup, which stops the whole server (APS-Conecta/ia#135): no Run starts from 20
 * minutes before the `backup_time` of the «IA» contract to 20 minutes after it, an Off-hours Run
 * waits until the Model has answered since, and the attempt the backup cut is not counted. Each
 * night's ticks, and TaskProcessing's worker, run on a clock moved to it (libfaketime), so no
 * Review's step reaches the Model. A Piece the backup cut is transcribed after it (APS-Conecta/ia#254).
 *
 * The backup is at 00:05 UTC, which is the evening before in the server's timezone: its pause
 * crosses midnight in UTC, and Off hours hold it.
 */
final class BackupPauseTest extends SeamTestCase {
	private const DAY = 24 * 60 * 60;

	/** The Unix time of the backup minute() counts from. */
	private static int $backup;

	public static function setUpBeforeClass(): void {
		self::settle();
		self::timezone('America/Santiago');
		// None during the short Review's ticks, so that no other class's Run starts.
		self::offHoursLater();
	}

	public function testAShortReviewWaitsUntil20MinutesAfterTheBackup(): void {
		self::$backup = intdiv(time(), 60) * 60;
		self::backupTime(gmdate('H:i', self::$backup));
		[$owner, $id] = self::review((string)file_get_contents(__DIR__ . '/fixtures/curacion-corto.txt'));
		self::assertSame('waiting', self::state($owner, $id), 'asked for while the backup starts');
		self::tickAt(self::minute(19));
		self::assertSame('waiting', self::state($owner, $id));
		self::assertSame([], self::tasks());
		self::tickAt(self::minute(20));
		self::assertSame('working', self::state($owner, $id));

		self::loseTask();
		self::backupTime('24:00');
		self::tickAt(self::minute(19));
		self::assertSame('working', self::state($owner, $id), 'a value that is not a time pauses nothing');
		self::loseTask();
		self::remove($owner, 'documento.md');
	}

	#[Depends('testAShortReviewWaitsUntil20MinutesAfterTheBackup')]
	public function testAnOffHoursRunWaitsFrom20MinutesBeforeTheBackupUntilTheModelAnswersAfterIt(): void {
		self::night(2);
		[$owner, $id] = self::review(OffHoursBeforeRestartTest::longText());
		self::tickAt(self::minute(-20));
		self::assertSame('waiting', self::state($owner, $id));
		self::assertSame(['STATUS_SCHEDULED'], array_column(self::probes(), 'status'));

		// The Model answers that probe before the server stops, and the first tick after takes the answer.
		self::workAt(self::minute(-10));
		self::tickAt(self::minute(20));
		self::assertSame('waiting', self::state($owner, $id), 'an answer from before the backup does not end the pause');
		self::assertSame([], self::tasks());
		self::assertSame(['STATUS_SCHEDULED'], array_column(self::probes(), 'status'), 'the Model is asked at once whether it is back');

		self::workAt(self::minute(20));
		self::tickAt(self::minute(25));
		self::assertSame('working', self::state($owner, $id));
		self::loseTask();
		self::remove($owner, 'documento.md');
	}

	#[Depends('testAnOffHoursRunWaitsFrom20MinutesBeforeTheBackupUntilTheModelAnswersAfterIt')]
	public function testARunTheBackupCutResumesAfterItWithItsAttemptNotCounted(): void {
		self::night(3);
		[$owner, $id] = self::review(OffHoursBeforeRestartTest::longText());
		// Two attempts fail before the backup: a third one counted would fail the Run.
		self::tickAt(self::minute(-31));
		self::loseTask();
		self::tickAt(self::minute(-26));
		self::loseTask();
		self::tickAt(self::minute(-21));
		self::assertSame('working', self::state($owner, $id), 'a minute before the pause a step still starts');
		// The server stops with the worker on the step: its task stays running for good.
		self::sql('UPDATE *PREFIX*taskprocessing_tasks SET status = 2, started_at = ' . self::minute(-21) . ' WHERE id = ' . (int)self::tasks()[0]['id']);

		self::tickAt(self::minute(20));
		self::assertSame('waiting', self::state($owner, $id));
		self::workAt(self::minute(20));
		self::tickAt(self::minute(25));
		self::assertSame('working', self::state($owner, $id));

		// Outside Off hours, so that no other class's Run starts once this one ends.
		self::offHoursWindow('10:00', '11:00');
		self::loseTask();
		self::tickAt(self::minute(30));
		self::assertSame('failed', self::state($owner, $id), 'a failure after the backup counts, on top of the two before it');
		self::settle();
	}

	/** The Speech model can't read the Piece's audio during the backup, and can after it. */
	public function testAPieceThatFailsDuringTheBackupIsTranscribedAfterItAndItsMeetingHasItsWholeTranscript(): void {
		$audio = (string)file_get_contents(__DIR__ . '/fixtures/pregunta-chilena.wav');
		[$secretary, $id] = self::freshMeeting();
		self::assertSame(201, self::putPiece($secretary, $id, 0, 0, 7_080, $audio)['status']);
		$before = self::transcribed($secretary, $id, 0);
		self::$backup = intdiv(time(), 60) * 60;
		self::backupTime(gmdate('H:i', self::$backup));
		self::assertSame(201, self::putPiece($secretary, $id, 1, 7_080, 7_080, self::noAudio())['status']);
		self::assertSame(200, self::endMeeting($secretary, $id)['status']);
		self::until(static fn (): bool => array_intersect(self::pieceTasks(), ['STATUS_SCHEDULED', 'STATUS_RUNNING']) === [], 'the Speech model refuses the Piece', self::PIECE_WAIT);
		self::tickAt(self::minute(19));
		$meeting = self::meeting($secretary, $id);
		self::assertSame(['transcribing', 'transcribing'], [$meeting['state'], $meeting['pieces'][1]['state']], 'the backup explains the failure');
		self::assertSame(['STATUS_FAILED'], self::pieceTasks(), 'nothing is asked until the pause is over');

		file_put_contents(self::recordings() . "/$id/1.wav", $audio);
		self::occ('files:scan', '--path=/' . self::ACCOUNT . '/files');
		self::tickAt(self::minute(20));
		self::assertSame(['STATUS_SCHEDULED'], self::pieceTasks(), 'the Piece the backup cut is asked for again, and no other');
		// The health probes, the Piece and the Acta.
		for ($run = 0; $run < 8 && self::tasks() !== []; $run++) {
			self::workAt(self::minute(20));
		}
		$meeting = self::meeting($secretary, $id);
		self::assertSame($before, $meeting['pieces'][0]);
		self::assertSame('done', $meeting['pieces'][1]['state']);
		self::assertNotSame('', trim((string)$meeting['pieces'][1]['text']), 'spoken Spanish came back without text');
		self::assertContains($meeting['state'], ['writing', 'ready'], 'its Acta is written once it has its whole Transcript');
		self::backupTime('24:00');
		self::settle();
	}

	/**
	 * Moves minute() to the backup of 00:05 UTC $days from today, with the Model having answered an hour
	 * before it, and Off hours from then on: none until then, so that no other class's Run starts first.
	 */
	private static function night(int $days): void {
		self::$backup = (intdiv(time(), self::DAY) + $days) * self::DAY + 5 * 60;
		self::backupTime('00:05');
		self::offHoursWindow('10:00', '11:00');
		self::tickAt(self::minute(-60));
		self::workAt(self::minute(-60));
		self::tickAt(self::minute(-55));
		self::assertSame([], self::probes(), 'the Model answered');
		self::offHoursWindow('19:00', '23:00');
	}

	/** The Unix time $minutes from the backup. */
	private static function minute(int $minutes): int {
		return self::$backup + $minutes * 60;
	}

	/** @return array{string, int} a fresh person and the Review they ask for of a document that says $text */
	private static function review(string $text): array {
		$owner = self::person();
		$created = self::ocs($owner, 'POST', '/apps/ia/api/v1/reviews', ['fileId' => self::upload($owner, 'documento.md', $text)]);
		self::assertSame(201, $created['status']);
		return [$owner, $created['data']['review']['id']];
	}
}
