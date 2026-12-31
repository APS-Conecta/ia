<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Tests\Seam;

/**
 * Who uses «IA» (APS-Conecta/ia#310, ADR 0009): the members of the groups of its list and Nextcloud's admins; without a
 * list, everybody. For anyone else every route is closed and nothing in Nextcloud leads to «IA», which still
 * reads the files they change. Dirección, Subdirección and the admins change the list (APS-Conecta/ia#312). What the
 * Model says comes from its stand-in (IndexTestCase).
 */
final class WhoUsesTest extends IndexTestCase {
	private const ME = '/apps/ia/api/v1/me';
	private const PAGE = '/index.php/apps/ia/';
	private const CLOSED = '«IA» no está abierta para ti por ahora.';
	private const WHO_OPENS = 'Pueden abrirla Dirección, Subdirección o un administrador.';
	private const REFUSED = ['status' => 403, 'data' => ['message' => self::CLOSED . ' ' . self::WHO_OPENS]];
	/** For Nextcloud's admins alone: Nextcloud itself refuses it to anyone else, with a message of its own. */
	private const ADMINS_ALONE = '/apps/ia/api/v1/admin/model';
	private const SETTINGS = '/apps/ia/api/v1/admin/settings';
	private const LIST = '/apps/ia/api/v1/admin/ia-groups';

	protected function tearDown(): void {
		self::occ('config:app:delete', 'ia', 'ia_groups');
		self::contract([]);
		self::untilUses(self::$medico, true);
	}

	public function testWithoutAccessEveryRouteIsClosedAndWithItAgainTheirQuestionsAreThere(): void {
		// They administer «IA» and are an Editor, so that no route has another reason to refuse them.
		$group = self::group(self::$medico);
		self::editorGroups($group);
		self::says("Quince años [1].\nFIN");
		self::indexed(self::$directora, 'Clínica/plazos.txt', self::LAW);
		$question = self::answered(self::$medico, self::asked(self::$medico, self::QUESTION)['id']);
		self::assertSame('done', $question['answer']['state']);

		self::asDelegatedAdmin($group, static function () use ($question): void {
			self::list(self::$direccion);
			self::untilUses(self::$medico, false);
			foreach (self::routes() as [$method, $path]) {
				$answer = self::ocs(self::$medico, $method, $path);
				self::assertSame(self::REFUSED, $path === self::ADMINS_ALONE ? ['status' => $answer['status']] + self::REFUSED : $answer, "$method $path");
			}
			// Without a format asked for, Nextcloud answers in XML.
			[$status, $xml, $type] = self::http(self::$medico, 'GET', self::BASE . self::ME, ['OCS-APIRequest: true']);
			self::assertSame(403, $status);
			self::assertStringStartsWith('application/xml', $type);
			self::assertSame(self::CLOSED . ' ' . self::WHO_OPENS, (string)simplexml_load_string($xml)->data->message);
			[$status, $page] = self::get(self::$medico, self::PAGE);
			self::assertSame(403, $status);
			self::assertStringContainsString(self::CLOSED, $page);
			self::assertStringContainsString(self::WHO_OPENS, $page);
			self::assertStringNotContainsString('ia-main.js', $page);

			self::list(self::$direccion, self::$personal);
			self::untilUses(self::$medico, true);
			foreach (self::routes() as [$method, $path]) {
				if ($method === 'GET' && !str_contains($path, '/1')) {
					self::assertSame(200, self::ocs(self::$medico, $method, $path)['status'], "$method $path");
				}
			}
			self::assertSame($question, self::opened(self::$medico, $question['id']));
			[$status, $page] = self::get(self::$medico, self::PAGE);
			self::assertSame(200, $status);
			self::assertStringContainsString('ia-main.js', $page);
		});
	}

	public function testOnlyWhoeverHasAccessFindsItInTheMenuFilesAndTheDashboard(): void {
		self::list(self::$direccion);
		self::untilUses(self::$medico, false);
		self::assertSame(['menu' => false, 'Files' => false, 'Dashboard' => false], self::entries(self::$medico));
		self::assertSame(['menu' => true, 'Files' => true, 'Dashboard' => true], self::entries(self::$directora));
	}

