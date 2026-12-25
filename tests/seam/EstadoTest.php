<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Tests\Seam;

use PHPUnit\Framework\Attributes\Depends;

/**
 * «Estado» (APS-Conecta/ia#8, #65), with the Model and the Speech model up: both answer, never
 * named by their engine, and the setup check says so for the Model, and a
 * probe still waiting in the queue is no failed check however long it waits; a Run with nobody to
 * act as fails into «Estado», which the admins are told (APS-Conecta/ia#150); «Reintentar» puts it back in line. Its Bulletin
 * reads an empty folder, so its Edition is published without the Model.
 */
final class EstadoTest extends SeamTestCase {
	private const API = '/apps/ia/api/v1';
	private const ESTADO = self::API . '/admin/estado';
	/** Seconds the Model and the Speech model may take for their probes on the CPU, behind other Runs. */
	private const PROBE = 600;
	/** Seconds for an Edition without the Model, behind the other Runs in line. */
	private const EDITION = 900;

	private static string $admin;
	private static string $ana;
	private static string $carla;
	private static string $name;
	private static int $bulletin;

	public static function setUpBeforeClass(): void {
		self::offHoursNow();
		self::$admin = self::admin();
		self::$ana = self::person();
		self::$carla = self::person();
		$editors = self::group(self::$ana);
		$readers = self::group(self::$carla);
		self::editorGroups($editors);
		$folder = self::folder(self::$ana, 'Vacía');
		self::shareWithGroup(self::$ana, '/Vacía', $readers);
		self::$name = 'Boletín sin nadie ' . bin2hex(random_bytes(3));
		$created = self::ocs(self::$ana, 'POST', self::API . '/bulletins', [
			'name' => self::$name,
			'editorGroup' => $editors,
			'sources' => [['type' => 'folder', 'id' => (string)$folder]],
			'readers' => [$readers],
			'schedule' => ['kind' => 'daily'],
		]);
		self::assertSame(201, $created['status'], json_encode($created['data']));
		self::$bulletin = $created['data']['bulletin']['id'];
		// Its only Editor leaves before any tick: no one of the Editor group can open its Source.
		self::occ('user:disable', self::$ana);
	}

	public function testTheModelAndTheSpeechModelAnswerAndTheSetupCheckSaysSo(): void {
		$until = time() + self::PROBE;
		do {
			self::tick();
			$estado = self::estado(self::$admin);
			if ($estado['model']['state'] === 'up' && $estado['speech']['state'] === 'up') {
				break;
			}
			sleep(10);
		} while (time() < $until);
		foreach (['model', 'speech'] as $part) {
			self::assertSame('up', $estado[$part]['state'], "the $part probe was answered");
			self::assertTrue($estado[$part]['provider']);
			self::assertFalse($estado[$part]['alerted']);
			self::assertNotNull($estado[$part]['answered']);
		}
		self::assertSame('success', self::setupCheck());
		self::assertSame([], self::probes(), 'a probe taken is gone from TaskProcessing');
		self::assertSame([], self::speechProbes(), 'a probe taken is gone from TaskProcessing');
		// The connector's speech model id, as the Makefile's SETTINGS give it: «Estado» never names the engine.
		self::assertStringNotContainsStringIgnoringCase('parakeet', (string)json_encode($estado));
	}

	#[Depends('testTheModelAndTheSpeechModelAnswerAndTheSetupCheckSaysSo')]
	public function testAProbeStillWaitingInTheQueueIsNoFailedCheck(): void {
		// Half an hour on, a probe goes out; on the real clock the instance's worker leaves it waiting.
		self::tick(31);
		self::assertSame(['STATUS_SCHEDULED'], array_column(self::probes(), 'status'));
		self::tick(55);
		self::assertSame('up', self::estado(self::$admin)['model']['state'], '24 minutes in the queue is no failed check');
		self::assertSame(['STATUS_SCHEDULED'], array_column(self::probes(), 'status'), 'nor is it cancelled');
		// Its turn comes: answered, and taken on the next tick.
		self::work(55);
		self::tick();
		self::assertSame('up', self::estado(self::$admin)['model']['state']);
		self::assertSame([], self::probes());
	}

