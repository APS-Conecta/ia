<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Tests\Seam;

/**
 * «Carpetas» in «Configuración» (APS-Conecta/ia#314, ADR 0009): whoever is responsible for a team folder protects it or
 * allows it, one folder in each request; everybody sees the ones they can open, and is told of no other.
 */
final class FoldersSettingTest extends IndexTestCase {
	private const FOLDERS = '/apps/ia/api/v1/admin/folders';
	private const FARMACIA = 'Unidades/Farmacia';
	private const NORTE = 'Sectores/Sector Norte';
	private const RECURSOS_HUMANOS = 'Unidades/Recursos Humanos';
	/** Of no team of the contract; the directora opens the second one alone. */
	private const CLINICA = 'Clínica';
	private const DIRECCION = 'Dirección';
	private const NOT_RESPONSIBLE = ['status' => 403, 'data' => ['message' => 'Esta carpeta la cambian solo quien responde por ella, Dirección y Subdirección.']];
	private const NO_FOLDER = ['status' => 404, 'data' => ['message' => 'No encontramos esa carpeta, o ya no puedes abrirla.']];

	/** The jefatura of the sector, who opens all that the medico does. */
	private static string $norte;
	/** Of the contract's second group of managers. */
	private static string $subdirectora;

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		self::teamFolder(self::FARMACIA, self::$personal);
		self::teamFolder(self::NORTE, self::$personal);
		// Every person here administers «IA», as the jefaturas do.
		self::occ('admin-delegation:add', 'OCA\\Ia\\Settings\\Admin', self::$personal);
	}

	public static function tearDownAfterClass(): void {
		self::occ('admin-delegation:remove', 'OCA\\Ia\\Settings\\Admin', self::$personal);
		parent::tearDownAfterClass();
	}

	/** The medico is Farmacia's jefatura. */
	protected function setUp(): void {
		parent::setUp();
		self::$norte = self::person();
		self::$subdirectora = self::person();
		foreach ([self::$norte, self::$subdirectora] as $person) {
			self::occ('group:adduser', self::$personal, $person);
		}
		self::contract([
			['id' => 'unidad-farmacia', 'kind' => 'unidad', 'name' => 'Farmacia', 'folder' => self::FARMACIA, 'jefatura' => self::$medico],
			['id' => 'sector-norte', 'kind' => 'sector', 'name' => 'Norte', 'folder' => self::NORTE, 'jefatura' => self::$norte],
			['id' => 'unidad-direccion', 'kind' => 'equipo', 'name' => 'Dirección', 'folder' => self::DIRECCION, 'jefatura' => self::$directora],
		], [self::$direccion, self::group(self::$subdirectora)]);
	}

	protected function tearDown(): void {
		self::occExit([], 'config:app:delete', 'ia', 'protected_folders');
	}

	public function testEachPersonSeesTheTeamFoldersTheyCanOpenAndWhoIsResponsible(): void {
		self::protectedFolders(self::DIRECCION, '/' . self::NORTE . '/');
		self::folder(self::$directora, self::DIRECCION . '/Comité');
		self::shareWithPerson(self::$directora, '/' . self::DIRECCION . '/Comité', self::$medico);
		$theirs = [
			[self::CLINICA, 'Dirección', false],
			[self::NORTE, 'Jefatura de Sector Norte', true],
			[self::FARMACIA, 'Jefatura de Farmacia', false],
		];
		self::assertSame([$theirs, [self::FARMACIA]], self::seen(self::$medico));
		self::assertSame([$theirs, [self::NORTE]], self::seen(self::$norte));
		self::assertSame([$theirs, array_column($theirs, 0)], self::seen(self::$subdirectora));
		self::assertSame([
			[$theirs[0], [self::DIRECCION, 'Dirección', true], $theirs[1], $theirs[2], [self::RECURSOS_HUMANOS, null, true]],
			[self::CLINICA, self::DIRECCION, self::NORTE, self::FARMACIA],
		], self::seen(self::$directora));

		// An admin sees what they can open too, and changes none.
		$admin = self::admin();
		self::assertSame([[], []], self::seen($admin));
		self::occ('group:adduser', self::$personal, $admin);
		self::assertSame([$theirs, []], self::seen($admin));
		self::assertSame(self::NOT_RESPONSIBLE, self::changes($admin, self::FARMACIA, true));
	}

	public function testAJefaturaChangesItsTeamsFolderAndDireccionAny(): void {
		self::protectedFolders();
		foreach ([
			[self::$medico, self::FARMACIA, [self::NORTE, self::CLINICA]],
			[self::$norte, self::NORTE, [self::FARMACIA, self::CLINICA]],
		] as [$jefatura, $own, $others]) {
			foreach ($others as $folder) {
				self::assertSame(self::NOT_RESPONSIBLE, self::changes($jefatura, $folder, true), $folder);
			}
			self::assertSame([], self::listed(), 'a refusal changes nothing');
			foreach ([[true, [$own]], [false, []]] as [$protect, $listed]) {
				$answer = self::changes($jefatura, $own, $protect);
				self::assertSame(200, $answer['status'], json_encode($answer['data']));
				self::assertSame($listed, array_column(array_filter($answer['data']['folders'], static fn (array $folder): bool => $folder['protected']), 'path'));
				self::assertSame($listed, self::listed());
			}
		}
		foreach ([self::$directora, self::$subdirectora] as $manager) {
			foreach ([self::CLINICA, self::FARMACIA] as $folder) {
				self::assertSame(200, self::changes($manager, $folder, true)['status']);
				self::assertSame([$folder], self::listed());
				self::assertSame(200, self::changes($manager, $folder, false)['status']);
			}
		}
	}

	public function testAFolderThatIsNotAWholeTeamFolderTheyCanOpenIsNotThere(): void {
		self::protectedFolders(self::DIRECCION);
		$committee = self::folder(self::$directora, self::DIRECCION . '/Actas del comité');
		self::shareWithPerson(self::$directora, '/' . self::DIRECCION . '/Actas del comité', self::$medico);
		$ids = [
			'no folder' => 2147483647,
			'one they can not open' => self::id(self::DIRECCION),
			'«Recursos Humanos»' => self::id(self::RECURSOS_HUMANOS),
			'a share of one' => $committee,
			'a folder inside their own' => self::folder(self::$medico, self::FARMACIA . '/Recetas'),
			'a folder of their own' => self::folder(self::$medico, 'Mis cosas'),
		];
		foreach ([self::$medico, self::$subdirectora] as $person) {
			foreach ($ids as $what => $id) {
				foreach ([true, false] as $protect) {
					self::assertSame(self::NO_FOLDER, self::ocs($person, 'PUT', self::FOLDERS . "/$id", ['protected' => $protect]), $what);
				}
			}
		}
		foreach ([true, false] as $protect) {
			$refused = self::changes(self::$directora, self::RECURSOS_HUMANOS, $protect);
			self::assertSame(422, $refused['status']);
			self::assertStringContainsString('Recursos Humanos', $refused['data']['message']);
		}
		self::assertSame([self::DIRECCION], self::listed());
	}

	public function testWhatElseIsOnTheListStaysAndIsNotToldAndWithoutTheLastOneTheListIsEmpty(): void {
		self::protectedFolders(self::DIRECCION, '/' . self::FARMACIA . '/', 'Unidades/Farmacia Popular');
		$answer = self::changes(self::$medico, self::FARMACIA, false);
		self::assertSame([self::DIRECCION, 'Unidades/Farmacia Popular'], self::listed());
		self::assertSame([self::CLINICA, self::NORTE, self::FARMACIA], array_column($answer['data']['folders'], 'path'));

		self::protectedFolders(self::FARMACIA);
		self::assertSame(200, self::changes(self::$medico, self::FARMACIA, false)['status']);
		self::assertSame([], self::listed(), 'the list is there, and empty');

		// Allowing what is allowed starts no list: the installer writes the first one where there is none.
		self::occ('config:app:delete', 'ia', 'protected_folders');
		self::assertSame(200, self::changes(self::$medico, self::FARMACIA, false)['status']);
		self::assertNull(self::listed());
		self::assertSame(200, self::changes(self::$medico, self::FARMACIA, true)['status']);
		self::assertSame([self::FARMACIA], self::listed());
	}

	public function testTwoWhoChangeTwoFoldersAtOnceBothGetTheirs(): void {
		self::protectedFolders();
		$farmacia = self::FOLDERS . '/' . self::id(self::FARMACIA);
		// Another request has the list (Lock), and changes it when it is told to.
		$other = proc_open(['sh', '-c', 'exec 9>"$1"; flock 9; echo held; read -r go; php "$2" config:app:set ia protected_folders --type=array --value="$3" >/dev/null', 'sh',
			sys_get_temp_dir() . '/ia-protected-folders', self::OCC, json_encode([self::NORTE], JSON_UNESCAPED_SLASHES)], [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes);
		try {
			self::assertSame("held\n", fgets($pipes[1]));
			$busy = self::ocs(self::$medico, 'PUT', $farmacia, ['protected' => true]);
			self::assertSame([503, 'Otra persona está cambiando las carpetas. Inténtalo de nuevo.'], [$busy['status'], $busy['data']['message']]);
			self::assertSame([], self::listed());

			fwrite($pipes[0], "\n");
			self::assertSame(200, self::ocs(self::$medico, 'PUT', $farmacia, ['protected' => true])['status']);
		} finally {
			array_map(fclose(...), $pipes);
			proc_close($other);
		}
		self::assertSame([self::NORTE, self::FARMACIA], self::listed());
	}

	public function testAProtectedFolderLeavesTheSearchAtOnceAndAllowedItIsReadAgain(): void {
		self::offHoursLater();
		self::protectedFolders();
		// What earlier tests, of other classes too, left in line.
		self::sql('DELETE FROM *PREFIX*ia_index_files');
		$file = self::uploadTagged(self::FARMACIA . '/arsenal.txt', 'Arsenal de la farmacia.');
		self::indexJob();
		self::assertSame([$file], self::found(self::$norte, 'arsenal de la farmacia'));

		self::assertSame(200, self::changes(self::$medico, self::FARMACIA, true)['status']);
		self::assertSame([], self::found(self::$norte, 'arsenal de la farmacia'));
		self::indexJob();
		self::assertSame([], self::stored('Arsenal de la farmacia'));

		self::assertSame(200, self::changes(self::$medico, self::FARMACIA, false)['status']);
		self::indexJob();
		self::assertSame([$file], self::found(self::$norte, 'arsenal de la farmacia'));
	}

	/** Writes the list, as the installer does. */
	private static function protectedFolders(string ...$folders): void {
		self::occ('config:app:set', 'ia', 'protected_folders', '--type=array', '--value=' . json_encode($folders));
	}

	/** @return ?list<string> the list as «IA»'s app config has it; null without one */
	private static function listed(): ?array {
		[$code, $list] = self::occExit([], 'config:app:get', 'ia', 'protected_folders');
		return $code === 0 ? json_decode($list, true) : null;
	}

	/** The id of the team folder $path, as the directora, who opens them all, finds it. */
	private static function id(string $path): int {
		return self::file(self::$directora, $path)['fileId'];
	}

	/** @return array{status: int, data: mixed} the answer to $person protecting or allowing the team folder $path */
	private static function changes(string $person, string $path, bool $protect): array {
		return self::ocs($person, 'PUT', self::FOLDERS . '/' . self::id($path), ['protected' => $protect]);
	}

	/** @return array{list<array{string, ?string, bool}>, list<string>} the folders $person sees, each with who is responsible and whether it is protected, and those they may change */
	private static function seen(string $person): array {
		$answer = self::ocs($person, 'GET', self::FOLDERS);
		self::assertSame(200, $answer['status'], json_encode($answer['data']));
		$folders = $answer['data']['folders'];
		return [
			array_map(static fn (array $folder): array => [$folder['path'], $folder['responsible'], $folder['protected']], $folders),
			array_column(array_filter($folders, static fn (array $folder): bool => $folder['manages']), 'path'),
		];
	}
}
