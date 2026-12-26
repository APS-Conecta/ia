<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Tests\Seam;

use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\Group;

/**
 * A Piece whose task hangs (APS-Conecta/ia#65, carried over from #55), with the Speech model's
 * container paused (`make test-seam`'s speech-stuck group), so the connector's request hangs and
 * the task stays running. «Estado» counts the Piece as waiting and shows nothing of its Meeting. A
 * tick leaves a task still being asked alone; one past ModelGateway::STUCK fails the Piece, with
 * no text and no task left.
 */
#[Group('speech-stuck')]
final class SpeechStuckTest extends SeamTestCase {
	/** Minutes on the moved clock past ModelGateway::STUCK (20 minutes) since the task started. */
	private const PAST_STUCK = 25;
	/** Seconds the instance's worker may take to start the Piece's task. */
	private const START = 120;

	private static string $admin;
	private static string $secretary;
	private static string $sentinel;
	private static int $meeting;
	/** The Pieces «Estado» counted as waiting before this class sent its own. */
	private static int $before;

	public static function setUpBeforeClass(): void {
		self::$admin = self::admin();
		self::$secretary = self::person();
		self::$sentinel = 'IA-SENTINEL-' . bin2hex(random_bytes(6));
		$started = self::startMeeting(self::$secretary, [
			'title' => 'Comité ' . self::$sentinel,
			'folder' => self::folder(self::$secretary, 'Actas'),
			'consent' => true,
			'place' => 'Sala ' . self::$sentinel,
			'presides' => 'Preside ' . self::$sentinel,
			'attendees' => 'Asistente ' . self::$sentinel . ' — Enfermera',
			'excused' => 'Excusado ' . self::$sentinel,
			'tabla' => 'Tema ' . self::$sentinel,
		]);
		self::assertSame(201, $started['status'], json_encode($started['data']));
		self::$meeting = $started['data']['meeting']['id'];
		self::$before = self::estado(self::$admin)['waiting']['pieces'];
		self::assertSame(201, self::putPiece(self::$secretary, self::$meeting, 0, 0, 7_080, (string)file_get_contents(__DIR__ . '/fixtures/pregunta-chilena.wav'))['status']);
		$until = time() + self::START;
		while (self::pieceTasks() !== ['STATUS_RUNNING'] && time() < $until) {
			sleep(2);
		}
		self::assertSame(['STATUS_RUNNING'], self::pieceTasks(), 'the worker started the Piece\'s task');
	}

	public function testEstadoCountsThePieceWaitingAndShowsNothingOfItsMeeting(): void {
		$estado = self::estado(self::$admin);
		self::assertSame(self::$before + 1, $estado['waiting']['pieces']);
		self::assertStringNotContainsString(self::$sentinel, (string)json_encode($estado, JSON_UNESCAPED_UNICODE));
	}

	#[Depends('testEstadoCountsThePieceWaitingAndShowsNothingOfItsMeeting')]
	public function testATickLeavesATaskStillBeingAskedAloneAndOnePastStuckFailsThePiece(): void {
		self::tick();
		self::assertSame('transcribing', self::meeting(self::$secretary, self::$meeting)['pieces'][0]['state'], 'a task still being asked was touched');
		self::assertSame(['STATUS_RUNNING'], self::pieceTasks());
		self::tick(self::PAST_STUCK);
		$piece = self::meeting(self::$secretary, self::$meeting)['pieces'][0];
		self::assertSame('failed', $piece['state']);
		self::assertNull($piece['text']);
		self::assertSame([], self::pieceTasks(), 'the stuck task is gone');
		self::assertSame(self::$before, self::estado(self::$admin)['waiting']['pieces']);
	}

	/** The server stops with the worker on the Piece: its task stays running for good (APS-Conecta/ia#254). */
	#[Depends('testATickLeavesATaskStillBeingAskedAloneAndOnePastStuckFailsThePiece')]
	public function testAPieceTheNightlyBackupCutsIsAskedForAgainAfterIt(): void {
		$backup = intdiv(time(), 60) * 60;
		self::backupTime(gmdate('H:i', $backup));
		self::assertSame(201, self::putPiece(self::$secretary, self::$meeting, 1, 7_080, 7_080, (string)file_get_contents(__DIR__ . '/fixtures/pregunta-chilena.wav'))['status']);
		self::sql("UPDATE *PREFIX*taskprocessing_tasks SET status = 2, started_at = $backup WHERE id = " . (int)self::tasks()[0]['id']);
		self::tickAt($backup + 19 * 60);
		self::assertSame(['STATUS_RUNNING'], self::pieceTasks(), 'nothing is asked until the pause is over');
		self::tickAt($backup + 20 * 60);
		self::assertSame('transcribing', self::meeting(self::$secretary, self::$meeting)['pieces'][1]['state']);
		self::assertSame(['STATUS_SCHEDULED'], self::pieceTasks(), 'the Piece is asked for again');

		self::backupTime('24:00');
		self::loseTask();
		self::tick();
		self::assertSame('failed', self::meeting(self::$secretary, self::$meeting)['pieces'][1]['state'], 'a task lost outside the backup');
	}
}
