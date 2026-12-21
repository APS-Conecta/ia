<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Tests\Seam;

use PHPUnit\Framework\Attributes\Group;

/**
 * Forgotten Interrumpida Meetings (APS-Conecta/ia#66): «Estado» lists them without their content,
 * an admin ends one («Terminar y escribir el acta») or deletes it («Borrar grabación»), its
 * Secretario de actas is reminded once at the first tick after Off hours end following the cut,
 * and 7 days after the cut it ends by itself and its Acta is written, then kept a day.
 *
 * Its own phase, the last of test-seam-phases (Makefile): its run engine's ticks run a week ahead,
 * when every Meeting left open on the instance ends.
 */
#[Group('forgotten')]
final class ForgottenMeetingTest extends SeamTestCase {
	/** Calls a minute one admin may make to each admin write route (ApiController::WRITE_LIMIT). */
	private const WRITES = 30;
	private const ADMIN_MEETINGS = '/apps/ia/api/v1/admin/meetings/';
	private const REMINDED = 'Tu reunión quedó interrumpida';

	public function testEstadoListsEachInterrumpidaMeetingWithoutItsContentAndAnAdminEndsOrDeletesIt(): void {
		$admin = self::admin();
		[$first, $toEnd] = self::interrupted(false);
		$name = 'Secretaria Olmué ' . bin2hex(random_bytes(3));
		[$secretary, $toErase] = self::freshMeeting($name);
		// A Piece the browser still holds would lie between these two: the Recording reaches 6 s.
		self::assertSame(201, self::putPiece($secretary, $toErase, 0, 0, 1_000, self::noAudio())['status']);
		self::assertSame(201, self::putPiece($secretary, $toErase, 1, 5_000, 1_000, self::noAudio())['status']);
		self::tickIn(intdiv(self::SILENT, 60) + 1);
		$cut = self::meeting($secretary, $toErase)['startedAt'];
		$end = self::offHoursFrom($cut - 3600, $cut + 600);
		self::tickAt($end);
		self::assertCount(1, self::notifiedOf($secretary, self::REMINDED, $toErase), 'reminded before «Borrar grabación»');
		[$other, $recording] = self::freshMeeting();

		$listed = self::listed($admin);
		self::assertSame(
			['id' => $toErase, 'secretary' => $name, 'title' => 'Reunión de sector', 'cutAt' => $cut, 'recorded' => 6_000, 'endsBy' => $cut + self::FORGOTTEN],
			$listed[$toErase] ?? null,
			'its Secretario de actas by display name, its title and times, and nothing of what was recorded',
		);
		self::assertSame(0, $listed[$toEnd]['recorded'] ?? null, 'a Meeting with no Piece');
		self::assertArrayNotHasKey($recording, $listed, 'a recording Meeting');
		self::assertLessThan(array_search($toErase, array_keys($listed), true), array_search($toEnd, array_keys($listed), true), 'the one cut longest ago first');

		self::assertSame(403, self::ocs($secretary, 'POST', self::ADMIN_MEETINGS . "$toErase/end")['status'], 'a Secretario is no admin');
		self::assertSame(403, self::ocs($secretary, 'DELETE', self::ADMIN_MEETINGS . $toErase)['status']);
		self::assertSame(404, self::ocs($admin, 'POST', self::ADMIN_MEETINGS . PHP_INT_MAX . '/end')['status']);
		self::assertSame(404, self::ocs($admin, 'DELETE', self::ADMIN_MEETINGS . PHP_INT_MAX)['status']);
		self::assertSame(422, self::ocs($admin, 'POST', self::ADMIN_MEETINGS . "$recording/end")['status'], 'a recording Meeting');
		self::assertSame(422, self::ocs($admin, 'DELETE', self::ADMIN_MEETINGS . $recording)['status']);
		self::assertSame('recording', self::meeting($other, $recording)['state'], 'a refused action moved the Meeting');

		$ended = self::ocs($admin, 'POST', self::ADMIN_MEETINGS . "$toEnd/end");
		self::assertSame(200, $ended['status'], json_encode($ended['data']));
		self::assertNotContains($toEnd, array_column($ended['data']['interrupted'], 'id'), '«Estado» as it is now');
		$written = self::meeting($first, $toEnd);
		// With no Piece, the Acta is saved at once, without the Model, in the Destination named «Actas» itself (ActaTest).
		self::assertSame(['ready', 'Actas', $written['startedAt']], [$written['state'], $written['acta']['folder'] ?? null, $written['endedAt']], 'ended at its last sign of life');

		$erased = self::ocs($admin, 'DELETE', self::ADMIN_MEETINGS . $toErase);
		self::assertSame(200, $erased['status'], json_encode($erased['data']));
		self::assertNotContains($toErase, array_column($erased['data']['interrupted'], 'id'));
		self::assertSame(404, self::ocs($secretary, 'GET', "/apps/ia/api/v1/meetings/$toErase")['status'], 'the Meeting is gone');
		self::assertSame([], self::ocs($secretary, 'GET', '/apps/ia/api/v1/meetings')['data']['meetings']);
		self::assertDirectoryDoesNotExist(self::recordings() . "/$toErase", 'its Recording and Transcript');
		self::assertSame(404, self::ocs($admin, 'DELETE', self::ADMIN_MEETINGS . $toErase)['status'], 'a second «Borrar grabación»');
		self::assertSame([], self::notifiedOf($secretary, self::REMINDED, $toErase), 'its reminder is dismissed');
	}

