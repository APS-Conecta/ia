<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Tests\Seam;

use PHPUnit\Framework\Attributes\Depends;

/**
 * The Recordings' disk (APS-Conecta/ia#65): «Estado» shows the space the Recordings account's home
 * takes and what is still free for it, marked as outside the backups on the page. A quota on that
 * account, set through occ as an operator would, leaves it as little free as a fuller disk would. A
 * Meeting can't start under 1 GiB free, and the admins are told once each time the free space falls
 * under 5 GiB.
 */
final class RecordingsDiskTest extends SeamTestCase {
	private const GIB = 1024 ** 3;
	/** Meetings::MIN_FREE and Health::LOW_FREE. */
	private const MIN_FREE = self::GIB;
	private const LOW_FREE = 5 * self::GIB;
	private const REFUSED = 'No hay espacio para grabar: quedan menos de 1 GB libres en el disco de las grabaciones. Pide a quien administra «IA» que libere espacio.';
	private const LOW = 'Quedan menos de 5 GB libres para las grabaciones de «Escriba Virtual»';
	/** The audio of Health's probe of the Speech model: a WAV header and a second of 16 kHz 16-bit silence. */
	private const PROBE_BYTES = 44 + 32_000;

	private static string $admin;
	private static string $secretary;
	private static int $folder;

	public static function setUpBeforeClass(): void {
		self::$admin = self::admin();
		self::$secretary = self::person();
		self::$folder = self::folder(self::$secretary, 'Actas');
		// A tick, so that the audio of Health's probe of the Speech model is in the home before its size is read.
		self::tick();
	}

	public static function tearDownAfterClass(): void {
		self::occ('user:setting', '--delete', self::ACCOUNT, 'files', 'quota');
		parent::tearDownAfterClass();
	}

	public function testEstadoShowsTheSpaceTheRecordingsTakeAndWhatIsFree(): void {
		$disk = self::health(self::$admin, 'disk');
		self::assertGreaterThanOrEqual(self::PROBE_BYTES, $disk['used'], 'the probe\'s audio is in the home');
		self::assertGreaterThan(self::LOW_FREE, $disk['free'], 'without a quota, the runner\'s disk has room for this class');
		self::quota(self::LOW_FREE);
		self::assertSame(self::LOW_FREE, self::health(self::$admin, 'disk')['free'], 'the quota less what the home takes');
	}

	#[Depends('testEstadoShowsTheSpaceTheRecordingsTakeAndWhatIsFree')]
	public function testAMeetingStartsWithOneGibibyteFreeAndIsRefusedUnderIt(): void {
		self::quota(self::MIN_FREE);
		$started = self::start();
		self::assertSame(201, $started['status'], json_encode($started['data']));
		$mine = count(self::ocs(self::$secretary, 'GET', '/apps/ia/api/v1/meetings')['data']['meetings']);
		self::quota(self::MIN_FREE - 1);
		$refused = self::start();
		self::assertSame(422, $refused['status']);
		self::assertSame(self::REFUSED, $refused['data']['message']);
		self::assertCount($mine, self::ocs(self::$secretary, 'GET', '/apps/ia/api/v1/meetings')['data']['meetings'], 'a refused start leaves no Meeting');
	}

	#[Depends('testEstadoShowsTheSpaceTheRecordingsTakeAndWhatIsFree')]
	public function testTheAdminsAreToldOnceEachTimeTheFreeSpaceFallsUnderFiveGibibytes(): void {
		self::quota(self::LOW_FREE);
		self::tick();
		self::assertSame([], self::notified(self::$admin, self::LOW), 'at 5 GiB free nobody is told');
		self::quota(self::LOW_FREE - 1);
		self::tick();
		self::assertCount(1, self::notified(self::$admin, self::LOW));
		self::tick();
		self::assertCount(1, self::notified(self::$admin, self::LOW), 'told once, however many ticks');
		self::quota(self::LOW_FREE);
		self::tick();
		self::quota(self::LOW_FREE - 1);
		self::tick();
		self::assertCount(2, self::notified(self::$admin, self::LOW), 'told again once it fell under again');
	}

	/** Sets the Recordings account's quota so that $free bytes are left for it: what its home takes, plus $free. */
	private static function quota(int $free): void {
		self::occ('user:setting', self::ACCOUNT, 'files', 'quota', (string)(self::health(self::$admin, 'disk')['used'] + $free));
	}

	/** @return array{status: int, data: mixed} the Secretario's answer to starting a Meeting */
	private static function start(): array {
		return self::startMeeting(self::$secretary, ['title' => 'Reunión de sector', 'folder' => self::$folder, 'consent' => true]);
	}
}
