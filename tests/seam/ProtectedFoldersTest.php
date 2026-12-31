<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Tests\Seam;

/**
 * A protected folder (APS-Conecta/ia#313, ADR 0009): «IA» reads nothing of it by itself, for anybody, the directora
 * included, and what a person asks for by hand of a file they can open works there as anywhere. The list is the
 * contract's `protected_folders`, written as the installer writes it.
 */
final class ProtectedFoldersTest extends IndexTestCase {
	private const API = '/apps/ia/api/v1';
	private const FOLDER = 'Unidades/Dirección';
	/** One whose name starts as the protected one's: it is another folder. */
	private const NEIGHBOUR = 'Unidades/Dirección Técnica';
	/** What a person who picks something of a protected folder is told: it names no folder. */
	private const NOT_BY_ITSELF = '«IA» no lee esto por su cuenta.';
	private const REFUSED = ['status' => 422, 'data' => ['message' => self::NOT_BY_ITSELF]];
	/** Seconds an Edition or a Review may take with the stand-in for the Model. */
	private const WRITTEN = 300;

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		self::teamFolder(self::FOLDER, self::$direccion);
		self::teamFolder(self::NEIGHBOUR, self::$direccion);
		self::editorGroups(self::$direccion);
	}

	protected function setUp(): void {
		parent::setUp();
		self::offHoursLater();
		// What earlier tests, of other classes too, left in line.
		self::sql('DELETE FROM *PREFIX*ia_index_files');
		self::sql("DELETE FROM *PREFIX*ia_runs WHERE state IN ('waiting', 'working')");
	}

	protected function tearDown(): void {
		self::protect();
	}

	public static function tearDownAfterClass(): void {
		self::occ('config:app:delete', 'ia', 'protected_folders');
		parent::tearDownAfterClass();
	}

	public function testItsPassagesLeaveTheSearchAtOnceAndAreErasedAndAllowedAgainTheyAreBack(): void {
		$inside = self::put(self::FOLDER . '/plan.txt', 'Plan de traslado del vacunatorio.');
		$beside = self::put(self::NEIGHBOUR . '/plan.txt', 'Plan de traslado de la bodega.');
		self::shareWithPerson(self::$directora, '/' . self::FOLDER . '/plan.txt', self::$medico);
		self::indexJob();
		self::assertEqualsCanonicalizing([$inside, $beside], self::found(self::$directora, 'plan de traslado'));
		self::assertSame([$inside], self::found(self::$medico, 'plan de traslado'));
		['position' => $position, 'etag' => $etag] = self::ask(self::$medico, 'plan de traslado')[0];
		$around = self::API . "/passages/$inside/$position?etag=" . rawurlencode($etag);
		self::assertSame(200, self::ocs(self::$directora, 'GET', $around)['status']);

		self::protect(self::FOLDER);
		self::assertCount(1, self::stored('vacunatorio'), 'the index still has it');
		self::assertSame([$beside], self::found(self::$directora, 'plan de traslado'));
		self::assertSame([], self::found(self::$medico, 'plan de traslado'), 'nor through a share');
		self::assertSame(404, self::ocs(self::$directora, 'GET', $around)['status']);
		$late = self::put(self::FOLDER . '/anexo.txt', 'Plan de traslado, anexo.');
		self::indexJob();
		self::assertSame(['Plan de traslado de la bodega. ' . self::$tag], self::stored('Plan de traslado'));

		self::protect();
		self::indexJob();
		self::assertEqualsCanonicalizing([$inside, $beside, $late], self::found(self::$directora, 'plan de traslado'));
		self::assertSame([$inside], self::found(self::$medico, 'plan de traslado'));
	}

	public function testASavedAnswerWithASourceInItIsGoneWhileItIsProtected(): void {
		self::says("Se conserva quince años [1].\nFIN");
		self::indexed(self::$directora, self::FOLDER . '/ficha.txt', self::LAW);
		$answer = self::answered(self::$directora, self::asked(self::$directora, self::QUESTION)['id']);
		self::assertSame('done', $answer['answer']['state']);

		self::protect(self::FOLDER);
		$gone = self::opened(self::$directora, $answer['id']);
		self::assertSame(['gone', [], []], [$gone['answer']['state'], $gone['answer']['statements'], $gone['passages']]);

		self::protect();
		self::assertSame($answer, self::opened(self::$directora, $answer['id']));
	}

	public function testAFileMovedIntoItIsNotFoundAtTheNextSearch(): void {
		self::protect(self::FOLDER);
		$file = self::put('Clínica/mudanza.txt', 'Inventario de la mudanza.');
		self::indexJob();
		self::assertSame([$file], self::found(self::$directora, 'inventario de la mudanza'));
		self::transfer(self::$directora, 'MOVE', 'Clínica/mudanza.txt', self::FOLDER . '/mudanza.txt');
		self::assertSame([], self::found(self::$directora, 'inventario de la mudanza'));
		self::indexJob();
		self::assertSame([], self::stored('Inventario de la mudanza'));
	}

	public function testAnAutomaticActionOnItReviewsAndReadsNothing(): void {
		$admin = self::admin();
		$inside = self::FOLDER . '/Turnos';
		$action = ['name' => 'Revisar turnos', 'editorGroup' => self::$direccion, 'folder' => (string)self::folder(self::$directora, $inside), 'instructions' => ''];
		self::put("$inside/lista.txt", 'Lista de turnos.');
		$created = self::ocs(self::$directora, 'POST', self::API . '/actions', $action);
		self::assertSame(201, $created['status'], json_encode($created['data']));
		$path = self::API . '/actions/' . $created['data']['action']['id'];
		self::offHoursNow();
		self::put("$inside/en fila.txt", 'Norma de turnos.');
		self::sweep();
		self::assertSame(['action' => 1, 'reading' => 2], self::waiting($admin));
		self::assertSame(['en fila.txt' => 'waiting'], self::automatic());

		self::protect(self::FOLDER);
		self::put("$inside/mientras.txt", 'Norma de reemplazos.');
		self::sweep();
		self::assertSame(['action' => 1, 'reading' => 2], self::waiting($admin), 'nothing new in line');
		self::assertSame([[], []], [self::automatic(), self::watchedDocuments(self::$directora)['documents']]);
		self::until(static function () use ($admin): bool {
			self::tick();
			return self::waiting($admin) === ['action' => 0, 'reading' => 0];
		}, 'what was in line ends', self::WRITTEN);
		$failed = array_values(array_filter(self::estado($admin)['failed'], static fn (array $run): bool => $run['name'] === $action['name']));
		self::assertSame([['action', self::NOT_BY_ITSELF]], array_map(static fn (array $run): array => [$run['kind'], $run['error']], $failed), 'the Reviews fail with the reason, and the Readings just end');
		self::assertSame(self::REFUSED, self::ocs(self::$directora, 'PUT', $path, $action));
		self::assertSame('Turnos', self::ocs(self::$directora, 'GET', self::API . '/actions')['data']['actions'][0]['folder']['name'], 'she can open it');

		self::protect();
		self::assertSame(['en fila.txt' => 'failed'], self::automatic());
		self::assertSame(['en fila.txt' => 'unread', 'lista.txt' => 'unread', 'mientras.txt' => 'unread'], array_column(self::watchedDocuments(self::$directora)['documents'], 'status', 'name'));
		self::put("$inside/lista.txt", 'Lista de turnos, corregida.');
		self::sweep();
		self::assertSame(['action' => 1, 'reading' => 3], self::waiting($admin));
		self::assertSame(200, self::ocs(self::$directora, 'DELETE', $path)['status']);
	}

	public function testABulletinComesOutWithoutItAndAnEditionThatNamesItIsNotShown(): void {
		self::says("RESUMEN: Los turnos del mes.\nVENCE: -\nFIN");
		$sources = [
			'reservado' => self::put(self::FOLDER . '/reservado.txt', 'Turnos de la dirección.'),
			'abierto' => self::put('Clínica/abierto.txt', 'Turnos de la clínica.'),
		];
		$bulletin = static fn (string $name): int => self::bulletin(self::$directora, $name, self::$direccion, self::$direccion, $sources);
		self::offHoursNow();
		$first = $bulletin('Boletín de turnos');
		$past = self::published(self::$directora, $first, 1, self::WRITTEN)[0]['id'];
		self::assertSame(['abierto.txt', 'reservado.txt'], self::names(self::edition(self::$directora, $past)));
		$next = $bulletin('Boletín siguiente');

		self::protect(self::FOLDER);
		self::assertSame([], self::editions(self::$directora, $first));
		self::assertSame(404, self::ocs(self::$directora, 'GET', self::API . "/editions/$past")['status']);
		$edition = self::published(self::$directora, $next, 1, self::WRITTEN)[0]['id'];
		self::assertSame(['abierto.txt'], self::names(self::edition(self::$directora, $edition)));
		self::assertSame([], self::notified(self::$directora, 'Una fuente de Boletín siguiente'), 'it is not gone');
		$set = self::ocs(self::$directora, 'GET', self::API . "/bulletins/$next")['data']['bulletin']['sources'];
		self::assertSame([(string)$sources['reservado'] => self::NOT_BY_ITSELF, (string)$sources['abierto'] => 'abierto.txt'], array_column($set, 'name', 'id'), 'it stays in the set-up');
		self::assertSame(self::REFUSED, self::preview('file', $sources['reservado']));

		self::protect();
		self::assertSame(['abierto.txt', 'reservado.txt'], self::names(self::edition(self::$directora, $past)));
	}

	public function testWhatAPersonAsksForByHandWorksInIt(): void {
		self::protect(self::FOLDER);
		$file = self::put(self::FOLDER . '/a mano.txt', 'Norma de reemplazos.');
		$asked = self::ocs(self::$directora, 'POST', self::API . '/reviews', ['fileId' => $file]);
		self::assertSame(201, $asked['status'], json_encode($asked['data']));
		self::waitFor(self::$directora, $asked['data']['review']['id'], ['done'], self::WRITTEN);
		self::assertContains('a mano.txt', array_column(self::ocs(self::$directora, 'GET', self::API . '/reviews')['data']['reviews'], 'name'));

		$folder = self::folder(self::$directora, self::FOLDER . '/Comité');
		$meeting = ['title' => 'Comité de turnos', 'folder' => $folder, 'consent' => true];
		[$id, $acta] = self::actaOf(self::$directora, $meeting);
		self::assertStringStartsWith(self::FOLDER . '/Comité/Actas/', $acta);
		self::assertContains($folder, array_column(self::ocs(self::$directora, 'GET', self::API . '/destinations')['data']['destinations'], 'folder'));
		$carried = self::ocs(self::$directora, 'GET', self::API . "/meetings/$id/carry-over");
		self::assertSame(200, $carried['status'], json_encode($carried['data']));
		self::assertSame(['id' => $folder, 'name' => 'Comité'], $carried['data']['carryOver']['folder']);
	}

	public function testTheFoldersOfTheContractStartProtectedAndAnUpdateDoesNotProtectThemAgain(): void {
		self::teamFolder('Unidades/Subdirección', self::$direccion);
		$files = array_map(static fn (string $folder): int => self::put("$folder/inicio.txt", 'Pauta de inicio.'), [self::FOLDER, 'Unidades/Subdirección']);
		$beside = self::put(self::NEIGHBOUR . '/inicio.txt', 'Pauta de inicio.');
		self::protect(self::FOLDER, 'Unidades/Subdirección');
		self::index($files[0], false);
		self::index($files[1], false);
		self::index($beside);

		// Written as a path, it is the same folder.
		self::protect('/Unidades/Subdirección/');
		self::index($files[0]);
		self::index($files[1], false);

		self::protect();
		// What the app does by itself at an install and at an update.
		self::occ('maintenance:repair');
		self::index($files[1]);
	}

	/** Last: every document of the search held the tag. */
	public function testNoTextIsInTheLog(): void {
		self::assertSame([], self::logsHolding(self::$tag));
	}

	/** Writes the list of protected folders, as the installer does, and waits for the web server, which keeps app config in APCu for 3 seconds. */
	private static function protect(string ...$folders): void {
		self::occ('config:app:set', 'ia', 'protected_folders', '--type=array', '--value=' . json_encode($folders));
		$folder = self::file(self::$directora, self::FOLDER)['fileId'];
		$status = in_array(self::FOLDER, $folders, true) ? 422 : 200;
		// Each test asserts what follows from the list, so one that nothing reads fails there.
		for ($until = time() + 10; self::preview('folder', $folder)['status'] !== $status && time() < $until;) {
			sleep(1);
		}
	}

	/** @return array{status: int, data: mixed} what the directora is told of a Bulletin with the one Source $id */
	private static function preview(string $type, int $id): array {
		return self::ocs(self::$directora, 'POST', self::API . '/bulletins/preview', ['sources' => [['type' => $type, 'id' => (string)$id]], 'readers' => [self::$direccion]]);
	}

	/** Uploads $text, with the tag at its end, as the directora's file $name; its id. */
	private static function put(string $name, string $text): int {
		return self::upload(self::$directora, $name, "$text " . self::$tag);
	}

	/** @return array{action: int, reading: int} the automatic Reviews and the Readings in line, as «Estado» counts them */
	private static function waiting(string $admin): array {
		return array_intersect_key(self::estado($admin)['waiting'], ['action' => 0, 'reading' => 0]);
	}

	/** @return array<string, string> the state of each automatic Review the directora sees, by its document's name */
	private static function automatic(): array {
		$reviews = array_filter(self::ocs(self::$directora, 'GET', self::API . '/reviews')['data']['reviews'], static fn (array $review): bool => $review['origin'] === 'action');
		return array_column($reviews, 'state', 'name');
	}

	/**
	 * @param array<string, mixed> $edition
	 * @return list<string> the names of the documents $edition lists as new or changed
	 */
	private static function names(array $edition): array {
		$names = array_column($edition['changed'], 'name');
		sort($names);
		return $names;
	}
}
