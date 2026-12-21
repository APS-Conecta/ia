<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Tests\Seam;

/**
 * Destinations: shared folders for Actas, listed by folder access (APS-Conecta/ia#165). An admin adds
 * a folder; a person lists the ones whose folder they can open, records a Meeting only in one they can
 * create files in, and cannot add or remove one. Each test has its own accounts, so no route's
 * per-account limit throttles another test.
 */
final class DestinationsTest extends SeamTestCase {
	private const API = '/apps/ia/api/v1/destinations';
	private const NOT_ADMIN = 'Solo quien administra «IA» cambia los destinos.';
	private const NOT_A_DESTINATION = 'Elige un destino donde puedas guardar el acta.';

	public function testAStaffMemberListsATeamFoldersDestinationButNotDirecciones(): void {
		$director = self::admin();
		$staff = self::person();
		$equipo = self::folder($director, 'Equipo Sol');
		$direccion = self::folder($director, 'Dirección');
		self::shareWithPerson($director, '/Equipo Sol', $staff, 15);
		self::assertSame(201, self::ocs($director, 'POST', self::API, ['folder' => $equipo])['status']);
		self::assertSame(201, self::ocs($director, 'POST', self::API, ['folder' => $direccion])['status']);

		self::assertSame([['Equipo Sol', '/Equipo Sol', true]], self::shown(self::destinations($staff)), 'the staff member lists the team folder only');
		self::assertSame([['Equipo Sol', '/Equipo Sol', true], ['Dirección', '/Dirección', true]], self::shown(self::destinations($director)), 'the director lists both');
	}

	public function testADestinationInAReadOnlyFolderIsListedAsNotWritableAndNoMeetingStartsThere(): void {
		$director = self::admin();
		$staff = self::person();
		$folder = self::folder($director, 'Solo lectura');
		self::shareWithPerson($director, '/Solo lectura', $staff);
		self::ocs($director, 'POST', self::API, ['folder' => $folder]);

		self::assertSame([['Solo lectura', '/Solo lectura', false]], self::shown(self::destinations($staff)));
		$refused = self::ocs($staff, 'POST', '/apps/ia/api/v1/meetings', ['title' => 'Reunión de sector', 'folder' => $folder, 'consent' => true]);
		self::assertSame([422, self::NOT_A_DESTINATION], [$refused['status'], $refused['data']['message'] ?? null]);
	}

	public function testAMeetingStartsOnlyInADestinationTheCallerCanWriteIn(): void {
		$director = self::admin();
		$staff = self::person();
		$team = self::folder($director, 'Equipo Luna');
		self::shareWithPerson($director, '/Equipo Luna', $staff, 15);
		$own = self::folder($staff, 'Mi carpeta');
		$body = static fn (int $folder): array => ['title' => 'Reunión de sector', 'folder' => $folder, 'consent' => true];

		foreach ([$team => 'a team folder that is no Destination', $own => 'their own folder that is no Destination'] as $folder => $what) {
			$refused = self::ocs($staff, 'POST', '/apps/ia/api/v1/meetings', $body($folder));
			self::assertSame([422, self::NOT_A_DESTINATION], [$refused['status'], $refused['data']['message'] ?? null], $what);
		}
		self::ocs($director, 'POST', self::API, ['folder' => $team]);
		$started = self::ocs($staff, 'POST', '/apps/ia/api/v1/meetings', $body($team));
		self::assertSame(201, $started['status'], json_encode($started['data']));
	}

	public function testOnlyAnAdminAddsOrRemovesADestination(): void {
		$director = self::admin();
		$staff = self::person();
		$folder = self::folder($staff, 'Propia');
		$id = self::ocs($director, 'POST', self::API, ['folder' => self::folder($director, 'Compartida')])['data']['destination']['id'];

		$added = self::ocs($staff, 'POST', self::API, ['folder' => $folder]);
		$removed = self::ocs($staff, 'DELETE', self::API . "/$id");
		self::assertSame([[403, self::NOT_ADMIN], [403, self::NOT_ADMIN]], [[$added['status'], $added['data']['message'] ?? null], [$removed['status'], $removed['data']['message'] ?? null]]);
		self::assertSame([['Compartida', '/Compartida', true]], self::shown(self::destinations($director)), 'the Destination stays and the folder is not added');
	}