	public function testAFileFromSomeoneWithoutAccessIsFoundByThoseWithIt(): void {
		self::offHoursLater();
		// What earlier tests, of other classes too, left in line.
		self::sql('DELETE FROM *PREFIX*ia_index_files');
		self::list(self::$direccion);
		self::untilUses(self::$medico, false);

		$file = self::upload(self::$medico, 'Clínica/tetanos.txt', 'Pauta de vacunación contra el tétanos. ' . self::$tag);
		self::indexJob();
		self::assertSame([$file], self::found(self::$directora, 'tétanos'));
	}

	public function testWithoutAListEverybodyUsesItAndWithAnEmptyOneOnlyTheAdmins(): void {
		$admin = self::admin();
		self::occExit([], 'config:app:delete', 'ia', 'ia_groups');
		self::untilUses(self::$medico, true);
		self::assertSame(['menu' => true, 'Files' => true, 'Dashboard' => true], self::entries(self::$medico));

		self::list();
		self::untilUses(self::$medico, false);
		self::untilUses(self::$directora, false);
		self::assertSame(200, self::ocs($admin, 'GET', self::ME)['status']);
		self::assertSame(['menu' => true, 'Files' => true, 'Dashboard' => true], self::entries($admin));
	}

	public function testDireccionAndTheAdminsChangeTheListAndAJefaturaOnlySeesIt(): void {
		$tecnico = self::person();
		$tecnicos = self::namedGroup($name = 'Técnicos ' . self::$tag, $tecnico);
		self::contract([], [self::$direccion]);
		self::list(self::$personal);
		self::untilUses($tecnico, false);
		$jefaturas = ['id' => self::$personal, 'name' => self::$personal, 'fixed' => true];
		$opened = ['id' => $tecnicos, 'name' => $name, 'fixed' => false];

		// The jefaturas, the director among them, administer «IA».
		self::asDelegatedAdmin(self::$personal, static function () use ($tecnico, $tecnicos, $jefaturas, $opened): void {
			self::assertSame(['groups' => [$jefaturas], 'allowed' => false], self::shown(self::$medico));
			self::assertSame(['groups' => [$jefaturas], 'allowed' => true], self::shown(self::$directora));
			self::assertSame(['status' => 403, 'data' => ['message' => 'Lo cambian Dirección, Subdirección y Administración.']], self::saves(self::$medico, [self::$personal, $tecnicos]));
			self::assertSame([$jefaturas], self::shown(self::$directora)['groups'], 'a refused save changes nothing');

			$saved = self::saves(self::$directora, [self::$personal, $tecnicos, $tecnicos]);
			self::assertSame([200, ['groups' => [$jefaturas, $opened], 'allowed' => true]], [$saved['status'], $saved['data']['whoUses']]);
			self::untilUses($tecnico, true);
			self::assertSame(403, self::saves($tecnico, [self::$personal])['status'], 'one who uses «IA» without administering it');
			self::assertSame(200, self::saves(self::$directora, [self::$personal])['status']);
			self::untilUses($tecnico, false);
		});
		$admin = self::admin();
		self::assertSame(200, self::saves($admin, [self::$personal, $tecnicos])['status']);
		self::assertSame(['groups' => [$jefaturas, $opened], 'allowed' => true], self::shown($admin));
	}

	public function testAListThatLeavesDireccionWithoutAccessIsRefused(): void {
		$admin = self::admin();
		$tecnicos = self::group($tecnico = self::person());
		// Their own group: the class's also has the directora of each test before.
		$direccion = self::group(self::$directora);
		self::contract([], [$direccion]);
		self::list(self::$personal);
		self::untilUses($tecnico, false);
		foreach ([[$tecnicos], []] as $groups) {
			$refused = self::saves($admin, $groups);
			self::assertSame(422, $refused['status'], json_encode($groups));
			self::assertStringContainsString('«' . $direccion . '»', $refused['data']['message']);
			self::assertStringNotContainsString(self::$directora, $refused['data']['message'], 'the reason names nobody');
		}
		self::assertSame([self::$personal], array_column(self::shown($admin)['groups'], 'id'));

		// Any group of theirs keeps them in; a member who can't sign in, or who is an admin, needs none.
		$gone = self::person();
		self::occ('user:disable', $gone);
		foreach ([$gone, $admin] as $member) {
			self::occ('group:adduser', $direccion, $member);
		}
		$theirs = self::group(self::$directora);
		self::assertSame(200, self::saves($admin, [$theirs])['status']);
		self::assertSame([true], array_column(self::shown($admin)['groups'], 'fixed'));
		self::assertSame(200, self::saves($admin, [$theirs, self::$personal])['status']);
		self::assertSame([false, false], array_column(self::shown($admin)['groups'], 'fixed'), 'each of the two would do');

		// A server whose contract names nobody may leave «IA» to the admins alone.
		self::contract([]);
		self::assertSame(200, self::saves($admin, [])['status']);
		self::assertSame(['groups' => [], 'allowed' => true], self::shown($admin));
	}

