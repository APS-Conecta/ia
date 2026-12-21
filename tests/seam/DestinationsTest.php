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
	/** @var list<int> the team folders a test made */
	private static array $teamFolders = [];
	private const API = '/apps/ia/api/v1/destinations';
	private const NOT_ADMIN = 'Solo quien administra «IA» cambia los destinos.';
	private const NOT_A_DESTINATION = 'Elige un destino donde puedas guardar el acta.';

	public static function tearDownAfterClass(): void {
		foreach (self::$teamFolders as $folder) {
			self::occ('groupfolders:delete', '--force', (string)$folder);
		}
		foreach (['escriba_teams', 'escriba_managers', 'escriba_teams_seen'] as $key) {
			self::occ('config:app:delete', 'ia', $key);
		}
		parent::tearDownAfterClass();
	}

	public function testAContractOfAProgramASectorAndDireccionCreatesTheirThreeDestinationsOnce(): void {
		$director = self::admin();
		$jefe = self::person();
		$group = self::group($director, $jefe);
		$contract = [
			self::team('programa', 'Cardiovascular', 'Programas', $group, $jefe),
			self::team('sector', 'Norte', 'Sectores', $group, $jefe),
			self::team('equipo', 'Dirección', 'Unidades', $group, $jefe),
		];
		self::contract($contract);

		$kinds = static fn (): array => array_map(static fn (array $destination): array => [$destination['name'], $destination['kind']], self::destinations($director));
		$expected = [['Cardiovascular', 'programa'], ['Norte', 'sector'], ['Dirección', 'equipo']];
		self::assertSame($expected, $kinds(), 'the three teams get their Destination');
		self::contract($contract);
		self::assertSame($expected, $kinds(), 'writing the contract again adds none');

		$norte = self::destinations($director)[1]['id'];
		self::assertSame([['Cardiovascular', 'programa'], ['Dirección', 'equipo']], array_map(static fn (array $destination): array => [$destination['name'], $destination['kind']], self::ocs($director, 'DELETE', self::API . "/$norte")['data']['destinations']));
		self::contract($contract);
		self::assertSame([['Cardiovascular', 'programa'], ['Dirección', 'equipo']], $kinds(), 'a removed team Destination stays removed');
	}

	public function testATeamWhoseIdIsOnlyDigitsGetsOneDestinationHoweverOftenTheyAreListed(): void {
		$director = self::admin();
		$group = self::group($director);
		$team = ['id' => (string)random_int(1000, 99999)] + self::team('programa', 'Digitos', 'Programas', $group, $director);
		self::contract([$team]);

		self::assertSame([['Digitos', 'programa']], array_map(static fn (array $d): array => [$d['name'], $d['kind']], self::destinations($director)));
		self::assertCount(1, self::destinations($director), 'listing again adds none');
	}

	public function testAFolderAddedByAnAdminTakesTheKindOfTheTeamThatListsItLater(): void {
		$director = self::admin();
		$jefe = self::person();
		$group = self::group($director, $jefe);
		$team = self::team('programa', 'Programa X', 'Programas', $group, $jefe);
		$added = self::ocs($director, 'POST', self::API, ['folder' => self::file($director, $team['folder'])['fileId']]);
		self::assertSame([201, 'instancia'], [$added['status'], self::destinations($director)[0]['kind']]);
		self::contract([$team]);

		self::assertSame([['programa', true]], array_map(static fn (array $d): array => [$d['kind'], $d['manages']], self::destinations($jefe)));
	}

	public function testAChangedJefaturaBecomesItsTeamsManagerAndTheOldOneNoLongerIs(): void {
		$old = self::person();
		$new = self::person();
		$other = self::person();
		$group = self::group(self::admin(), $old, $new, $other);
		$team = self::team('unidad', 'Urgencia', 'Unidades', $group, $old);
		$otherTeam = self::team('sector', 'Sur', 'Sectores', $group, $other);
		self::contract([$team, $otherTeam]);
		$manages = static fn (string $person): array => array_column(self::destinations($person), 'manages', 'name');

		self::assertSame(['Urgencia' => true, 'Sur' => false], $manages($old), 'the jefatura manages its team only');
		self::assertSame(['Urgencia' => false, 'Sur' => false], $manages($new));
		self::contract([['jefatura' => $new] + $team, $otherTeam]);

		self::assertSame(['Urgencia' => false, 'Sur' => false], $manages($old), 'the old jefatura no longer manages it');
		self::assertSame(['Urgencia' => true, 'Sur' => false], $manages($new));
	}

	public function testManagerGroupMembersAndAdminsManageEveryDestinationAndStaffNone(): void {
		$staff = self::person();
		$manager = self::person();
		$director = self::admin();
		$group = self::group($staff, $manager, $director);
		self::contract([self::team('sector', 'Oriente', 'Sectores', $group, $staff)], [self::group($manager)]);
		$name = 'Compartida ' . bin2hex(random_bytes(3));
		self::ocs($director, 'POST', self::API, ['folder' => self::folder($director, $name)]);
		self::shareWithPerson($director, "/$name", $staff);
		self::shareWithPerson($director, "/$name", $manager);

		$manages = static fn (string $person): array => array_column(self::destinations($person), 'manages', 'kind');
		self::assertEquals(['sector' => true, 'instancia' => true], $manages($director), 'an admin manages all');
		self::assertEquals(['sector' => true, 'instancia' => true], $manages($manager), 'a manager group member manages all');
		self::assertEquals(['sector' => true, 'instancia' => false], $manages($staff), 'the jefatura manages its team, staff manage no Instancia');
	}

	public function testAFolderOutsideEveryTeamsFolderIsAnInstanciaAndOneInsideIsItsTeams(): void {
		$director = self::admin();
		$group = self::group($director);
		self::contract([self::team('unidad', 'Laboratorio', 'Unidades', $group, $director)]);
		$unidad = self::destinations($director)[0];
		$inside = self::folder($director, ltrim($unidad['path'], '/') . '/Reuniones');
		$outside = self::folder($director, 'Fuera ' . bin2hex(random_bytes(3)));
		self::ocs($director, 'POST', self::API, ['folder' => $inside]);
		self::ocs($director, 'POST', self::API, ['folder' => $outside]);

		self::assertSame(['unidad', 'unidad', 'instancia'], array_column(self::destinations($director), 'kind'));
	}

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
		self::assertSame(['id', 'folder', 'name', 'path', 'writable', 'kind', 'manages'], array_keys($answer['data']['destination']));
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

	/**
	 * A team of the contract whose group folder, $parent/<name>, the $group opens; a unique name keeps
	 * the folders of other tests apart.
	 *
	 * @return array{id: string, kind: string, name: string, folder: string, jefatura: string}
	 */
	private static function team(string $kind, string $name, string $parent, string $group, string $jefatura): array {
		$folder = "$parent/$name " . bin2hex(random_bytes(3));
		$id = (int)self::occ('groupfolders:create', $folder);
		self::occ('groupfolders:group', (string)$id, $group, 'read', 'write', 'delete');
		self::$teamFolders[] = $id;
		return ['id' => $folder, 'kind' => $kind, 'name' => $name, 'folder' => $folder, 'jefatura' => $jefatura];
	}

	/**
	 * Writes the installer's contract as it does.
	 *
	 * @param list<array<string, string>> $teams
	 * @param list<string> $managers
	 */
	private static function contract(array $teams, array $managers = []): void {
		self::occ('config:app:set', 'ia', 'escriba_teams', '--type=array', '--value=' . json_encode($teams));
		self::occ('config:app:set', 'ia', 'escriba_managers', '--type=array', '--value=' . json_encode($managers));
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