	public function testARunWithNobodyToActAsFailsIntoEstadoAndTheAdminsAreTold(): int {
		$until = time() + self::EDITION;
		do {
			self::tick();
			$failed = self::ours(self::estado(self::$admin)['failed']);
			if ($failed !== null) {
				break;
			}
			sleep(5);
		} while (time() < $until);
		self::assertNotNull($failed, 'its Run failed into «Estado»');
		self::assertSame('edition', $failed['kind']);
		self::assertSame('Nadie del grupo editor puede abrir todas las fuentes del boletín.', $failed['error']);
		self::assertNotNull($failed['date']);
		self::tick();
		self::occ('user:enable', self::$ana);
		self::assertCount(1, self::notified(self::$admin, 'No se pudo escribir la edición de ' . self::$name), 'the admins are told once');
		foreach ([self::$ana, self::$carla] as $person) {
			self::assertSame([], self::notified($person, ''), 'neither its disabled Editor nor its Reader is');
		}
		return $failed['id'];
	}

	#[Depends('testARunWithNobodyToActAsFailsIntoEstadoAndTheAdminsAreTold')]
	public function testReintentarPutsItBackInLineAndItIsPublished(int $run): void {
		$answer = self::ocs(self::$admin, 'POST', self::API . "/admin/runs/$run/retry");
		self::assertSame(200, $answer['status'], json_encode($answer['data']));
		self::assertNull(self::ours($answer['data']['failed']), 'it left the failures');
		self::assertGreaterThanOrEqual(1, $answer['data']['waiting']['edition'], 'it is in line');
		self::assertCount(1, self::published(self::$carla, self::$bulletin, 1, self::EDITION));
		$status = self::estado(self::$admin);
		self::assertSame(self::$name, $status['lastDone']['name'] ?? null, 'the last Run that ended well');
		self::assertSame(422, self::ocs(self::$admin, 'POST', self::API . "/admin/runs/$run/retry")['status'], 'only a failed Run is retried');
		self::assertSame(404, self::ocs(self::$admin, 'POST', self::API . '/admin/runs/' . PHP_INT_MAX . '/retry')['status']);
	}

	public function testOnlyAdminsAndTheDelegatedGroupSeeEstadoAndItsMenuEntry(): void {
		$someone = self::person();
		self::assertSame(403, self::ocs($someone, 'GET', self::ESTADO)['status']);
		self::assertSame(403, self::ocs($someone, 'POST', self::API . '/admin/runs/1/retry')['status']);
		self::assertFalse(self::ocs($someone, 'GET', self::API . '/me')['data']['admin']);
		self::assertTrue(self::ocs(self::$admin, 'GET', self::API . '/me')['data']['admin']);
		$head = self::person();
		$delegated = self::group($head);
		self::asDelegatedAdmin($delegated, static function () use ($head): void {
			self::assertSame(200, self::ocs($head, 'GET', self::ESTADO)['status']);
			self::assertTrue(self::ocs($head, 'GET', self::API . '/me')['data']['admin']);
		});
	}

	public function testAModelWhoseLastAnswerIsLaterThanNowIsProbedAtOnce(): void {
		// The probe goes out at minute 120 of this class's moved clock, and its answer is taken at 121.
		self::later(120);
		self::later(121);
		// A clock gone back an hour.
		self::tick(60);
		self::assertCount(1, self::probes(), 'a probe goes out at once');
		self::later(60);
		self::tick(60);
	}

	/**
	 * @param list<array<string, mixed>> $runs
	 * @return array<string, mixed>|null this class's Bulletin's Run among them
	 */
	private static function ours(array $runs): ?array {
		foreach ($runs as $run) {
			if ($run['kind'] === 'edition' && $run['name'] === self::$name) {
				return $run;
			}
		}
		return null;
	}
}
