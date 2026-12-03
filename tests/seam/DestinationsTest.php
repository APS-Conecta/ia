<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Tests\Seam;

/**
 * Destinations: my folders for Actas, one default (APS-Conecta/ia#59). Each person keeps their own
 * list of Destinations, adds a folder they can create files in, makes one the default and removes
 * one; to anyone else a Destination does not exist. Each test has its own accounts, so no route's
 * per-account limit throttles another test.
 */
final class DestinationsTest extends SeamTestCase {
	private const API = '/apps/ia/api/v1/destinations';

	public function testAPersonAddsMakesDefaultAndRemovesTheirDestinations(): void {
		$person = self::person();
		self::assertSame([], self::destinations($person));
		$programa = self::folder($person, 'Programa cardiovascular');
		$sector = self::folder($person, 'Sector Sol');

		$first = self::ocs($person, 'POST', self::API, ['folder' => $programa]);
		self::assertSame(201, $first['status'], json_encode($first['data']));
		self::assertSame(['folder' => $programa, 'path' => '/Programa cardiovascular', 'default' => true], self::shown($first['data']['destination']), 'the first one is the default');
		$second = self::ocs($person, 'POST', self::API, ['folder' => $sector]);
		self::assertSame(201, $second['status'], json_encode($second['data']));
		self::assertSame(['folder' => $sector, 'path' => '/Sector Sol', 'default' => false], self::shown($second['data']['destination']));
		$again = self::ocs($person, 'POST', self::API, ['folder' => $programa]);
		self::assertSame([200, $first['data']['destination']], [$again['status'], $again['data']['destination']], 'a folder added again is the Destination already there');
		self::assertSame([$first['data']['destination'], $second['data']['destination']], self::destinations($person));

		$changed = self::ocs($person, 'PUT', self::API . '/' . $second['data']['destination']['id'] . '/default');
		self::assertSame(200, $changed['status'], json_encode($changed['data']));
		self::assertSame([['/Programa cardiovascular', false], ['/Sector Sol', true]], self::defaults($changed['data']['destinations']));
		self::assertSame($changed['data']['destinations'], self::destinations($person));
		$kept = self::ocs($person, 'PUT', self::API . '/' . $second['data']['destination']['id'] . '/default');
		self::assertSame([['/Programa cardiovascular', false], ['/Sector Sol', true]], self::defaults($kept['data']['destinations']), 'the default made default again stays the only one');

		$removed = self::ocs($person, 'DELETE', self::API . '/' . $first['data']['destination']['id']);
		self::assertSame(200, $removed['status'], json_encode($removed['data']));
		self::assertSame([['/Sector Sol', true]], self::defaults($removed['data']['destinations']), 'removing another leaves the default');
		self::assertSame($removed['data']['destinations'], self::destinations($person));
	}

	public function testRemovingTheDefaultMakesTheFirstOneLeftTheDefaultAndRemovingTheLastLeavesNone(): void {
		$person = self::person();
		$ids = [];
		foreach (['Dirección', 'Programa', 'Sector'] as $name) {
			$ids[$name] = self::ocs($person, 'POST', self::API, ['folder' => self::folder($person, $name)])['data']['destination']['id'];
		}
		self::ocs($person, 'PUT', self::API . "/{$ids['Programa']}/default");

		self::assertSame([['/Dirección', true], ['/Sector', false]], self::defaults(self::ocs($person, 'DELETE', self::API . "/{$ids['Programa']}")['data']['destinations']));
		self::assertSame([['/Sector', true]], self::defaults(self::ocs($person, 'DELETE', self::API . "/{$ids['Dirección']}")['data']['destinations']));
		self::assertSame([], self::ocs($person, 'DELETE', self::API . "/{$ids['Sector']}")['data']['destinations']);
		self::assertSame([], self::destinations($person));
	}

