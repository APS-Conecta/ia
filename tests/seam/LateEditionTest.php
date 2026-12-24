<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Tests\Seam;

/**
 * Late Editions (APS-Conecta/ia#13): an Edition that its Off hours couldn't finish waits, shows its
 * Editors step i of n, turns «atrasada» once its date is past, telling them once, and continues
 * the next night from its last finished step, as the one Edition: none opens meanwhile, nor the
 * same night it is published. A Source gone since it was set up is told to the Editors, once.
 *
 * Its date passes by moving the server's timezone from Pago Pago's (UTC−11) to Kiritimati's
 * (UTC+14), whose date is always later.
 */
final class LateEditionTest extends SeamTestCase {
	private const API = '/apps/ia/api/v1';
	/** Seconds the Model may take for one short step on the CPU, behind other Runs. */
	private const STEP = 600;

	private static string $ana;
	private static string $carla;
	private static int $bulletin;
	private static string $editors;
	private static string $readers;

	public static function setUpBeforeClass(): void {
		self::timezone('Pacific/Pago_Pago');
		self::offHoursNow();
		self::$ana = self::person();
		self::$carla = self::person();
		$editors = self::$editors = self::group(self::$ana);
		$readers = self::$readers = self::group(self::$carla);
		self::editorGroups($editors);
		$folder = self::folder(self::$ana, 'Normas');
		self::upload(self::$ana, 'Normas/uno.txt', "Norma de higiene de manos: el lavado clínico dura 40 a 60 segundos.\n");
		self::upload(self::$ana, 'Normas/dos.txt', "Norma de aislamiento: la pechera se cambia entre pacientes.\n");
		$gone = self::upload(self::$ana, 'retirada.txt', "Norma retirada.\n");
		self::shareWithGroup(self::$ana, '/Normas', $readers);
		$created = self::ocs(self::$ana, 'POST', self::API . '/bulletins', [
			'name' => 'Boletín de normas',
			'editorGroup' => $editors,
			'sources' => [['type' => 'folder', 'id' => (string)$folder], ['type' => 'file', 'id' => (string)$gone]],
			'readers' => [$readers],
			'schedule' => ['kind' => 'daily'],
		]);
		self::assertSame(201, $created['status'], json_encode($created['data']));
		self::$bulletin = $created['data']['bulletin']['id'];
		self::remove(self::$ana, 'retirada.txt');
	}

	/** @return array{date: string, step: int} the Edition's date, and the step it waits at */
	public function testAnEditionItsOffHoursCannotFinishWaitsAndShowsItsStep(): array {
		// Off hours from half an hour on: a tick in them asks its first step, and TaskProcessing's
		// worker, on the real clock before they start, takes the answer and asks nothing more.
		$now = self::now();
		self::offHoursWindow($now->modify('+30 minutes')->format('H:i'), $now->modify('+3 hours')->format('H:i'));
		self::tick(31);
		$until = time() + self::STEP;
		do {
			self::work(0);
		} while (self::tasks() !== [] && time() < $until);
		$writing = self::writing();
		self::assertSame([2, 3, false], [$writing['step'] ?? null, $writing['steps'] ?? null, $writing['late'] ?? null], 'its first step done, of two Readings and a Resumen');
		self::assertSame([], self::tasks());
		self::assertSame([], self::editions(self::$carla, self::$bulletin), 'nothing shows while it is written');
		self::assertCount(1, self::notified(self::$ana, 'Una fuente de Boletín de normas ya no está'), 'its Editors are told a Source is gone');
		self::assertSame([], self::notified(self::$carla, 'Una fuente'), 'its Readers are not');
		return ['date' => $writing['date'], 'step' => $writing['step']];
	}

	/**
	 * @depends testAnEditionItsOffHoursCannotFinishWaitsAndShowsItsStep
	 * @param array{date: string, step: int} $waiting
	 */
	public function testOnceItsDateIsPastItIsLateAndItsEditorsAreToldOnce(array $waiting): void {
		self::timezone('Pacific/Kiritimati');
		self::offHoursLater();
		self::tick();
		self::tick();
		$writing = self::writing();
		self::assertSame([$waiting['date'], $waiting['step'], true], [$writing['date'], $writing['step'], $writing['late']]);
		self::assertCount(1, self::notified(self::$ana, 'Edición atrasada'), 'told once, however many ticks');
	}