	public function testEachAdminActionOnAnInterrumpidaMeetingTakes30CallsAMinuteFromOneAdmin(): void {
		foreach (['POST' => '/end', 'DELETE' => ''] as $method => $action) {
			// A fresh admin each: the limit counts each admin's calls to each route.
			$admin = self::admin();
			$answers = array_map(static fn (): int => self::ocs($admin, $method, self::ADMIN_MEETINGS . PHP_INT_MAX . $action)['status'], range(1, self::WRITES + 1));
			self::assertSame([...array_fill(0, self::WRITES, 404), 429], $answers, "$method: the 30th call answered, the 31st refused");
		}
	}

	public function testItsSecretarioIsRemindedOnceAtTheFirstTickAfterOffHoursEndFollowingTheCut(): void {
		[$secretary, $meeting] = self::freshMeeting();
		$cut = self::meeting($secretary, $meeting)['startedAt'];

		self::offHoursFrom($cut - 3 * 3600, $cut - 2 * 3600);
		self::tickAt($cut + self::SILENT + 60);
		self::assertSame('interrupted', self::meeting($secretary, $meeting)['state']);
		self::assertSame([], self::notifiedOf($secretary, self::REMINDED, $meeting), 'Off hours that ended before the cut');

		$end = self::offHoursFrom($cut - 3600, $cut + 600);
		// A minute before: a moved clock runs on while the tick works.
		self::tickAt($end - 60);
		self::assertSame([], self::notifiedOf($secretary, self::REMINDED, $meeting), 'Off hours that hold the cut, a minute before their end');
		self::tickAt($end);
		$told = self::notifiedOf($secretary, self::REMINDED, $meeting);
		self::assertSame(['Tu reunión quedó interrumpida: Reunión de sector'], array_column($told, 'subject'), 'at their end');
		self::assertStringEndsWith("#escriba/$meeting", $told[0]['link']);
		self::tickAt($end + 60);
		self::assertCount(1, self::notifiedOf($secretary, self::REMINDED, $meeting), 'once');

		// «Continuar grabación» cuts it anew: Off hours that start after the new cut remind it again at their end.
		$continued = time();
		$end = self::offHoursFrom($continued + 600, $continued + 1200);
		self::assertSame(200, self::continueMeeting($secretary, $meeting)['status']);
		self::tickAt(time() + self::SILENT + 60);
		$again = self::meeting($secretary, $meeting);
		self::assertSame('interrupted', $again['state']);
		self::assertGreaterThanOrEqual($continued + self::FORGOTTEN, $again['endsBy'], 'cut at «Continuar grabación»');
		self::tickAt($end - 540);
		self::assertCount(1, self::notifiedOf($secretary, self::REMINDED, $meeting), 'in Off hours that started after the new cut');
		// The reminder waits while «Escriba Virtual» is off, and while no provider takes the Speech model's tasks.
		self::escribaOff(static fn () => self::tickAt($end));
		self::assertCount(1, self::notifiedOf($secretary, self::REMINDED, $meeting), '«Escriba Virtual» off, at their end');
		self::withoutSpeech(static fn () => self::tickAt($end + 60));
		self::assertCount(1, self::notifiedOf($secretary, self::REMINDED, $meeting), 'no provider for the Speech model, after their end');
		self::tickAt($end + 120);
		self::assertCount(2, self::notifiedOf($secretary, self::REMINDED, $meeting), 'the first tick after their end that «Escriba Virtual» shows to its Secretario');
	}

