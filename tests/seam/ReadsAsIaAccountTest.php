<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Tests\Seam;

/**
 * A Bulletin marked to read as the IA account (APS-Conecta/ia#147, ADR 0007): an Editor sets the
 * flag through the OCS API and a later change that sends none keeps it, and its Run reads its
 * Sources as that account — only what «Todo el personal» opens. A Source the account cannot open
 * fails the Run, naming it; a Bulletin without the flag keeps running as the first member of its
 * Editor group who can open every Source.
 */
final class ReadsAsIaAccountTest extends SeamTestCase {
	private const API = '/apps/ia/api/v1/bulletins';
	/** Seconds the marked Bulletin's Edition may take: one Reading and the Resumen, behind the other Runs. */
	private const WRITING = 900;
	/** The error a marked Bulletin's Run fails with over «Reservado» while an Editor of its group still names the Source. */
	private const RESERVED_REFUSAL = 'La cuenta «IA» no puede abrir la fuente «Reservado».';

	private static string $admin;
	private static string $ana;
	private static string $carla;
	/** @var array<string, mixed> the marked Bulletin's body, as it was made */
	private static array $markedBody = [];
	private static int $marked = 0;
	private static string $twinName = '';
	private static string $refusalName = '';
	/** The «Reservado» folder, a Source only its Editors can open. */
	private static int $reserved = 0;
	/** The Editor group's share of «Protocolos», whose loss leaves the folder to «Todo el personal» alone. */
	private static int $openShare = 0;
	/** The Editor group's share of «Reservado», whose loss leaves no Editor able to open it. */
	private static int $reservedShare = 0;
	private static string $sentinel = '';

	public static function setUpBeforeClass(): void {
		self::offHoursNow();
		self::$admin = self::admin();
		// Ana is the Editor group's only member; Carla, a Reader, owns every folder, so no Editor
		// opens one except through a share this class takes away.
		self::$ana = self::person();
		self::$carla = self::person();
		$editors = self::group(self::$ana);
		$readers = self::group(self::$carla);
		self::editorGroups($editors);
		// The install made the IA account in no group, on a Nextcloud without the suite: it goes
		// into «Todo el personal», as the suite keeps it.
		self::assertNotNull(self::accountInfo(self::IA_ACCOUNT), 'the install made no IA account');
		self::occ('group:add', self::STAFF);
		self::occ('group:adduser', self::STAFF, self::IA_ACCOUNT);

		self::$sentinel = 'centinela-' . bin2hex(random_bytes(4));
		$open = self::folder(self::$carla, 'Protocolos');
		self::upload(self::$carla, 'Protocolos/instructivo.txt', "Instructivo de manejo de residuos del establecimiento.\n"
			. 'Los contenedores van por color, uno a la vez (' . self::$sentinel . "): gris, negro y rojo.\n");
		self::$reserved = self::folder(self::$carla, 'Reservado');
		foreach ([$readers, self::STAFF] as $group) {
			self::shareWithGroup(self::$carla, '/Protocolos', $group);
		}
		self::$openShare = self::shareWithGroup(self::$carla, '/Protocolos', $editors);
		self::$reservedShare = self::shareWithGroup(self::$carla, '/Reservado', $editors);

		self::$markedBody = self::body($editors, $readers, $open, true);
		self::$marked = self::made(self::$ana, self::$markedBody);
		$twin = self::body($editors, $readers, $open, null);
		self::made(self::$ana, $twin);
		self::$twinName = $twin['name'];
		$refusal = self::body($editors, $readers, self::$reserved, true);
		self::made(self::$ana, $refusal);
		self::$refusalName = $refusal['name'];
	}

	public static function tearDownAfterClass(): void {
		// What the class changed by hand goes back, so later classes meet the install's account.
		self::occ('group:removeuser', self::STAFF, self::IA_ACCOUNT);
		self::occ('group:delete', self::STAFF);
		parent::tearDownAfterClass();
	}

	public function testAnEditorSetsTheFlagThroughTheApiAndALaterChangeWithoutItKeepsIt(): void {
		self::assertTrue(self::ocs(self::$ana, 'GET', self::API . '/' . self::$marked)['data']['bulletin']['readsAsIa'] ?? null, 'the Bulletin is made with the flag on');
		self::assertTrue(self::ocs(self::$carla, 'GET', self::API . '/' . self::$marked)['data']['bulletin']['readsAsIa'] ?? null, 'a Reader\'s view carries it too');

		$without = self::$markedBody;
		unset($without['readsAsIa']);
		$kept = self::ocs(self::$ana, 'PUT', self::API . '/' . self::$marked, $without);
		self::assertSame(200, $kept['status'], json_encode($kept['data']));
		self::assertTrue($kept['data']['bulletin']['readsAsIa'] ?? null, 'a change that sends no flag keeps it on');

		$off = self::ocs(self::$ana, 'PUT', self::API . '/' . self::$marked, ['readsAsIa' => false] + $without);
		self::assertSame(200, $off['status'], json_encode($off['data']));
		self::assertFalse($off['data']['bulletin']['readsAsIa'] ?? null, 'an Editor turns the flag off');

		$on = self::ocs(self::$ana, 'PUT', self::API . '/' . self::$marked, ['readsAsIa' => true] + $without);
		self::assertSame(200, $on['status'], json_encode($on['data']));
		self::assertTrue($on['data']['bulletin']['readsAsIa'] ?? null, 'an Editor turns the flag back on');
	}

