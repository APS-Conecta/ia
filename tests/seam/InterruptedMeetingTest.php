<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Tests\Seam;

/**
 * Interrumpida Meetings (APS-Conecta/ia#62): the recording page sends a heartbeat, a Meeting whose
 * page stays silent for 2 minutes becomes Interrumpida at the run engine's next tick and keeps its
 * Pieces, «Continuar grabación» records on into it, and «Terminar y escribir el acta» ends it. The
 * Pieces sent are ones the Speech model fails at once (noAudio): no Model is waited for.
 */
final class InterruptedMeetingTest extends SeamTestCase {
	/** Seconds without a heartbeat after which a recording or paused Meeting is Interrumpida. */
	private const SILENT = 120;

	public function testAMeetingWhosePageIsSilentFor2MinutesIsInterrumpidaAtTheNextTickAndKeepsItsPieces(): void {
		// This test moves the clock first in its class: tick($minutes) counts from the first tick below.
		[$silent, $quiet] = self::freshMeeting();
		self::assertSame(201, self::putPiece($silent, $quiet, 0, 0, 1_000, self::noAudio())['status']);
		[$paused, $pausedMeeting] = self::freshMeeting();
		self::assertSame(200, self::pauseMeeting($paused, $pausedMeeting)['status']);
		[$beating, $beatingMeeting] = self::freshMeeting();

		self::tick(1);
		self::assertSame(['recording', 'paused', 'recording'], self::states([$silent => $quiet, $paused => $pausedMeeting, $beating => $beatingMeeting]), 'a minute without a heartbeat');
		// The heartbeat lands at least 2 s after the clock's start: at tick(2) it is under SILENT old, the others at SILENT or more.
		sleep(2);
		$beat = self::heartbeat($beating, $beatingMeeting);
		self::assertSame(200, $beat['status'], json_encode($beat['data']));
		self::assertSame([$beatingMeeting, 'recording'], [$beat['data']['meeting']['id'], $beat['data']['meeting']['state']]);
		self::assertArrayNotHasKey('pieces', $beat['data']['meeting'], 'a heartbeat reads no Piece');

		self::tick(intdiv(self::SILENT, 60));
		self::assertSame(['interrupted', 'interrupted', 'recording'], self::states([$silent => $quiet, $paused => $pausedMeeting, $beating => $beatingMeeting]), 'at the limit, and a heartbeat just under it');
		self::assertSame('failed', self::transcribed($silent, $quiet, 0)['state'], 'the Piece sent before the silence');
		$kept = self::meeting($silent, $quiet);
		self::assertSame(['interrupted', [0], null], [$kept['state'], array_column($kept['pieces'], 'sequence'), $kept['endedAt']]);
		self::assertFileExists(self::recordings() . "/$quiet/0.wav");
		self::assertSame(['interrupted'], array_column(self::ocs($silent, 'GET', '/apps/ia/api/v1/meetings')['data']['meetings'], 'state'));
	}

	public function testTheHeartbeatIsItsSecretariosAndRefusedOnceTheMeetingIsNeitherRecordingNorPaused(): void {
		[$secretary, $meeting] = self::freshMeeting();
		self::assertSame(404, self::heartbeat(self::person(), $meeting)['status']);
		self::assertSame(404, self::heartbeat($secretary, $meeting + 1000)['status']);
		self::assertSame(200, self::pauseMeeting($secretary, $meeting)['status']);
		self::assertSame([200, 'paused'], self::stateAfter(self::heartbeat($secretary, $meeting)), 'a paused Meeting');

		self::tickIn(intdiv(self::SILENT, 60) + 1);
		self::assertSame('interrupted', self::meeting($secretary, $meeting)['state'], 'a paused Meeting whose page fell silent');
		$refused = self::heartbeat($secretary, $meeting);
		self::assertSame(422, $refused['status'], 'an Interrumpida Meeting');
		self::assertNotSame('', trim($refused['data']['message']));
		self::assertSame('interrupted', self::meeting($secretary, $meeting)['state'], 'a refused heartbeat moved the Meeting');

		[$other, $ended] = self::freshMeeting();
		self::assertSame(200, self::endMeeting($other, $ended)['status']);
		self::assertSame(422, self::heartbeat($other, $ended)['status'], 'an ended Meeting');
	}