	public function testAnInterrumpidaMeetingNobodyActsOnFor7DaysEndsByItselfAndItsActaIsWrittenThenKeptADay(): void {
		// Last in its class: these ticks run a week ahead, when every Meeting left open ends.
		[$secretary, $meeting] = self::freshMeeting();
		self::assertSame(200, self::muteMeeting($secretary, $meeting, 0)['status']);
		self::tickIn(intdiv(self::SILENT, 60) + 1);
		self::assertSame('interrupted', self::meeting($secretary, $meeting)['state']);
		$cut = self::meeting($secretary, $meeting)['startedAt'];

		// A minute before: a moved clock runs on while the tick works.
		self::tickAt($cut + self::FORGOTTEN - 60);
		self::assertSame('interrupted', self::meeting($secretary, $meeting)['state'], 'a minute before 7 days');
		self::tickAt($cut + self::FORGOTTEN);
		$ended = self::meeting($secretary, $meeting);
		// With no Piece, the Acta is saved at once, without the Model, in the Destination named «Actas» itself (ActaTest).
		self::assertSame(['ready', 'Actas', $cut, null], [$ended['state'], $ended['acta']['folder'] ?? null, $ended['endedAt'], $ended['endsBy']], 'at 7 days, ended at its cut');
		self::assertGreaterThanOrEqual($cut + self::FORGOTTEN, $ended['readyAt'], 'saved at the tick');
		self::assertLessThan($cut + self::FORGOTTEN + 60, $ended['readyAt']);
		self::assertSame([['offset' => 0, 'duration' => 0, 'mark' => '(silenciado menos de 1 min)']], $ended['muted'], 'a muted stretch open at the cut ends at its last heartbeat');

		self::retentionAt($ended['readyAt'] + self::KEEP - 60);
		self::assertSame('ready', self::meeting($secretary, $meeting)['state'], 'the 1-day rule, a minute before');
		self::retentionAt($ended['readyAt'] + self::KEEP);
		$finalized = self::meeting($secretary, $meeting);
		self::assertSame(['finalizada', 'retention'], [$finalized['state'], $finalized['finalizedBy']], 'the 1-day rule');
	}

	/** @return array<int, array<string, mixed>> the Interrumpida Meetings «Estado» lists to the admin $admin, by id, in its order */
	private static function listed(string $admin): array {
		$interrupted = self::estado($admin)['interrupted'];
		return array_combine(array_column($interrupted, 'id'), $interrupted);
	}

	/**
	 * Sets Off hours to the window from the Unix time $start to $end, to the minute, in the server's
	 * timezone, and answers when it ends, as a Unix time.
	 */
	private static function offHoursFrom(int $start, int $end): int {
		$zone = self::now()->getTimezone();
		$local = static fn (int $time): string => (new \DateTimeImmutable("@$time"))->setTimezone($zone)->format('H:i');
		self::offHoursWindow($local($start), $local($end));
		return intdiv($end, 60) * 60;
	}
}
