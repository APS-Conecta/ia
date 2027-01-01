<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Tests\Seam;

use ZipArchive;

/**
 * The Document list (APS-Conecta/ia#321, ADR 0008): the documents of the team folders each person can open now, with their
 * type, team and date, and how many there are. A count is always the length of its list. And the correction of a type
 * (APS-Conecta/ia#323), which is the file's and not the index's, and the list as an Excel file (APS-Conecta/ia#324).
 */
final class DocumentListTest extends IndexTestCase {
	private const FARMACIA = 'Unidades/Farmacia';
	private const SOME = 'Unidades/SOME';
	private const EXCEL = self::DOCUMENT_LIST . '/file';
	private const HEADINGS = ['Nombre', 'Tipo', 'Equipo', 'Carpeta', 'Fecha'];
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
		self::sql('DELETE FROM *PREFIX*ia_corrected_types');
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
		self::assertSame([self::HEADINGS], self::sheet(self::downloaded(self::$medico, ['name' => $typed])));
		self::assertSame([], self::logsHolding($typed));
	}

	public function testTheExcelFileHasWhatTheFiltersLeaveItsPersonAndEveryNameAsItIs(): void {
		self::$put[] = 'Clínica/=1+1.docx';
		self::upload(self::$directora, 'Clínica/=1+1.docx', self::docx('', "ACTA DE REUNIÓN\nFecha: 12-11-2025\n" . self::$tag));
		self::put(self::FARMACIA . '/Protocolo & pauta <de riego>.txt', 'Sin fecha en el texto.', self::MAY);
		self::put('Clínica/2024.txt', 'Sin fecha en el texto.', self::FEBRUARY);
		// XML can't hold this character, and the whole file would be unreadable.
		self::put("Dirección/Informe\u{FFFF} de dotación.txt", 'Sin fecha en el texto.', self::MAY);
		// A sheet reads «_x0041_» as the code of an «A», so the file escapes its first «_».
		self::put('Clínica/plano_x0041_.txt', 'Sin fecha en el texto.', self::FEBRUARY);
		self::indexJob();

		// A date is the number of its day, counted as a sheet does: 45,422 is 10 May 2024.
		$formula = ['=1+1.docx', 'Actas', 'Clínica', 'Clínica', 45973];
		$riego = ['Protocolo & pauta <de riego>.txt', 'Protocolos', 'Farmacia', 'Unidades / Farmacia', 45422];
		$number = ['2024.txt', 'Otros', 'Clínica', 'Clínica', 44966];
		$code = ['plano_x005F_x0041_.txt', 'Otros', 'Clínica', 'Clínica', 44966];
		$his = self::downloaded(self::$medico);
		self::assertSame([self::HEADINGS, $formula, $riego, $number, $code], self::sheet($his));
		self::assertSame([self::HEADINGS, $formula, ['Informe de dotación.txt', 'Informes', 'Dirección', 'Dirección', 45422], $riego, $number, $code], self::sheet(self::downloaded(self::$directora)));
		$farmacia = array_column(self::documentList(self::$medico)['teams'], 'id', 'name')['Farmacia'];
		self::assertSame([self::HEADINGS, $riego], self::sheet(self::downloaded(self::$medico, ['type' => 'protocolo', 'team' => $farmacia, 'year' => 2024, 'name' => 'RIEGO'])));

		// The suite's reader opens it too, and finds the names.
		self::$put[] = 'Clínica/Documentos.xlsx';
		self::index(self::upload(self::$directora, 'Clínica/Documentos.xlsx', $his));
		foreach ([$formula, $riego, $number] as [$name]) {
			self::assertNotSame([], self::stored($name), $name);
		}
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
		$rows = self::sheet(self::downloaded(self::$directora));
		self::assertSame(['Acta.txt', 'Actas', 'Clínica', 'Clínica'], array_slice($rows[1], 0, 4));
		self::assertCount(2, $rows, 'the Excel file names none of them');
	}

	public function testACountQuestionHasTheNumberOfTheListAndOfTheExcelFile(): void {
		self::teamFolder(self::SOME, self::$personal);
		self::put('Clínica/Acta de marzo.txt', 'Fecha: 12-03-2026');
		self::put('Clínica/Acta de mayo.txt', 'Fecha: 08-05-2026');
		self::put('Clínica/Acta de otro año.txt', 'Fecha: 12-11-2025');
		$corrected = self::put('Clínica/Reunión de junio.txt', 'Fecha: 03-06-2026');
		self::put(self::SOME . '/Acta de admisión.txt', 'Fecha: 09-02-2026');
		self::put(self::FARMACIA . '/Acta de bodega.txt', 'Fecha: 10-02-2026');
		self::put('Dirección/Acta reservada.txt', 'Fecha: 01-12-2026');
		self::indexJob();
		self::asDelegatedAdmin(self::$direccion, static fn () => self::assertSame(200, self::correctType(self::$directora, $corrected, 'acta')['status']));
		self::protectedFolders(self::FARMACIA);
		// The web server keeps app config for some seconds.
		self::until(static fn (): bool => self::documentList(self::$medico)['count'] === 5, 'the folder is protected');

		foreach ([
			[self::$medico, null, ['Clínica' => 3, 'SOME' => 1]],
			[self::$directora, null, ['Clínica' => 3, 'Dirección' => 1, 'SOME' => 1]],
			[self::$medico, [self::SOME], ['SOME' => 1]],
			[self::$directora, [self::SOME, 'Dirección'], ['Dirección' => 1, 'SOME' => 1]],
		] as [$person, $picked, $teams]) {
			$folders = $picked === null ? null : array_map(self::id(...), $picked);
			$question = self::asked($person, '¿Cuántas actas hay de 2026?', folders: $folders);
			$filters = ['type' => 'acta', 'year' => 2026] + ($folders === null ? [] : ['folders' => $folders]);
			$list = self::documentList($person, $filters);
			$number = array_sum($teams);
			self::assertSame([$number, $number, $number], [$question['count']['total'], $list['count'], count($list['documents'])]);
			self::assertSame([$teams, $teams], [array_column($question['count']['teams'], 'count', 'name'), array_column($list['teams'], 'count', 'name')]);
			self::assertCount($number + 1, self::sheet(self::downloaded($person, $filters)), 'a row for each, and the headings');
			self::assertSame($list['leftOut'], $question['leftOut']);
			self::assertContains(self::FARMACIA, $question['leftOut']);
		}
	}

	public function testTheFoldersPickedAreListedAloneAndOneThatIsNotTheirsLeavesNothingWithoutAWord(): void {
		self::put('Clínica/Acta.txt', 'Fecha: 12-03-2026');
		self::put(self::FARMACIA . '/Protocolo.txt', 'Fecha: 12-11-2025');
		self::put('Dirección/Informe.txt', 'Fecha: 10-05-2024');
		self::indexJob();
		$farmacia = self::id(self::FARMACIA);
		$list = self::documentList(self::$medico, ['folders' => [$farmacia]]);
		self::assertSame([1, 1, ['protocolo' => 1]], [$list['count'], $list['ofAnyType'], array_filter($list['types'])]);
		self::assertSame([[['id' => $farmacia, 'name' => 'Farmacia', 'count' => 1]], [['year' => 2025, 'count' => 1]]], [$list['teams'], $list['years']]);
		self::assertSame(['Protocolo.txt'], array_column($list['documents'], 'name'));
		self::assertSame($list, self::documentList(self::$medico, ['folders' => [$farmacia, self::id('Dirección'), 2147483647]]));
		foreach ([['folders' => []], ['folders' => [self::id('Dirección')]], ['folders' => [$farmacia], 'team' => self::id('Clínica')]] as $filters) {
			$none = self::documentList(self::$medico, $filters);
			self::assertSame([0, []], [$none['count'], $none['documents']]);
			self::assertSame([self::HEADINGS], self::sheet(self::downloaded(self::$medico, $filters)));
		}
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

	public function testACorrectedTypeIsTheFilesThroughChangesAnotherNameAndANewIndex(): void {
		$file = self::put('Clínica/Reunión 3 de diciembre.txt', 'Temas tratados.');
		self::put('Clínica/Protocolo de caídas.txt', 'Sin fecha en el texto.');
		self::indexJob();
		self::assertSame([['otro', false], ['protocolo' => 1, 'otro' => 1]], self::typed(self::$medico, $file));

		self::asDelegatedAdmin(self::$direccion, static function () use ($file): void {
			self::assertSame(['status' => 200, 'data' => ['before' => null]], self::correctType(self::$directora, $file, 'acta'));
			foreach ([self::$directora, self::$medico] as $person) {
				self::assertSame([['acta', true], ['acta' => 1, 'protocolo' => 1]], self::typed($person, $file));
				self::assertEachCountIsItsLists($person);
			}
			self::assertSame([$file], array_column(self::documentList(self::$medico, ['type' => 'acta'])['documents'], 'fileId'));
			self::assertSame([['Nombre', 'Tipo'], ['Reunión 3 de diciembre.txt', 'Actas']], array_map(static fn (array $row): array => array_slice($row, 0, 2), self::sheet(self::downloaded(self::$medico, ['type' => 'acta']))));

			// Another text, another name and another team: the rules say «informe» from then on.
			self::upload(self::$directora, 'Clínica/Reunión 3 de diciembre.txt', 'PROTOCOLO DE RIEGO');
			self::transfer(self::$directora, 'MOVE', 'Clínica/Reunión 3 de diciembre.txt', self::FARMACIA . '/Informe de gestión.txt');
			self::$put[0] = self::FARMACIA . '/Informe de gestión.txt';
			$acta = [['acta', true], ['acta' => 1, 'protocolo' => 1]];
			self::assertSame($acta, self::typed(self::$medico, $file), 'at once');
			self::indexJob();
			self::assertSame($acta, self::typed(self::$medico, $file), 'once it is read');
			self::emptied();
			self::atNight();
			self::assertSame($acta, self::typed(self::$medico, $file), 'with the index built again');

			self::assertSame(['before' => 'acta'], self::correctType(self::$directora, $file, 'protocolo')['data']);
			self::assertSame(['before' => 'protocolo'], self::correctType(self::$directora, $file, 'acta')['data'], 'undone');
			self::assertSame($acta, self::typed(self::$medico, $file));
			self::assertSame(['before' => 'acta'], self::correctType(self::$directora, $file, null)['data']);
			self::assertSame([['informe', false], ['protocolo' => 1, 'informe' => 1]], self::typed(self::$medico, $file), 'what the rules say');
			self::assertSame(['before' => null], self::correctType(self::$directora, $file, null)['data'], 'there was none to take back');

			// What the rules say today is a correction too.
			self::correctType(self::$directora, $file, 'informe');
			self::transfer(self::$directora, 'MOVE', self::$put[0], self::FARMACIA . '/Acta 3.txt');
			self::$put[0] = self::FARMACIA . '/Acta 3.txt';
			self::indexJob();
			self::assertSame([['informe', true], ['protocolo' => 1, 'informe' => 1]], self::typed(self::$medico, $file));
		});
	}

	public function testOnlyWhoAdministersIaCorrectsATypeAndOnlyOfADocumentOnTheirList(): void {
		$file = self::put('Clínica/Acta.txt', 'Acta de equipo.');
		$others = [
			'of a folder he can\'t open' => [self::$medico, self::put('Dirección/Acta.txt', 'Acta de equipo.')],
			'of Recursos Humanos, which she can open' => [self::$directora, self::put('Unidades/Recursos Humanos/Acta.txt', 'Acta de equipo.')],
			'of a protected folder, which he can open' => [self::$medico, self::put(self::FARMACIA . '/Acta.txt', 'Acta de equipo.')],
			'of a format «IA» doesn\'t read' => [self::$medico, self::put('Clínica/Acta.json', '{}')],
			'his own' => [self::$medico, self::upload(self::$medico, 'Acta.txt', 'Acta de equipo.')],
			'the folder itself' => [self::$medico, self::$folders['Clínica']],
			'no file' => [self::$medico, PHP_INT_MAX],
		];
		self::indexJob();
		self::protectedFolders(self::FARMACIA);
		self::until(static fn (): bool => self::documentList(self::$medico)['count'] === 1, 'the folder is protected');

		self::assertSame(403, self::correctType(self::$medico, $file, 'informe')['status'], 'he only uses «IA»');
		self::asDelegatedAdmin(self::$personal, static function () use ($file, $others): void {
			foreach ($others as $which => [$person, $other]) {
				self::assertSame(['status' => 404, 'data' => ['message' => 'No encontramos ese documento, o ya no puedes abrirlo.']], self::correctType($person, $other, 'informe'), $which);
			}
			self::assertSame(['status' => 422, 'data' => ['message' => 'Ese tipo de documento no existe.']], self::correctType(self::$medico, $file, 'minuta'));
			self::assertSame([], self::rows('ia_corrected_types'), 'a refusal keeps nothing');
			self::assertSame(200, self::correctType(self::$medico, $file, 'informe')['status']);
		});
		self::assertSame([['informe', true], ['acta' => 1, 'informe' => 1]], self::typed(self::$directora, $file));
	}

	public function testACorrectedTypeWaitsForAFileThatCanComeBackAndGoesWithOneThatIsGone(): void {
		$unread = self::put('Clínica/Res. Ex. N° 45.pdf', self::fixture('protegido.pdf'));
		$protected = self::put(self::FARMACIA . '/doc1.txt', 'Temas tratados.');
		$format = self::put('Clínica/doc2.txt', 'Temas tratados.');
		$trashed = self::uploadTagged('Clínica/doc3.txt', 'Temas tratados.');
		$gone = self::uploadTagged('Clínica/doc4.txt', 'Temas tratados.');
		self::indexJob();
		$files = [$unread, $protected, $format, $trashed, $gone];
		$stay = array_slice($files, 0, 4);
		self::asDelegatedAdmin(self::$direccion, static function () use ($files): void {
			foreach ($files as $file) {
				self::assertSame(200, self::correctType(self::$directora, $file, 'acta')['status']);
			}
		});
		self::migrate('000400Date20270101010000');
		self::assertSame([['acta', true], ['acta' => 5]], self::typed(self::$medico, $unread), 'an Unread file too, and an upgrade over them keeps them');

		self::protectedFolders(self::FARMACIA);
		self::transfer(self::$directora, 'MOVE', 'Clínica/doc2.txt', 'Clínica/doc2.json');
		self::remove(self::$directora, 'Clínica/doc3.txt');
		self::remove(self::$directora, 'Clínica/doc4.txt');
		self::atNight();
		self::assertEqualsCanonicalizing($files, self::corrected(), 'all of them can come back');
		self::erased(self::$directora, 'doc4.txt');
		self::atNight();
		self::assertEqualsCanonicalizing($stay, self::corrected());

		self::occ('config:app:delete', 'ia', 'protected_folders');
		self::transfer(self::$directora, 'MOVE', 'Clínica/doc2.json', 'Clínica/doc2.txt');
		self::restored(self::$directora, 'doc3.txt');
		self::$put[] = 'Clínica/doc3.txt';
		self::atNight();
		self::until(static fn (): bool => self::documentList(self::$medico)['count'] === 4, 'they are back');
		foreach ($stay as $file) {
			self::assertSame([['acta', true], ['acta' => 4]], self::typed(self::$medico, $file));
		}
	}

	public function testWhatCannotBeListedSaysSo(): void {
		self::put('Clínica/Acta.txt', 'Acta de equipo.');
		self::put('Dirección/Acta.txt', 'Acta de equipo.');
		self::indexJob();
		$answer = static fn (array $filters = [], string $path = self::DOCUMENT_LIST): array => self::ocs(self::$medico, 'POST', $path, $filters);
		foreach ([self::DOCUMENT_LIST, self::EXCEL] as $path) {
			self::assertSame(['status' => 422, 'data' => ['message' => 'Ese tipo de documento no existe.']], $answer(['type' => 'minuta'], $path));
		}
		// A team they can't open is as one that doesn't exist.
		$direccion = self::documentList(self::$directora)['teams'][1];
		self::assertSame('Dirección', $direccion['name']);
		$none = self::documentList(self::$medico, ['team' => 2147483647]);
		self::assertSame([0, []], [$none['count'], $none['documents']]);
		self::assertSame($none, self::documentList(self::$medico, ['team' => $direccion['id']]));
		self::assertSame(self::documentList(self::$medico), self::documentList(self::$medico, ['offset' => -1]));

		self::emptied();
		foreach ([self::DOCUMENT_LIST, self::EXCEL] as $path) {
			self::assertSame(['status' => 503, 'data' => ['message' => '«IA» todavía no ha leído los documentos. Prueba de nuevo más tarde.']], $answer(path: $path));
		}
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

		// A Topic of several Count questions reads the list once for them all.
		$topic = self::asked(self::$medico, '¿Cuántas actas hay?')['id'];
		for ($followUp = 0; $followUp < 5; $followUp++) {
			self::asked(self::$medico, '¿Cuántas actas hay de 2024?', $topic);
		}
		$asked = microtime(true);
		$questions = self::ocs(self::$medico, 'GET', self::TOPICS . "/$topic")['data']['questions'];
		$took = microtime(true) - $asked;
		fwrite(STDERR, sprintf("\n%d Count questions opened in %.2f s\n", count($questions), $took));
		self::assertSame(array_fill(0, 6, $his['types']['acta']), array_column(array_column($questions, 'count'), 'total'));
		self::assertLessThan(self::IN_TIME, $took);

		// The name is looked for in all of them, not in a part: «Acta 5-7.txt», «Acta 15-7.txt», to «Acta 95-7.txt».
		self::assertSame(self::VOLUMES / 10, self::documentList(self::$directora, ['name' => 'acta 5-7'])['count']);

		$parts = array_map(static fn (int $offset): array => array_column(self::documentList(self::$medico, ['offset' => $offset])['documents'], 'fileId'), [0, 50, $his['count'] - 1, $his['count']]);
		self::assertSame([50, 50, 1, 0], array_map(count(...), $parts));
		self::assertCount(101, array_unique(array_merge(...$parts)));

		// The Excel file has all of them, in the order of the list: «Acta 17-10.txt» is one of 11 in each of 10 folders, 9 for him.
		self::assertCount($his['count'] + 1, self::sheet(self::downloaded(self::$medico)));
		foreach ([[self::$medico, 99], [self::$directora, 110]] as [$person, $count]) {
			$listed = array_merge(...array_map(static fn (int $offset): array => array_column(self::documentList($person, ['name' => '7-1', 'offset' => $offset])['documents'], 'name'), [0, 50, 100]));
			self::assertCount($count, $listed);
			self::assertSame(['Nombre', ...$listed], array_column(self::sheet(self::downloaded($person, ['name' => '7-1'])), 0));
		}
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

	/** @return array{status: int, data: mixed} what $person is answered when they say that the document $file is of $type, or of none with null */
	private static function correctType(string $person, int $file, ?string $type): array {
		return self::ocs($person, 'PUT', self::TYPE_OF . $file, ['type' => $type]);
	}

	/** @return array{array{string, bool}, array<string, int>} the type of the document $file as $person lists it and whether it was corrected, and how many of each type there are */
	private static function typed(string $person, int $file): array {
		$list = self::documentList($person);
		$document = array_column($list['documents'], null, 'fileId')[$file];
		return [[$document['type'], $document['corrected']], array_filter($list['types'])];
	}

	/**
	 * @param array<string, int|string|list<int>> $filters
	 * @return string the Excel file of what $filters leave $person of the Document list
	 */
	private static function downloaded(string $person, array $filters = []): string {
		[$status, $file, $type] = self::http($person, 'POST', self::BASE . self::EXCEL, ['OCS-APIRequest: true', 'Accept: application/json', 'Content-Type: application/json'], json_encode($filters));
		self::assertSame([200, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'], [$status, $type]);
		return $file;
	}

	/** @return list<list<string|int>> the cells of each row of the sheet in the Excel file $file: a string for a text, a number for a date */
	private static function sheet(string $file): array {
		$path = tempnam(sys_get_temp_dir(), 'xlsx');
		file_put_contents($path, $file);
		$zip = new ZipArchive();
		self::assertTrue($zip->open($path));
		$xml = (string)$zip->getFromName('xl/worksheets/sheet1.xml');
		$styles = simplexml_load_string((string)$zip->getFromName('xl/styles.xml'));
		$zip->close();
		unlink($path);
		self::assertStringNotContainsString('<f', $xml, 'no formula');
		$rows = [];
		foreach (simplexml_load_string($xml)->sheetData->row as $row) {
			$cells = [];
			foreach ($row->c as $cell) {
				if ((string)$cell['t'] === 'inlineStr') {
					$cells[] = (string)$cell->is->t;
				} else {
					self::assertSame((string)$styles->numFmts->numFmt['numFmtId'], (string)$styles->cellXfs->xf[(int)$cell['s']]['numFmtId']);
					self::assertSame('dd-mm-yyyy', (string)$styles->numFmts->numFmt['formatCode']);
					$cells[] = (int)$cell->v;
				}
			}
			$rows[] = $cells;
		}
		return $rows;
	}

	/** @return list<int> the files whose corrected type is kept */
	private static function corrected(): array {
		return array_map(intval(...), array_column(self::rows('ia_corrected_types'), 'file_id'));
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