	public function testAnAdminAddsAFolderOnceAndRemovesItWithoutLosingItsActas(): void {
		$director = self::admin();
		$folder = self::folder($director, 'Reuniones de sector');
		$first = self::ocs($director, 'POST', self::API, ['folder' => $folder]);
		self::assertSame([201, 'Reuniones de sector'], [$first['status'], $first['data']['destination']['name']]);
		$again = self::ocs($director, 'POST', self::API, ['folder' => $folder]);
		self::assertSame([200, $first['data']['destination']], [$again['status'], $again['data']['destination']], 'a folder added again is the Destination already there');
		$id = $first['data']['destination']['id'];
		$meeting = self::startMeeting($director, ['title' => 'Reunión de sector', 'folder' => $folder, 'consent' => true])['data']['meeting']['id'];
		$acta = self::endMeeting($director, $meeting)['data']['meeting']['acta'];

		self::assertSame([], self::ocs($director, 'DELETE', self::API . "/$id")['data']['destinations']);

		self::assertSame($acta['fileId'], self::file($director, 'Reuniones de sector/Actas/' . $acta['name'])['fileId']);
		self::assertSame('ready', self::meeting($director, $meeting)['state'], 'the Meeting keeps its Acta');
		$gone = self::ocs($director, 'DELETE', self::API . "/$id");
		self::assertSame([404, 'No encontramos ese destino.'], [$gone['status'], $gone['data']['message'] ?? null]);
	}

	public function testAFolderTheAdminCannotOpenOrCreateFilesInIsRefusedAndNothingIsAdded(): void {
		$owner = self::person();
		$director = self::admin();
		$shared = self::folder($owner, 'Solo lectura');
		self::shareWithPerson($owner, '/Solo lectura', $director);
		$file = self::upload($director, 'acta-suelta.txt', "Acta suelta\n");
		$unshared = self::folder($owner, 'Ajena');

		$refusals = [
			'a read-only share' => [$shared, 'Elige una carpeta donde puedas crear archivos.'],
			'a file' => [$file, 'Elige una carpeta que puedas abrir.'],
			"another person's folder not shared" => [$unshared, 'Elige una carpeta que puedas abrir.'],
			'a file id that names nothing' => [999999999, 'Elige una carpeta que puedas abrir.'],
		];
		foreach ($refusals as $what => [$folder, $message]) {
			$answer = self::ocs($director, 'POST', self::API, ['folder' => $folder]);
			self::assertSame([422, $message], [$answer['status'], $answer['data']['message'] ?? null], $what);
		}
		self::assertSame([], self::destinations($director));
	}

	public function testAFolderTheyCanNoLongerOpenIsNotListed(): void {
		$director = self::admin();
		self::ocs($director, 'POST', self::API, ['folder' => self::folder($director, 'Se borra')]);
		self::ocs($director, 'POST', self::API, ['folder' => self::file($director, '')['fileId']]);

		self::remove($director, 'Se borra');

		self::assertSame([['/']], array_map(static fn (array $destination): array => [$destination['path']], self::destinations($director)));
	}

	public function testADestinationHasNoPersonAndNoDefault(): void {
		$director = self::admin();
		$answer = self::ocs($director, 'POST', self::API, ['folder' => self::folder($director, 'Compartida')]);
		self::assertSame(['id', 'folder', 'name', 'path', 'writable'], array_keys($answer['data']['destination']));
	}

	public function testTheMigrationRemovesEveryDestinationAndAMeetingStillWritesItsActa(): void {
		$director = self::admin();
		$folder = self::folder($director, 'Migración de destinos');
		$meeting = self::startMeeting($director, ['title' => 'Reunión de sector', 'folder' => $folder, 'consent' => true])['data']['meeting']['id'];

		// Nextcloud registers migrations:execute only in debug mode.
		self::occ('config:system:set', 'debug', '--type=boolean', '--value=true');
		try {
			self::occ('migrations:execute', 'ia', '000200Date20261221120000');
		} finally {
			self::occ('config:system:delete', 'debug');
		}

		self::assertSame([], self::destinations($director), 'no Destination remains after the migration');
		$acta = self::endMeeting($director, $meeting)['data']['meeting']['acta'];
		self::assertSame($acta['fileId'], self::file($director, 'Migración de destinos/Actas/' . $acta['name'])['fileId']);
		self::assertSame('ready', self::meeting($director, $meeting)['state'], 'the Meeting keeps writing its Acta');
	}

	/** @return list<array<string, mixed>> the person's Destinations, as the «Destinos» page reads them */
	private static function destinations(string $person): array {
		$answer = self::ocs($person, 'GET', self::API);
		self::assertSame(200, $answer['status'], json_encode($answer['data']));
		return $answer['data']['destinations'];
	}

	/**
	 * @param list<array<string, mixed>> $destinations
	 * @return list<array{0: string, 1: string, 2: bool}> each Destination's name, path and whether the caller can write there, in order
	 */
	private static function shown(array $destinations): array {
		return array_map(static fn (array $destination): array => [$destination['name'], $destination['path'], $destination['writable']], $destinations);
	}
}
