<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Tests\Seam;

/**
 * The Document list (APS-Conecta/ia#321, ADR 0008): the documents of the team folders each person can open now, with their
 * type, team and date, and how many there are. A count is always the length of its list.
 */
final class DocumentListTest extends IndexTestCase {
	private const FARMACIA = 'Unidades/Farmacia';
	/** The files' own dates: 10 May 2024 and 9 February 2023, at noon in Chile. */
	private const MAY = 1715356800;
	private const FEBRUARY = 1675954800;
	/** Folders and documents in each, 3,000 in all, and the seconds in which they are counted (spec ia#309). */
	private const VOLUMES = 100;
	private const IN_EACH = 30;
	private const IN_TIME = 5;

	/** @var list<string> what a test put in the team folders, as the directora sees it, which leaves with it */
	private static array $put = [];

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		self::teamFolder(self::FARMACIA, self::$personal);
	}

	protected function setUp(): void {
		parent::setUp();
		self::offHoursLater();
		// What earlier tests, of other classes too, left in line.
		self::sql('DELETE FROM *PREFIX*ia_index_files');
	}

	protected function tearDown(): void {
		array_map(static fn (string $path) => self::remove(self::$directora, $path), self::$put);
		self::$put = [];
		self::occExit([], 'config:app:delete', 'ia', 'protected_folders');
	}

	public function testEachPersonCountsAndListsTheDocumentsTheyCanOpen(): void {
		$name = 'Acta ' . bin2hex(random_bytes(4));
		self::folder(self::$directora, 'Clínica/Cerrada');
		self::$put[] = 'Clínica/Cerrada';
		self::keptFromHim('Cerrada');
		self::put("Clínica/$name.txt", 'Sin fecha en el texto.', self::MAY);
		self::put('Clínica/doc001.txt', "CENTRO DE SALUD LOS AROMOS\nACTA DE REUNIÓN N° 5\nFecha: 12-11-2025");
		self::put('Clínica/Res. Ex. N° 45.pdf', self::fixture('protegido.pdf'), self::FEBRUARY);
		self::put('Clínica/Acta en otro formato.json', '{}');
		self::upload(self::$directora, 'Clínica/Cerrada/Protocolo de caídas.txt', 'Sin fecha en el texto.', self::MAY);
		self::put(self::FARMACIA . '/Prot. cadena de frío v3 FINAL.txt', 'Sin fecha en el texto.', self::MAY);
		self::put('Dirección/Informe de dotación.txt', 'Sin fecha en el texto.', self::MAY);
		self::put('Unidades/Recursos Humanos/Acta de personal.txt', 'Sin fecha en el texto.');
		// His by a share, and hers alone: no list has either.
		self::shareWithPerson(self::$directora, '/Dirección/Informe de dotación.txt', self::$medico);
		self::uploadTagged('Acta personal.txt', 'Sin fecha en el texto.');
		self::indexJob();
		self::put('Clínica/Acta que espera.txt', 'Sin fecha en el texto.');

		$his = [
			"$name.txt" => ['/Clínica', 'acta', 'Clínica', '2024-05-10'],
			'Prot. cadena de frío v3 FINAL.txt' => ['/' . self::FARMACIA, 'protocolo', 'Farmacia', '2024-05-10'],
			'Res. Ex. N° 45.pdf' => ['/Clínica', 'resolucion', 'Clínica', '2023-02-09'],
			'doc001.txt' => ['/Clínica', 'acta', 'Clínica', '2025-11-12'],
		];
		$hers = $his + [
			'Informe de dotación.txt' => ['/Dirección', 'informe', 'Dirección', '2024-05-10'],
			'Protocolo de caídas.txt' => ['/Clínica/Cerrada', 'protocolo', 'Clínica', '2024-05-10'],
		];
		foreach ([[self::$medico, $his, ['Clínica' => 3, 'Farmacia' => 1]], [self::$directora, $hers, ['Clínica' => 4, 'Dirección' => 1, 'Farmacia' => 1]]] as [$person, $documents, $teams]) {
			ksort($documents);
			self::assertSame($documents, self::seen($person));
			$all = self::documentList($person);
			self::assertSame(count($documents), $all['count']);
			self::assertSame($teams, array_column($all['teams'], 'count', 'name'));
			self::assertSame([2025, 2024, 2023], array_column($all['years'], 'year'));
			self::assertSame(['doc001.txt', 'Res. Ex. N° 45.pdf'], [$all['documents'][0]['name'], $all['documents'][$all['count'] - 1]['name']], 'the newest first');
			self::assertEachCountIsItsLists($person);
		}

		// Two filters at once, and what each leaves for the other to pick from.
		$some = self::documentList(self::$medico, ['type' => 'acta', 'year' => 2025]);
		self::assertSame(['doc001.txt'], array_column($some['documents'], 'name'));
		self::assertSame([1, 1, 0], [$some['count'], $some['types']['acta'], $some['types']['protocolo']]);
		self::assertSame(['Clínica' => 1, 'Farmacia' => 0], array_column($some['teams'], 'count', 'name'));
		self::assertSame([2025 => 1, 2024 => 1, 2023 => 0], array_column($some['years'], 'count', 'year'));

		// The index and the log don't hold the name; in the address of its upload, which Nextcloud logs, its space is «%20».
		$held = json_encode(self::elastic('POST', 'ia-passages-*/_search', ['size' => 100]), JSON_UNESCAPED_UNICODE);
		self::assertStringContainsString('CENTRO DE SALUD LOS AROMOS', $held);
		self::assertStringNotContainsString($name, $held);
		self::assertSame([], self::logsHolding($name));
	}

	public function testTheNameIsLookedForWithoutCapitalsNorAccentsAndTheCountsFollowIt(): void {
		foreach (['Clínica/Acta de REUNIÓN clínica.txt', 'Clínica/acta_reunion de enfermería.txt', 'Clínica/Protocolo de reunión.txt', self::FARMACIA . '/Acta de bodega.txt', 'Dirección/Acta de reunión de Dirección.txt'] as $path) {
			self::put($path, 'Sin fecha en el texto.', self::MAY);
		}
		self::indexJob();
		$actas = ['Acta de REUNIÓN clínica.txt', 'acta_reunion de enfermería.txt'];
		// Whole words or parts of them, in any order; an accent can also come apart from its letter.
		foreach (['reunion ACTA', ' Actá  reun ', "acta reunio\u{301}n"] as $name) {
			$list = self::documentList(self::$medico, ['name' => $name]);
			self::assertSame([2, 2], [$list['count'], $list['ofAnyType']], $name);
			self::assertSame($actas, array_column($list['documents'], 'name'), $name);
			self::assertSame(['acta' => 2], array_filter($list['types']), $name);
			self::assertSame(['Clínica' => 2, 'Farmacia' => 0], array_column($list['teams'], 'count', 'name'), $name);
			self::assertSame([['year' => 2024, 'count' => 2]], $list['years'], $name);
		}
		$both = self::documentList(self::$medico, ['name' => 'reunión', 'type' => 'protocolo']);
		self::assertSame([1, 3, 2], [$both['count'], $both['ofAnyType'], $both['types']['acta']]);
		self::assertSame(3, self::documentList(self::$directora, ['name' => 'reunion', 'type' => 'acta'])['count'], 'she opens one more');
		self::assertSame(self::documentList(self::$medico), self::documentList(self::$medico, ['name' => ' ']));

		$typed = 'zafiro' . bin2hex(random_bytes(4));
		$none = self::documentList(self::$medico, ['name' => $typed]);
		self::assertSame([0, 0, []], [$none['count'], $none['ofAnyType'], $none['documents']]);
		self::assertSame([], self::logsHolding($typed));
	}

	public function testTheListTellsTheProtectedFoldersThatItsPersonCanOpenWhateverItsFilters(): void {
		self::put('Clínica/Acta.txt', 'Acta de equipo.');
		self::put(self::FARMACIA . '/Acta.txt', 'Acta de equipo.');
		self::put('Dirección/Acta.txt', 'Acta de equipo.');
		self::indexJob();
		self::assertSame([], self::documentList(self::$medico)['leftOut']);

		self::protectedFolders(self::FARMACIA, 'Dirección');
		// The web server keeps app config for some seconds.
		self::until(static fn (): bool => self::documentList(self::$medico)['count'] === 1, 'the folders are protected');
		foreach ([[], ['type' => 'informe'], ['name' => 'nada']] as $filters) {
			$his = self::documentList(self::$medico, $filters);
			self::assertSame([self::FARMACIA], $his['leftOut']);
			self::assertStringNotContainsString('Dirección', json_encode($his, JSON_UNESCAPED_UNICODE), 'nothing of what he can\'t open');
		}
		$hers = self::documentList(self::$directora);
		self::assertSame(['Dirección', self::FARMACIA, 'Unidades/Recursos Humanos'], $hers['leftOut']);
		self::assertSame(['Clínica' => 1], array_column($hers['teams'], 'count', 'name'));
	}

	public function testADocumentThatIsDeletedMovedOrProtectedLeavesTheCountAndTheListAtOnce(): void {
		self::folder(self::$directora, 'Clínica/Carpeta');
		foreach (['Clínica/Acta uno.txt', 'Clínica/Acta dos.txt', 'Clínica/Acta tres.txt', 'Clínica/Carpeta/Acta cuatro.txt'] as $path) {
			self::uploadTagged($path, 'Acta de equipo.');
		}
		self::put(self::FARMACIA . '/Acta cinco.txt', 'Acta de equipo.');
		self::indexJob();
		foreach ([self::$medico, self::$directora] as $person) {
			self::assertSame(5, self::documentList($person)['types']['acta']);
		}

		self::remove(self::$directora, 'Clínica/Acta uno.txt');
		self::transfer(self::$directora, 'MOVE', 'Clínica/Acta dos.txt', 'Dirección/Acta dos.txt');
		self::transfer(self::$directora, 'MOVE', 'Clínica/Acta tres.txt', 'Unidades/Recursos Humanos/Acta tres.txt');
		self::transfer(self::$directora, 'MOVE', 'Clínica/Carpeta', 'Carpeta');
		array_push(self::$put, 'Dirección/Acta dos.txt', 'Unidades/Recursos Humanos/Acta tres.txt');
		self::protectedFolders(self::FARMACIA);
		// The web server keeps app config for some seconds.
		self::until(static fn (): bool => self::documentList(self::$medico)['count'] === 0, 'the folder is protected');
		$left = static function (string $when): void {
			$his = self::documentList(self::$medico);
			self::assertSame([0, 0, [], [], []], [$his['count'], array_sum($his['types']), $his['teams'], $his['years'], $his['documents']], $when);
			self::assertSame(['Dirección' => 1], array_column(self::documentList(self::$directora)['teams'], 'count', 'name'), $when);
			self::assertSame(['Acta dos.txt'], array_keys(self::seen(self::$directora)), $when);
			self::assertEachCountIsItsLists(self::$directora);
		};
		$left('at once');
		self::indexJob();
		$left('after the next turn');
	}

	public function testWhatIaDoesNotReadInsideATeamFolderIsNotListedWithIt(): void {
		// A team folder inside another's is its own team's.
		self::teamFolder('Clínica/Vacunatorio', self::$personal);
		self::put('Clínica/Vacunatorio/Acta de vacunas.txt', 'Acta de equipo.');
		self::folder(self::$directora, 'Clínica/Comité');
		self::uploadTagged('Clínica/Comité/Acta del comité.txt', 'Acta de equipo.');
		self::$put[] = 'Clínica/Comité';
		self::indexJob();
		self::assertSame(['Clínica' => 1, 'Vacunatorio' => 1], array_column(self::documentList(self::$medico)['teams'], 'count', 'name'));

		self::protectedFolders('Clínica/Vacunatorio');
		self::until(static fn (): bool => self::documentList(self::$medico)['count'] === 1, 'the folder inside is protected');
		self::assertSame(['Acta del comité.txt'], array_keys(self::seen(self::$medico)));

		// Shared with someone who has it where «Recursos Humanos» goes, the search reads it for nobody, nor does the list.
		self::assertCount(1, self::found(self::$medico, 'equipo'));
		$guest = self::person();
		self::shareWithPerson(self::$directora, '/Clínica/Comité', $guest);
		self::folder($guest, 'Unidades');
		self::transfer($guest, 'MOVE', 'Comité', 'Unidades/Recursos Humanos');
		self::file($guest, 'Unidades/Recursos Humanos/Acta del comité.txt');
		self::assertSame([], self::found(self::$medico, 'equipo'));
		self::assertSame(0, self::documentList(self::$medico)['count']);
	}

	public function testAChangedDocumentKeepsItsPlaceUntilItIsReadAgain(): void {
		self::put('Clínica/doc002.txt', "ACTA DE REUNIÓN\nFecha: 12-11-2025");
		self::put('Clínica/Oficio 3.pdf', self::fixture('protegido.pdf'), self::MAY);
		self::indexJob();
		self::upload(self::$directora, 'Clínica/doc002.txt', "PROTOCOLO DE RIEGO\nFecha: 01-02-2024");
		self::transfer(self::$directora, 'MOVE', 'Clínica/Oficio 3.pdf', 'Clínica/Informe 3.pdf');
		self::$put[1] = 'Clínica/Informe 3.pdf';
		$unread = ['/Clínica', 'informe', 'Clínica', '2024-05-10'];
		self::assertSame(['Informe 3.pdf' => $unread, 'doc002.txt' => ['/Clínica', 'acta', 'Clínica', '2025-11-12']], self::seen(self::$medico));
		self::indexJob();
		self::assertSame(['Informe 3.pdf' => $unread, 'doc002.txt' => ['/Clínica', 'protocolo', 'Clínica', '2024-02-01']], self::seen(self::$medico));
	}

	public function testWhatCannotBeListedSaysSo(): void {
		self::put('Clínica/Acta.txt', 'Acta de equipo.');
		self::put('Dirección/Acta.txt', 'Acta de equipo.');
		self::indexJob();
		$answer = static fn (array $filters = []): array => self::ocs(self::$medico, 'POST', self::DOCUMENT_LIST, $filters);
		self::assertSame(['status' => 422, 'data' => ['message' => 'Ese tipo de documento no existe.']], $answer(['type' => 'minuta']));
		// A team they can't open is as one that doesn't exist.
		$direccion = self::documentList(self::$directora)['teams'][1];
		self::assertSame('Dirección', $direccion['name']);
		$none = self::documentList(self::$medico, ['team' => 2147483647]);
		self::assertSame([0, []], [$none['count'], $none['documents']]);
		self::assertSame($none, self::documentList(self::$medico, ['team' => $direccion['id']]));
		self::assertSame(self::documentList(self::$medico), self::documentList(self::$medico, ['offset' => -1]));

		self::emptied();
		self::assertSame(['status' => 503, 'data' => ['message' => '«IA» todavía no ha leído los documentos. Prueba de nuevo más tarde.']], $answer());
		try {
			self::elasticAt('http://' . self::NOWHERE);
			// The web server keeps app config for some seconds.
			self::until(static fn (): bool => $answer() === ['status' => 503, 'data' => ['message' => 'La búsqueda de la suite no responde. Prueba de nuevo más tarde.']], 'the list says that Elasticsearch is down');
		} finally {
			self::elasticAt(self::$elastic);
		}
		self::until(static fn (): bool => !str_starts_with($answer()['data']['message'], 'La búsqueda'), 'it is back');
	}

	public function testThreeThousandDocumentsAreCountedInTimeAndListedInParts(): void {
		$model = self::put('Clínica/Informe.txt', 'Informe de gestión.', self::MAY);
		self::indexJob();
		// Real files, found by a scan, and in the index as copies of one that was read: reading each would take minutes.
		$clinica = (string)self::$folders['Clínica'];
		$files = trim(self::occ('config:system:get', 'datadirectory')) . "/__groupfolders/$clinica/files";
		for ($volume = 0; $volume < self::VOLUMES; $volume++) {
			mkdir("$files/tomos/$volume", recursive: true);
			for ($number = 0; $number < self::IN_EACH; $number++) {
				file_put_contents("$files/tomos/$volume/Acta $volume-$number.txt", 'Acta de equipo.');
			}
		}
		self::$put[] = 'Clínica/tomos';
		self::occ('groupfolders:scan', $clinica);
		['_index' => $index, '_source' => $read] = self::elastic('POST', 'ia-passages-*/_search', ['query' => ['term' => ['file' => $model]]])['hits']['hits'][0];
		$copies = '';
		foreach (self::sql("SELECT fileid FROM *PREFIX*filecache WHERE path LIKE '%tomos/%/Acta %.txt'") as ['fileid' => $file]) {
			$copies .= json_encode(['index' => ['_id' => "$file-0"]]) . "\n" . json_encode(['file' => (int)$file, 'type' => 'acta'] + $read) . "\n";
		}
		self::assertFalse(self::elastic('POST', "$index/_bulk?refresh=true", $copies)['errors']);
		self::keptFromHim('tomos/7');

		$asked = microtime(true);
		$his = self::documentList(self::$medico);
		$took = microtime(true) - $asked;
		fwrite(STDERR, sprintf("\n%d documents counted in %.2f s\n", $his['count'], $took));
		self::assertSame(['acta' => (self::VOLUMES - 1) * self::IN_EACH, 'informe' => 1], array_filter($his['types']));
		self::assertSame(self::VOLUMES * self::IN_EACH, self::documentList(self::$directora)['types']['acta']);
		self::assertLessThan(self::IN_TIME, $took);

		// The name is looked for in all of them, not in a part: «Acta 5-7.txt», «Acta 15-7.txt», to «Acta 95-7.txt».
		self::assertSame(self::VOLUMES / 10, self::documentList(self::$directora, ['name' => 'acta 5-7'])['count']);

		$parts = array_map(static fn (int $offset): array => array_column(self::documentList(self::$medico, ['offset' => $offset])['documents'], 'fileId'), [0, 50, $his['count'] - 1, $his['count']]);
		self::assertSame([50, 50, 1, 0], array_map(count(...), $parts));
		self::assertCount(101, array_unique(array_merge(...$parts)));
	}

	/** Last: every text of this class held the tag. */
	public function testNoTextIsInTheLog(): void {
		self::assertSame([], self::logsHolding(self::$tag));
	}

	/** Uploads $text, with the tag at its end, as the directora's file $path until the test ends; its id. */
	private static function put(string $path, string $text, ?int $modified = null): int {
		self::$put[] = $path;
		return self::upload(self::$directora, $path, "$text\n" . self::$tag, $modified);
	}

	/** @return array<string, array{string, string, string, string}> the folder, type, team and date of each document $person lists, by its name */
	private static function seen(string $person): array {
		$seen = [];
		foreach (self::documentList($person)['documents'] as $document) {
			$seen[$document['name']] = [$document['folder'], $document['type'], $document['team']['name'], $document['date']];
		}
		ksort($seen);
		return $seen;
	}

	/** Asserts that each number $person is given is the length of the list that its filter gives. */
	private static function assertEachCountIsItsLists(string $person): void {
		$all = self::documentList($person);
		self::assertCount($all['count'], $all['documents']);
		foreach (['type' => $all['types'], 'team' => array_column($all['teams'], 'count', 'id'), 'year' => array_column($all['years'], 'count', 'year')] as $filter => $counts) {
			self::assertSame($all['count'], array_sum($counts), $filter);
			foreach ($counts as $value => $count) {
				$list = self::documentList($person, [$filter => $value]);
				self::assertSame([$count, $count], [$list['count'], count($list['documents'])], "$filter $value");
				self::assertSame($filter === 'type' ? $all['count'] : $count, $list['ofAnyType'], "$filter $value, of any type");
			}
		}
	}
}