	public function testAnotherPersonsDestinationDoesNotExistForThem(): void {
		$owner = self::person();
		$other = self::person();
		$id = self::ocs($owner, 'POST', self::API, ['folder' => self::folder($owner, 'Consejo técnico')])['data']['destination']['id'];
		$theirs = self::ocs($other, 'POST', self::API, ['folder' => self::folder($other, 'Propia')])['data']['destination']['id'];

		self::assertSame([], array_filter(self::destinations($other), static fn (array $destination): bool => $destination['id'] === $id));
		foreach ([['PUT', "/$id/default"], ['DELETE', "/$id"], ['PUT', '/999999999/default'], ['DELETE', '/999999999']] as [$method, $path]) {
			$answer = self::ocs($other, $method, self::API . $path);
			self::assertSame([404, 'No encontramos ese destino.'], [$answer['status'], $answer['data']['message'] ?? null], "$method $path");
		}
		self::assertSame([['/Consejo técnico', true]], self::defaults(self::destinations($owner)), "the owner's Destination is unchanged");
		self::assertSame([['/Propia', true]], self::defaults(self::destinations($other)), "the other's default is unchanged");
		self::assertSame($theirs, self::destinations($other)[0]['id']);
	}

	public function testAFolderTheyCannotOpenOrCreateFilesInIsRefusedAndNothingIsAdded(): void {
		$owner = self::person();
		$person = self::person();
		$readers = self::group($person);
		$shared = self::folder($owner, 'Solo lectura');
		self::shareWithGroup($owner, '/Solo lectura', $readers);
		$file = self::upload($person, 'acta-suelta.txt', "Acta suelta\n");
		$unshared = self::folder($owner, 'Ajena');

		$refusals = [
			'a read-only share' => [$shared, 'Elige una carpeta donde puedas crear archivos.'],
			'a file' => [$file, 'Elige una carpeta que puedas abrir.'],
			"another person's folder not shared" => [$unshared, 'Elige una carpeta que puedas abrir.'],
			'a file id that names nothing' => [999999999, 'Elige una carpeta que puedas abrir.'],
		];
		foreach ($refusals as $what => [$folder, $message]) {
			$answer = self::ocs($person, 'POST', self::API, ['folder' => $folder]);
			self::assertSame([422, $message], [$answer['status'], $answer['data']['message'] ?? null], $what);
		}
		self::assertSame(207, self::dav($person, 'PROPFIND', "/remote.php/dav/files/$person/Solo%20lectura", ''), 'the person opens the share');
		self::assertSame([], self::destinations($person));
	}

	public function testTheirWholeFilesIsADestinationAndAFolderTheyCanNoLongerOpenHasNoPath(): void {
		$person = self::person();
		$root = self::ocs($person, 'POST', self::API, ['folder' => self::file($person, '')['fileId']]);
		self::assertSame([201, '/'], [$root['status'], $root['data']['destination']['path']]);
		self::ocs($person, 'POST', self::API, ['folder' => self::folder($person, 'Se borra')]);

		self::remove($person, 'Se borra');

		self::assertSame([['/', true], [null, false]], self::defaults(self::destinations($person)));
	}

	public function testRemovingADestinationLeavesItsActas(): void {
		$person = self::person();
		$folder = self::folder($person, 'Reuniones de sector');
		$id = self::ocs($person, 'POST', self::API, ['folder' => $folder])['data']['destination']['id'];
		$meeting = self::startMeeting($person, ['title' => 'Reunión de sector', 'folder' => $folder, 'consent' => true])['data']['meeting']['id'];
		$acta = self::endMeeting($person, $meeting)['data']['meeting']['acta'];
		self::assertSame('Reuniones de sector/Actas', $acta['folder']);

		self::assertSame([], self::ocs($person, 'DELETE', self::API . "/$id")['data']['destinations']);

		self::assertSame($acta['fileId'], self::file($person, 'Reuniones de sector/Actas/' . $acta['name'])['fileId']);
		self::assertSame('ready', self::meeting($person, $meeting)['state']);
	}

	/** @return list<array<string, mixed>> the person's Destinations, as the «Destinos» page reads them */
	private static function destinations(string $person): array {
		$answer = self::ocs($person, 'GET', self::API);
		self::assertSame(200, $answer['status'], json_encode($answer['data']));
		return $answer['data']['destinations'];
	}

	/**
	 * @param array<string, mixed> $destination
	 * @return array<string, mixed> the Destination without its id
	 */
	private static function shown(array $destination): array {
		self::assertIsInt($destination['id']);
		unset($destination['id']);
		return $destination;
	}

	/**
	 * @param list<array<string, mixed>> $destinations
	 * @return list<array{0: ?string, 1: bool}> each Destination's path and whether it is the default, in order
	 */
	private static function defaults(array $destinations): array {
		return array_map(static fn (array $destination): array => [$destination['path'], $destination['default']], $destinations);
	}
}