	/**
	 * @depends testAnEditionItsOffHoursCannotFinishWaitsAndShowsItsStep
	 * @param array{date: string, step: int} $waiting
	 */
	public function testTheNextOffHoursFinishItAsTheOneEdition(array $waiting): void {
		$date = $waiting['date'];
		self::offHoursNow();
		$editions = self::published(self::$carla, self::$bulletin, 1, 3 * self::STEP);
		foreach (range(1, 3) as $tick) {
			sleep(5);
			self::tick();
		}
		$editions = self::editions(self::$carla, self::$bulletin);
		self::assertSame([['date' => $date, 'late' => true]], array_map(static fn (array $edition): array => ['date' => $edition['date'], 'late' => $edition['late']], $editions),
			'the late one, published; none opened for the new date, that night either');
		self::assertNull(self::writing());
		self::assertTrue(self::ocs(self::$carla, 'GET', self::API . '/editions/' . $editions[0]['id'])['data']['edition']['late']);
		self::assertCount(1, self::notified(self::$ana, 'Una fuente de Boletín de normas ya no está'), 'the gone Source is told once');
	}

	/**
	 * A Run that fails (APS-Conecta/ia#150): no Editor can open the Source any more, so it fails
	 * without the Model, as does its retry. Its Bulletin reads an empty folder, so a good Edition
	 * needs no Model either.
	 */
	public function testAFailedRunTellsEditorsAndAdminsAndTheWidgetSaysItIsLate(): void {
		self::timezone('Pacific/Pago_Pago');
		self::offHoursNow();
		$admin = self::admin();
		$both = self::admin();
		self::occ('group:adduser', self::$editors, $both);
		$folder = self::folder(self::$carla, 'Avisos');
		$share = self::shareWithGroup(self::$carla, '/Avisos', self::$editors);
		$name = 'Boletín fallido ' . bin2hex(random_bytes(3));
		$created = self::ocs(self::$ana, 'POST', self::API . '/bulletins', [
			'name' => $name,
			'editorGroup' => self::$editors,
			'sources' => [['type' => 'folder', 'id' => (string)$folder]],
			'readers' => [self::$readers],
			'schedule' => ['kind' => 'daily'],
		]);
		self::assertSame(201, $created['status'], json_encode($created['data']));
		$bulletin = $created['data']['bulletin']['id'];
		self::published(self::$carla, $bulletin, 1, self::STEP);
		$subtitle = static fn (): string => array_column(self::widgetItems(self::$carla), 'subtitle', 'title')[$name];
		self::assertStringStartsWith('Escrito por IA · ', $subtitle());

		self::assertSame(200, self::ocs(self::$carla, 'DELETE', '/apps/files_sharing/api/v1/shares/' . $share)['status']);
		self::timezone('Pacific/Kiritimati');
		self::offHoursNow();
		self::tick();
		self::tick();
		self::tick();
		$told = 'No se pudo escribir la edición de ' . $name . ': Nadie del grupo editor puede abrir todas las fuentes del boletín.';
		foreach ([self::$ana => '#boletines/' . $bulletin, $admin => '/settings/admin/ia', $both => '#boletines/' . $bulletin] as $person => $link) {
			$notifications = self::notified($person, 'No se pudo escribir la edición de ' . $name);
			self::assertSame([$told], array_column($notifications, 'subject'), 'told once, however many ticks');
			self::assertStringEndsWith($link, $notifications[0]['link']);
		}
		self::assertSame([], self::notified(self::$carla, 'No se pudo escribir'), 'its Readers are not');
		self::assertCount(1, self::editions(self::$carla, $bulletin), 'the last Edition stays published');
		self::assertStringStartsWith('Edición atrasada · Escrito por IA · ', $subtitle());

		$run = array_column(self::estado($admin)['failed'], 'id', 'name')[$name];
		$retry = static fn (): array => self::ocs($admin, 'POST', self::API . "/admin/runs/$run/retry");
		self::assertSame(200, $retry()['status']);
		self::tick();
		self::tick();
		self::assertCount(2, self::notified(self::$ana, 'No se pudo escribir la edición de ' . $name), 'a retry that fails is told too');

		self::shareWithGroup(self::$carla, '/Avisos', self::$editors);
		self::assertSame(200, $retry()['status']);
		self::published(self::$carla, $bulletin, 2, self::STEP);
		self::assertStringStartsWith('Escrito por IA · ', $subtitle(), 'the next good Edition clears the mark');
	}

	/** @return array<string, mixed>|null the Edition being written, as the Bulletin's Editor sees it */
	private static function writing(): ?array {
		return self::ocs(self::$ana, 'GET', self::API . '/bulletins/' . self::$bulletin)['data']['bulletin']['writing'];
	}
}
