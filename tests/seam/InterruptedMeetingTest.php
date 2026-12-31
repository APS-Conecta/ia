<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Tests\Seam;

/**
 * Interrumpida Meetings (APS-Conecta/ia#62): the recording page sends a heartbeat, a Meeting whose
 * page stays silent for 2 minutes becomes Interrumpida at the run engine's next tick and keeps its
 * Pieces, «Continuar grabación» records on into it, and «Terminar y escribir el acta» ends it. So does one whose
 * Secretario no longer uses «IA» (APS-Conecta/ia#312), at the next tick. Only
 * the Acta written from a Piece waits for the Speech model; elsewhere a Piece only has to be there,
 * whatever its state.
 */
final class InterruptedMeetingTest extends SeamTestCase {
	/** Seconds the Acta of an ended Meeting takes to be written once its last Piece is settled (ActaTest). */
	private const WAIT = 1500;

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
		$kept = self::meeting($silent, $quiet);
		self::assertSame(['interrupted', [0], null], [$kept['state'], array_column($kept['pieces'], 'sequence'), $kept['endedAt']]);
		// Its page never sent a heartbeat: it was cut when it started, and ends by itself 7 days later.
		self::assertSame($kept['startedAt'] + self::FORGOTTEN, $kept['endsBy']);
		self::assertNull(self::meeting($beating, $beatingMeeting)['endsBy'], 'a recording Meeting ends by itself never');
		self::assertFileExists(self::recordings() . "/$quiet/0.wav");
		$listed = self::ocs($silent, 'GET', '/apps/ia/api/v1/meetings')['data']['meetings'];
		self::assertSame([['interrupted', $kept['endsBy']]], array_map(static fn (array $item): array => [$item['state'], $item['endsBy']], $listed), 'the home list');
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
		[$secretary, $meeting] = self::interrupted(true);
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
		[$secretary, $meeting] = self::interrupted(false);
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
		[$secretary, $meeting, $lastSignOfLife] = self::interrupted(false);
		$asked = self::secondAfter($lastSignOfLife);
		self::assertSame(404, self::endMeeting(self::person(), $meeting)['status']);

		$ended = self::endMeeting($secretary, $meeting);
		self::assertSame(200, $ended['status'], json_encode($ended['data']));
		// With no Piece, the Acta is saved at once, without the Model, in the Destination named «Actas» itself (ActaTest).
		self::assertSame(['ready', 'Actas'], [$ended['data']['meeting']['state'], $ended['data']['meeting']['acta']['folder'] ?? null]);
		// It ended when its page last answered, before the tick that found it silent: not when it was ended.
		self::assertSame($lastSignOfLife, $ended['data']['meeting']['endedAt']);
		self::assertLessThan($asked, $ended['data']['meeting']['endedAt']);

		self::assertSame(422, self::endMeeting($secretary, $meeting)['status'], 'a second end');
		self::assertSame(422, self::continueMeeting($secretary, $meeting)['status'], '«Continuar grabación» once ended');

		[$secretary, $meeting] = self::freshMeeting();
		// The Piece 0's text can't be stored until the folder in the way goes, so it stays being transcribed.
		self::textInTheWay($meeting, 0, true);
		self::assertSame(201, self::putPiece($secretary, $meeting, 0, 0, 7_080, (string)file_get_contents(__DIR__ . '/fixtures/pregunta-chilena.wav'))['status']);
		self::tickIn(intdiv(self::SILENT, 60) + 1);
		$interrupted = self::meeting($secretary, $meeting);
		self::assertSame('interrupted', $interrupted['state']);
		$asked = self::secondAfter($interrupted['startedAt']);
		$ended = self::endMeeting($secretary, $meeting);
		self::assertSame(200, $ended['status'], json_encode($ended['data']));
		self::assertSame('transcribing', $ended['data']['meeting']['state'], 'a Meeting whose Piece is being transcribed, its Pieces: ' . json_encode(array_column($ended['data']['meeting']['pieces'] ?? [], 'state')));
		self::assertSame($interrupted['startedAt'], $ended['data']['meeting']['endedAt']);
		self::assertLessThan($asked, $ended['data']['meeting']['endedAt']);
		// The folder goes once the worker has given up the answer: until then it may lock the text's file.
		self::untakenAnswers(1);
		self::textInTheWay($meeting, 0, false);
		// Once its Piece is settled, its Acta is written from what was recorded.
		self::tick();
		[$written] = self::written($secretary, $meeting, self::WAIT);
		self::assertSame(['ready', 'Actas', [0]], [$written['state'], $written['acta']['folder'] ?? null, array_column($written['pieces'], 'sequence')]);
		self::assertSame('done', $written['pieces'][0]['state']);
		self::assertNotSame('', trim($written['pieces'][0]['text'] ?? ''), 'the Piece 0 has no text');
	}

	public function testAMeetingWhoseSecretarioLosesAccessIsInterrumpidaAtTheNextTickAndThereWhenTheyGetItBack(): void {
		[$secretary, $meeting] = self::freshMeeting();
		self::assertSame(201, self::putPiece($secretary, $meeting, 0, 0, 1_000, self::noAudio())['status']);
		[$other, $otherMeeting] = self::freshMeeting();
		$users = self::group($secretary, $other);
		self::occ('config:app:set', 'ia', 'ia_groups', '--type=array', '--value=' . json_encode([$users]));
		try {
			$from = time();
			self::assertSame([200, 200], [self::heartbeat($secretary, $meeting)['status'], self::heartbeat($other, $otherMeeting)['status']]);
			self::occ('group:removeuser', $users, $secretary);
			// The web server keeps app config in APCu for 3 s: until then the list is not there for it.
			self::until(static fn (): bool => self::heartbeat($secretary, $meeting)['status'] === 403, '«IA» is closed to them');
			$to = time();
			self::tickIn(1);
			self::assertSame('recording', self::meeting($other, $otherMeeting)['state'], 'a Meeting of someone who still uses «IA», as silent as theirs');

			self::occ('group:adduser', $users, $secretary);
			$kept = self::meeting($secretary, $meeting);
			self::assertSame(['interrupted', [0], null], [$kept['state'], array_column($kept['pieces'], 'sequence'), $kept['endedAt']]);
			self::assertFileExists(self::recordings() . "/$meeting/0.wav");
			// It was cut when its page last answered, and ends by itself 7 days later, as any Interrumpida one.
			self::assertGreaterThanOrEqual($from + self::FORGOTTEN, $kept['endsBy']);
			self::assertLessThanOrEqual($to + self::FORGOTTEN, $kept['endsBy']);
			self::assertSame([200, 'recording'], self::stateAfter(self::continueMeeting($secretary, $meeting)));
		} finally {
			self::occ('config:app:delete', 'ia', 'ia_groups');
			$outside = self::person();
			self::until(static fn (): bool => self::ocs($outside, 'GET', '/apps/ia/api/v1/me')['status'] === 200, '«IA» is open to everybody');
		}
	}

	/**
	 * Polls the clock until it has left the second $time, so that an end asked from then on cannot
	 * share its second with $time, and answers the second it is in.
	 */
	private static function secondAfter(int $time): int {
		while (time() <= $time) {
			usleep(10_000);
		}
		return time();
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