	/** @depends testAnEditorSetsTheFlagThroughTheApiAndALaterChangeWithoutItKeepsIt */
	public function testAMarkedBulletinReadsAFolderItsEditorGroupCanNoLongerOpen(): void {
		// The Editor group loses its share of the folder: no Editor can open it, so an unmarked
		// Bulletin on it has no actor, and a marked one still reads it as the IA account.
		self::assertSame(200, self::ocs(self::$carla, 'DELETE', '/apps/files_sharing/api/v1/shares/' . self::$openShare)['status']);
		$twin = self::failedRun(self::$twinName, static fn (): bool => true);
		self::assertNotNull($twin, 'the twin\'s Run failed into «Estado»');
		self::assertSame('Nadie del grupo editor puede abrir todas las fuentes del boletín.', $twin['error']);

		$edition = self::edition(self::$carla, self::published(self::$carla, self::$marked, 1, self::WRITING)[0]['id']);
		$documents = $edition['changed'];
		self::assertSame(['instructivo.txt'], array_column($documents, 'name'), 'the IA account read the folder');
		self::assertSame('read', $documents[0]['status'], 'the IA account took its Reading');
		self::assertNotSame('', trim($edition['resumen']), 'the Resumen came from the Reading');
		self::assertSame([], self::logsHolding(self::$sentinel), 'the document text reached a log');
		self::tick();
		self::assertSame(['No se pudo escribir la edición de ' . self::$twinName . ': Nadie del grupo editor puede abrir todas las fuentes del boletín.'],
			array_column(self::notified(self::$ana, 'No se pudo escribir la edición de ' . self::$twinName), 'subject'), 'the Editor is told of the failure, once');
	}

	/** @depends testAMarkedBulletinReadsAFolderItsEditorGroupCanNoLongerOpen */
	public function testASourceOnlyItsEditorsCanOpenFailsItsRunNamingIt(): int {
		$refusal = self::failedRun(self::$refusalName, static fn (): bool => true);
		self::assertNotNull($refusal, 'its Run failed into «Estado»');
		self::assertSame(self::RESERVED_REFUSAL, $refusal['error'], 'the failure names the Source');
		return (int)$refusal['id'];
	}

	/** @depends testASourceOnlyItsEditorsCanOpenFailsItsRunNamingIt */
	public function testASourceNoEditorCanOpenAnyMoreFailsItsRunNamingItsId(int $run): void {
		self::assertSame(200, self::ocs(self::$carla, 'DELETE', '/apps/files_sharing/api/v1/shares/' . self::$reservedShare)['status']);
		$retry = self::ocs(self::$admin, 'POST', '/apps/ia/api/v1/admin/runs/' . $run . '/retry');
		self::assertSame(200, $retry['status'], json_encode($retry['data']));
		$refusal = self::failedRun(self::$refusalName, static fn (array $failure): bool => $failure['error'] !== self::RESERVED_REFUSAL);
		self::assertSame('La cuenta «IA» no puede abrir la fuente «' . self::$reserved . '».', $refusal['error'], 'no Editor is left to name it');
	}

	/**
	 * A Bulletin's body as the sidebar sends it, on the folder $source, with the flag when
	 * $readsAsIa is a bool and without it when it is null, as a change that leaves the flag alone.
	 *
	 * @return array<string, mixed>
	 */
	private static function body(string $editors, string $readers, int $source, ?bool $readsAsIa): array {
		$body = [
			'name' => 'Boletín ' . bin2hex(random_bytes(3)),
			'editorGroup' => $editors,
			'sources' => [['type' => 'folder', 'id' => (string)$source]],
			'readers' => [$readers],
			'schedule' => ['kind' => 'daily'],
		];
		return $readsAsIa === null ? $body : $body + ['readsAsIa' => $readsAsIa];
	}

	/** @param array<string, mixed> $body @return int the Bulletin it made, when it is accepted */
	private static function made(string $person, array $body): int {
		$created = self::ocs($person, 'POST', self::API, $body);
		self::assertSame(201, $created['status'], json_encode($created['data']));
		return (int)$created['data']['bulletin']['id'];
	}

	/** @return array<string, array<string, mixed>> «Estado»'s failed Runs, by their Bulletin's name */
	private static function failedRuns(): array {
		return array_column(self::estado(self::$admin)['failed'], null, 'name');
	}

	/**
	 * The failed Run row «Estado» holds for the Bulletin named $name, polled with the run engine's
	 * tick and 5-second sleeps to the WRITING deadline; $isTheFailure holds true for the failure
	 * this class waits for — any failure, or, over a retried Run, one whose error is not the
	 * earlier failure's. Null when the deadline passes with none.
	 *
	 * @param \Closure(array<string, mixed>): bool $isTheFailure
	 * @return array<string, mixed>|null
	 */
	private static function failedRun(string $name, \Closure $isTheFailure): ?array {
		$until = time() + self::WRITING;
		do {
			self::tick();
			$run = self::failedRuns()[$name] ?? null;
			if ($run !== null && $isTheFailure($run)) {
				return $run;
			}
			sleep(5);
		} while (time() < $until);
		return null;
	}
}