	public function testContinuarGrabacionRecordsOnIntoTheSameMeetingFromItsLastPiece(): void {
		[$secretary, $meeting] = self::interrupted();
		self::assertSame(404, self::continueMeeting(self::person(), $meeting)['status']);
		self::assertSame(404, self::continueMeeting($secretary, $meeting + 1000)['status']);

		$continued = self::continueMeeting($secretary, $meeting);
		self::assertSame(200, $continued['status'], json_encode($continued['data']));
		self::assertSame([$meeting, 'recording'], [$continued['data']['meeting']['id'], $continued['data']['meeting']['state']]);
		self::assertSame([0], array_column($continued['data']['meeting']['pieces'], 'sequence'), 'the Pieces it goes on from');
		self::assertSame(201, self::putPiece($secretary, $meeting, 1, 1_000, 1_000, self::noAudio())['status']);
		self::assertSame([0, 1], array_column(self::meeting($secretary, $meeting)['pieces'], 'sequence'));

		$again = self::continueMeeting($secretary, $meeting);
		self::assertSame(422, $again['status'], 'a recording Meeting');
		self::assertNotSame('', trim($again['data']['message']));
		// «Continuar grabación» counts as the page's heartbeat: a tick under SILENT after it leaves it recording.
		self::tickIn(1);
		self::assertSame('recording', self::meeting($secretary, $meeting)['state'], 'a tick a minute after «Continuar grabación»');
		self::assertSame(200, self::pauseMeeting($secretary, $meeting)['status']);
		self::assertSame(422, self::continueMeeting($secretary, $meeting)['status'], 'a paused Meeting');
	}

	public function testContinuarGrabacionIsRefusedWhileTheSecretarioRecordsOrPausesAnotherMeetingAndTakenOnceItHasEnded(): void {
		[$secretary, $meeting] = self::interrupted();
		$fields = ['title' => 'Consejo técnico', 'folder' => self::folder($secretary, 'Consejo'), 'consent' => true];
		$started = self::startMeeting($secretary, $fields);
		self::assertSame(201, $started['status'], 'a start beside an Interrumpida Meeting: ' . json_encode($started['data']));
		$other = $started['data']['meeting']['id'];

		$refused = self::continueMeeting($secretary, $meeting);
		self::assertSame([409, $other], [$refused['status'], $refused['data']['meeting'] ?? null], 'while recording another');
		self::assertStringContainsString('«Consejo técnico»', $refused['data']['message']);
		self::assertSame(200, self::pauseMeeting($secretary, $other)['status']);
		$paused = self::continueMeeting($secretary, $meeting);
		self::assertSame([409, $other], [$paused['status'], $paused['data']['meeting'] ?? null], 'while another is paused');
		self::assertSame('interrupted', self::meeting($secretary, $meeting)['state'], 'a refused «Continuar grabación» moved the Meeting');

		self::assertSame(200, self::endMeeting($secretary, $other)['status']);
		self::assertSame([200, 'recording'], self::stateAfter(self::continueMeeting($secretary, $meeting)), 'once the other has ended');
	}

	public function testTerminarYEscribirElActaEndsAnInterrumpidaMeetingAtItsLastSignOfLifeAndWritesItsActa(): void {
		$before = time();
		[$secretary, $meeting] = self::interrupted();
		$asked = time();
		self::assertSame(404, self::endMeeting(self::person(), $meeting)['status']);

		$ended = self::endMeeting($secretary, $meeting);
		self::assertSame(200, $ended['status'], json_encode($ended['data']));
		// Its only Piece has no text: the Acta is saved at once, without the Model (ActaTest).
		// Its Destination is named «Actas» and takes the Acta itself (ActaTest).
		self::assertSame(['ready', 'Actas'], [$ended['data']['meeting']['state'], $ended['data']['meeting']['acta']['folder'] ?? null]);
		self::assertSame([0], array_column($ended['data']['meeting']['pieces'], 'sequence'));
		// It ended when its page last answered, before the tick that found it silent: not when it was ended.
		self::assertGreaterThanOrEqual($before, $ended['data']['meeting']['endedAt']);
		self::assertLessThan($asked, $ended['data']['meeting']['endedAt']);

		self::assertSame(422, self::endMeeting($secretary, $meeting)['status'], 'a second end');
		self::assertSame(422, self::continueMeeting($secretary, $meeting)['status'], '«Continuar grabación» once ended');
	}

	/**
	 * A fresh Secretario de actas and their Meeting, Interrumpida with one Piece: its page sent the
	 * Piece and fell silent, and the run engine ticked over 2 minutes later.
	 *
	 * @return array{0: string, 1: int} the Secretario and the Meeting's id
	 */
	private static function interrupted(): array {
		[$secretary, $meeting] = self::freshMeeting();
		self::assertSame(201, self::putPiece($secretary, $meeting, 0, 0, 1_000, self::noAudio())['status']);
		self::transcribed($secretary, $meeting, 0);
		self::tickIn(intdiv(self::SILENT, 60) + 1);
		self::assertSame('interrupted', self::meeting($secretary, $meeting)['state']);
		return [$secretary, $meeting];
	}

	/**
	 * @param array{status: int, data: mixed} $answer
	 * @return array{0: int, 1: ?string} the answer's status and the state of the Meeting it carries
	 */
	private static function stateAfter(array $answer): array {
		return [$answer['status'], $answer['data']['meeting']['state'] ?? null];
	}

	/**
	 * @param array<string, int> $meetings each Secretario de actas with their Meeting
	 * @return list<string> each Meeting's state, in order
	 */
	private static function states(array $meetings): array {
		return array_values(array_map(static fn (string $secretary, int $id): string => self::meeting($secretary, $id)['state'], array_keys($meetings), $meetings));
	}
}