	public function testAGroupThatDoesNotExistIsRefusedAndOneDeletedSinceIsNot(): void {
		$admin = self::admin();
		self::untilUses(self::$medico, true);
		self::assertSame(['groups' => null, 'allowed' => true], self::shown($admin), 'no list');
		$unknown = 'no-such-group-' . bin2hex(random_bytes(4));
		$refused = self::saves($admin, [self::$personal, $unknown]);
		self::assertSame([422, "No existe el grupo «{$unknown}»."], [$refused['status'], $refused['data']['message']]);
		self::assertNull(self::shown($admin)['groups'], 'a refused save starts no list');

		$gone = 'group-' . bin2hex(random_bytes(4));
		self::occ('group:add', $gone);
		self::assertSame(200, self::saves($admin, [self::$personal, $gone])['status'], 'the first groups start the list');
		self::occ('group:delete', $gone);
		self::assertSame(200, self::saves($admin, [self::$personal, $gone, self::$direccion])['status'], 'a save that keeps one deleted since');
		self::assertSame([self::$personal, $gone, self::$direccion], array_column(self::shown($admin)['groups'], 'name'));
		self::assertSame(200, self::saves($admin, [self::$personal])['status'], 'and one that removes it');
		self::assertSame(422, self::saves($admin, [self::$personal, $gone])['status'], 'it can not come back');
	}

	/** @return array{groups: ?list<array{id: string, name: string, fixed: bool}>, allowed: bool} the list as «Configuración» shows it to $person */
	private static function shown(string $person): array {
		$answer = self::ocs($person, 'GET', self::SETTINGS);
		self::assertSame(200, $answer['status'], json_encode($answer['data']));
		return $answer['data']['whoUses'];
	}

	/**
	 * @param list<string> $groups
	 * @return array{status: int, data: mixed} the answer to $person saving the list as $groups
	 */
	private static function saves(string $person, array $groups): array {
		return self::ocs($person, 'PUT', self::LIST, ['groups' => $groups]);
	}

	/** Writes the list, as the installer does. */
	private static function list(string ...$groups): void {
		self::occ('config:app:set', 'ia', 'ia_groups', '--type=array', '--value=' . json_encode($groups));
	}

	/** Waits until the web server, which keeps app config in APCu, lets $person in or not. */
	private static function untilUses(string $person, bool $uses): void {
		self::until(static fn (): bool => self::ocs($person, 'GET', self::ME)['status'] === ($uses ? 200 : 403), $uses ? '«IA» is open to them' : '«IA» is closed to them');
	}

	/** @return list<array{string, string}> the method and path of every route of openapi.json, which CI keeps the same as the code's, with 1 for each id */
	private static function routes(): array {
		$routes = [];
		foreach (json_decode((string)file_get_contents(__DIR__ . '/../../openapi.json'), true)['paths'] as $path => $methods) {
			foreach (array_keys($methods) as $method) {
				$routes[] = [strtoupper($method), (string)preg_replace(['#^/ocs/v2\.php#', '/{\w+}/'], ['', '1'], $path)];
			}
		}
		self::assertContains(['GET', self::ME], $routes);
		return $routes;
	}

	/** @return array{menu: bool, Files: bool, Dashboard: bool} where Nextcloud offers $person «IA» */
	private static function entries(string $person): array {
		[$status, $files] = self::get($person, '/index.php/apps/files/');
		self::assertSame(200, $status);
		return [
			'menu' => in_array('ia', array_column(self::ocs($person, 'GET', '/core/navigation/apps')['data'], 'id'), true),
			'Files' => str_contains($files, 'ia-files.js'),
			'Dashboard' => in_array('ia-boletines', array_column(self::ocs($person, 'GET', '/apps/dashboard/api/v1/widgets')['data'], 'id'), true),
		];
	}
}
