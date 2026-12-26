<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Tests\Seam;

/**
 * «Buscar en documentos» (APS-Conecta/ia#210, ADR 0008): `occ ia:index` puts the suite's documents in the index, and a
 * question answers each person with passages of what they can open now, and with no sign of the rest. «Leer aquí» gives
 * the text around one under the same check (APS-Conecta/ia#211). What «by nobody» and «not in the index» promise is
 * looked for in the index too, asked of Elasticsearch itself.
 */
final class SearchTest extends SeamTestCase {
	private const SEARCH = '/apps/ia/api/v1/search';
	/** 12 March 2026, noon in Chile and in UTC. */
	private const MARCH = 1773316800;
	/** An address nothing answers at. */
	private const NOWHERE = '127.0.0.1:9';
	/** Where a stand-in for the reader or for Elasticsearch listens. */
	private const STAND_IN = '127.0.0.1:8098';
	/** What a group may do in a team folder of this class. */
	private const PERMISSIONS = ['read', 'write', 'delete', 'share'];

	/** A word that every document and question of this class holds, to look for in the logs. */
	private static string $tag;
	/** Two people of each test's own, so that no test spends another's questions per minute. */
	private static string $directora;
	private static string $medico;
	/** The group of the directors alone, the one of everybody here, and the one «Recursos Humanos» is for. */
	private static string $direccion;
	private static string $personal;
	private static string $hr;
	/** @var array<string, int> the team folders, by name */
	private static array $folders = [];
	/** Elasticsearch's address and the reader's, as the instance has them. */
	private static string $elastic;
	private static string $reader;

	public static function setUpBeforeClass(): void {
		// Everything is logged, so that what is not in the logs is never there.
		self::occ('log:manage', '--level=debug');
		// The pass over every file would read Nextcloud's samples, photos among them, for minutes.
		self::occ('config:system:set', 'skeletondirectory', '--value=');
		foreach (['Documents', 'Nextcloud Manual.pdf', 'Nextcloud.png', 'Photos', 'Reasons to use Nextcloud.pdf', 'Templates'] as $sample) {
			self::occExit([], 'files:delete', '--force', "/admin/files/$sample");
		}
		self::$elastic = trim(self::occ('config:app:get', 'fulltextsearch_elasticsearch', 'elastic_host'));
		self::$reader = trim(self::occ('config:app:get', 'ia', 'reader_url'));
		// What a run before this one stored.
		self::emptied();
		self::$tag = 'marca' . bin2hex(random_bytes(4));
		self::$direccion = self::group();
		self::$personal = self::group();
		self::$hr = self::group();
		self::teamFolder('Dirección', self::$direccion);
		self::teamFolder('Clínica', self::$personal);
		self::teamFolder('Unidades/Recursos Humanos', self::$hr);
	}

	public static function tearDownAfterClass(): void {
		foreach (self::$folders as $id) {
			self::occ('groupfolders:delete', '--force', (string)$id);
		}
		self::occ('config:system:delete', 'skeletondirectory');
		self::occ('log:manage', '--level=warning');
		parent::tearDownAfterClass();
	}

	protected function setUp(): void {
		self::$directora = self::person();
		self::$medico = self::person();
		foreach ([[self::$direccion, self::$directora], [self::$hr, self::$directora], [self::$personal, self::$directora], [self::$personal, self::$medico]] as [$group, $person]) {
			self::occ('group:adduser', $group, $person);
		}
	}

	public function testTheSameQuestionAnswersEachPersonFromTheirOwnFoldersAlone(): void {
		$acta = self::indexed(self::$directora, 'Dirección/acta secreta.txt', 'El comité directivo acuerda contratar dos enfermeras.', self::MARCH);
		$clinica = self::indexed(self::$directora, 'Clínica/turnos.txt', 'Las enfermeras cambian de turno a las ocho.', self::MARCH);

		$mine = self::ask(self::$directora, '¿Cuántas enfermeras acordó contratar el comité directivo?');
		self::assertSame([
			'quote' => 'El comité directivo acuerda contratar dos enfermeras. ' . self::$tag, 'fileId' => $acta, 'position' => 0, 'etag' => $mine[0]['etag'],
			'name' => 'acta secreta.txt', 'folder' => '/Dirección', 'place' => 'Párrafo 1', 'scanned' => false, 'date' => '2026-03-12',
		], $mine[0], 'the best first, and all that is told of it');
		self::assertSame([$acta, $clinica], array_column($mine, 'fileId'));

		$his = self::ask(self::$medico, '¿Cuántas enfermeras acordó contratar el comité directivo?');
		self::assertSame([$clinica], array_column($his, 'fileId'), 'only what he can open');
		// Alone, the acta gives him the same answer as words no document holds: nothing, not even how many there are.
		$nothing = ['status' => 200, 'data' => ['passages' => []]];
		self::assertSame($nothing, self::answer(self::$medico, '¿Qué acuerda el comité directivo?'));
		self::assertSame($nothing, self::answer(self::$medico, 'xilófono'));
	}

	public function testASharedFileAndAPersonalOneAreFoundByWhoeverCanOpenThem(): void {
		$propio = self::indexed(self::$directora, 'propio.txt', 'Borrador personal sobre telemedicina rural.');
		$compartido = self::indexed(self::$directora, 'compartido.txt', 'Pauta compartida sobre telemedicina rural.');
		self::shareWithPerson(self::$directora, '/compartido.txt', self::$medico);

		self::assertEqualsCanonicalizing([$propio, $compartido], self::found(self::$directora, 'telemedicina rural'));
		self::assertSame([$compartido], self::found(self::$medico, 'telemedicina rural'));
		self::assertSame('/', self::ask(self::$medico, 'telemedicina rural')[0]['folder'], 'the folder as he sees it, not as its owner does');
		self::assertSame([], self::found(self::person(), 'telemedicina rural'));
	}

	public function testAccessRemovedAfterIndexingLeavesTheFileOutAtTheNextSearch(): void {
		$file = self::indexed(self::$directora, 'prestado.txt', 'Protocolo prestado de esterilización.');
		$share = self::shareWithPerson(self::$directora, '/prestado.txt', self::$medico);
		$invitados = self::group(self::$medico);
		self::teamFolder('Invitados', self::$direccion, $invitados);
		$team = self::indexed(self::$directora, 'Invitados/equipo.txt', 'Protocolo del equipo de esterilización.');
		$moved = self::indexed(self::$directora, 'Invitados/movido.txt', 'Protocolo movido de esterilización.');
		$expiring = self::indexed(self::$directora, 'por vencer.txt', 'Protocolo por vencer de esterilización.');
		$expiry = self::shareWithPerson(self::$directora, '/por vencer.txt', self::$medico);
		self::assertEqualsCanonicalizing([$file, $team, $moved, $expiring], self::found(self::$medico, 'esterilización'));

		// No client may give a share a past day: its last one passed.
		self::sql("UPDATE *PREFIX*share SET expiration = '2026-01-01' WHERE id = $expiry");
		self::assertEqualsCanonicalizing([$file, $team, $moved], self::found(self::$medico, 'esterilización'), 'the share expired');
		self::transfer(self::$directora, 'MOVE', 'Invitados/movido.txt', 'movido.txt');
		self::assertEqualsCanonicalizing([$file, $team], self::found(self::$medico, 'esterilización'), 'moved out of what he reaches');
		self::assertSame(200, self::ocs(self::$directora, 'DELETE', "/apps/files_sharing/api/v1/shares/$share")['status']);
		self::assertSame([$team], self::found(self::$medico, 'esterilización'), 'the share is gone');
		self::occ('groupfolders:group', (string)self::$folders['Invitados'], $invitados, '--delete');
		self::assertSame([], self::found(self::$medico, 'esterilización'), 'his group left the team folder');
		self::assertCount(4, self::stored('esterilización'), 'all of it is still in the index: nothing was indexed again');
	}

	public function testAFolderClosedInsideATeamFolderAnswersOnlyWhoCanOpenIt(): void {
		self::folder(self::$directora, 'Clínica/Reservado');
		$file = self::indexed(self::$directora, 'Clínica/Reservado/sumario.txt', 'Sumario administrativo por extravío.');
		self::assertSame([$file], self::found(self::$medico, 'sumario administrativo'));

		$clinica = (string)self::$folders['Clínica'];
		$medicos = self::group(self::$medico);
		self::occ('groupfolders:group', $clinica, $medicos, 'read');
		self::occ('groupfolders:permissions', $clinica, '--enable');
		self::occ('groupfolders:permissions', $clinica, '--user', self::$medico, 'Reservado', '--', '-read');
		self::assertSame([], self::found(self::$medico, 'sumario administrativo'));
		self::index($file);
		self::assertSame([$file], self::found(self::$directora, 'sumario administrativo'), 'read as someone who can open it');
		self::assertSame([], self::found(self::$medico, 'sumario administrativo'));
	}

	public function testRecursosHumanosIsFoundByNobodyAndNotInTheIndex(): void {
		self::folder(self::$directora, 'Unidades/Recursos Humanos/Licencias');
		self::folder(self::$directora, 'Unidades/Recursos Humanos/Vacaciones');
		$ficha = self::indexed(self::$directora, 'Unidades/Recursos Humanos/Licencias/licencia.txt', 'Reposo psiquiátrico de siete días.', enters: false);
		$suelta = self::indexed(self::$directora, 'Unidades/Recursos Humanos/Vacaciones/suelta.txt', 'Reposo psiquiátrico sin aviso.', enters: false);
		self::shareWithPerson(self::$directora, '/Unidades/Recursos Humanos/Licencias', self::$medico);
		self::shareWithPerson(self::$directora, '/Unidades/Recursos Humanos/Vacaciones/suelta.txt', self::$medico);
		self::assertSame(207, self::dav(self::$medico, 'PROPFIND', '/remote.php/dav/files/' . self::$medico . '/Licencias/licencia.txt', ''), 'he opens the shares');
		self::assertSame(207, self::dav(self::$medico, 'PROPFIND', '/remote.php/dav/files/' . self::$medico . '/suelta.txt', ''));
		self::index($ficha, false);
		self::index($suelta, false);
		foreach ([self::$directora, self::$medico] as $person) {
			self::assertSame([], self::found($person, 'reposo psiquiátrico'));
		}
		self::assertSame([], self::stored('psiquiátrico'));

		// One read before it is moved there is found by nobody either, and the next reading erases it.
		$movida = self::indexed(self::$directora, 'movida.txt', 'Reposo maternal de Ana.');
		self::assertSame([$movida], self::found(self::$directora, 'reposo maternal'));
		self::transfer(self::$directora, 'MOVE', 'movida.txt', 'Unidades/Recursos Humanos/movida.txt');
		self::assertSame([], self::found(self::$directora, 'reposo maternal'));
		self::index($movida, false);
		self::assertSame([], self::stored('reposo maternal'));
	}

	public function testAFileThatGoesToRecursosHumanosWhileItIsReadIsNotStored(): void {
		$file = self::upload(self::$directora, 'en lectura.txt', 'Da lo mismo: responde el lector de prueba.');
		$answer = ['passages' => [['text' => 'Desvinculación reservada ' . self::$tag, 'place' => 'Párrafo 1']], 'pages' => 1, 'scanned' => true];
		self::withReader(static function (callable $index) use ($file, $answer): void {
			$index($file, $answer);
			self::assertCount(1, self::stored('Desvinculación'), 'left where it was, it is stored');
			self::assertTrue(self::ask(self::$directora, 'Desvinculación')[0]['scanned'], 'the reader says it is a scan');
			$said = $index($file, $answer, static fn () => self::transfer(self::$directora, 'MOVE', 'en lectura.txt', 'Unidades/Recursos Humanos/en lectura.txt'));
			self::assertStringContainsString('cambió mientras se leía', $said);
			self::assertSame([], self::stored('Desvinculación'));

			$otro = self::upload(self::$directora, 'otro.txt', 'Un motivo que «IA» no conoce.');
			self::assertStringContainsString('No se pudo leer: otra.', $index($otro, ['reason' => 'otra']));
		});
	}

	public function testAnOldVersionIsNeverShownNorKeptInTheIndex(): void {
		$file = self::indexed(self::$directora, 'cambia.txt', 'La clave antigua es zafiro.');
		self::shareWithPerson(self::$directora, '/cambia.txt', self::$medico);
		self::assertSame([$file], self::found(self::$medico, 'zafiro'));
		self::assertSame($file, self::upload(self::$directora, 'cambia.txt', 'La clave nueva es topacio. ' . self::$tag));
		foreach ([self::$directora, self::$medico] as $person) {
			self::assertSame([], self::found($person, 'zafiro'), 'what the file said before it changed');
		}
		self::index($file);
		self::assertSame([$file], self::found(self::$medico, 'topacio'));
		self::assertSame([], self::stored('zafiro'));
	}

	public function testTheNextBestTakesThePlaceOfWhatTheCheckDrops(): void {
		// 501 passages, one more than a request stores and more than ten times what a search takes at once.
		$articles = array_map(static fn (int $n): string => "Artículo $n.- Vacuna antirrábica, dosis $n.", range(1, 501));
		$ley = self::indexed(self::$directora, 'reglamento.txt', implode("\n", $articles));
		$guia = self::indexed(self::$directora, 'guía.txt', 'Entre muchas otras materias que esta guía trata con calma y detalle está también la vacuna, sin decir cuál.');
		self::assertCount(501, self::stored('antirrábica'));
		self::assertSame(array_fill(0, 6, $ley), self::found(self::$directora, 'vacuna antirrábica'), 'at most 6 passages');
		self::assertSame('Artículo 501', self::ask(self::$directora, 'dosis 501 antirrábica')[0]['place']);

		self::upload(self::$directora, 'reglamento.txt', 'Derogado. ' . self::$tag);
		self::assertSame([$guia], self::found(self::$directora, 'vacuna antirrábica'));
	}

	/** What «Leer aquí» answers for a file the person can't open, one that changed and one that doesn't exist. */
	private const NO_TEXT = ['status' => 404, 'data' => ['message' => 'Este texto cambió o ya no puedes abrirlo. Busca de nuevo.']];

	/** What «Leer aquí» answers $person for the passage $source of a search. */
	private static function around(?string $person, array $source): array {
		return self::ocs($person, 'GET', "/apps/ia/api/v1/passages/{$source['fileId']}/{$source['position']}?etag=" . rawurlencode($source['etag']));
	}

	public function testTheTextAroundAQuoteIsOnlyForWhoeverCanOpenItsFileNow(): void {
		self::indexed(self::$directora, 'Dirección/sesión.txt', "Asisten cinco personas.\nSe aprueba la compra del ecógrafo.\nSe cierra a las diez.");
		$quote = self::ask(self::$directora, 'compra del ecógrafo')[0];
		self::assertSame(['status' => 200, 'data' => ['before' => '', 'quote' => $quote['quote'], 'after' => '']], self::around(self::$directora, $quote));
		self::assertSame(self::NO_TEXT, self::around(self::$medico, $quote));
		self::assertSame(self::NO_TEXT, self::around(self::$medico, ['fileId' => 999_999_999] + $quote), 'the same as for a file that does not exist');
		self::assertSame(self::NO_TEXT, self::around(self::$directora, ['position' => 1] + $quote), 'a passage the file does not have');

		$file = self::indexed(self::$directora, 'prestada.txt', 'Pauta prestada de triage.');
		$share = self::shareWithPerson(self::$directora, '/prestada.txt', self::$medico);
		$lent = self::ask(self::$medico, 'pauta de triage')[0];
		self::assertSame(200, self::around(self::$medico, $lent)['status']);
		self::ocs(self::$directora, 'DELETE', "/apps/files_sharing/api/v1/shares/$share");
		self::assertSame(self::NO_TEXT, self::around(self::$medico, $lent), 'the share is gone');

		// The version that was read, or none: before the changed file is read again, and after.
		self::upload(self::$directora, 'prestada.txt', 'Pauta nueva de triage. ' . self::$tag);
		self::assertSame(self::NO_TEXT, self::around(self::$directora, $lent));
		self::assertSame(self::NO_TEXT, self::around(self::$directora, self::file(self::$directora, 'prestada.txt') + $lent), 'nor its old text as the version it has now');
		self::index($file);
		self::assertSame(self::NO_TEXT, self::around(self::$directora, $lent));
		$new = self::ask(self::$directora, 'pauta de triage')[0];
		self::assertSame($new['quote'], self::around(self::$directora, $new)['data']['quote']);

		// She can open «Recursos Humanos»; «IA» shows nothing of it, though the index still holds what was read before.
		self::transfer(self::$directora, 'MOVE', 'prestada.txt', 'Unidades/Recursos Humanos/prestada.txt');
		self::assertSame(self::NO_TEXT, self::around(self::$directora, $new));
		self::assertCount(1, self::stored('Pauta nueva'));
		self::assertSame(401, self::around(null, $quote)['status']);
	}

	public function testTheTextAroundAQuoteReadsOnWithoutWhatTheReaderRepeats(): void {
		// One article in several passages: each opens with its name and the last sentences of the one before.
		$phrases = array_map(static fn (int $n): string => "La frase $n de esta pauta " . ($n === 60 ? 'nombra el desfibrilador' : 'habla de ventilación') . ' en salas.', range(1, 120));
		$article = 'Artículo 7.- ' . implode(' ', $phrases);
		self::indexed(self::$directora, 'pauta.txt', $article);
		$quote = self::ask(self::$directora, 'desfibrilador')[0];
		self::assertSame('Artículo 7', $quote['place']);
		self::assertGreaterThan(0, $quote['position']);
		$around = self::around(self::$directora, $quote)['data'];
		self::assertSame($quote['quote'], $around['quote']);
		self::assertStringStartsWith('Artículo 7.- La frase', $around['quote']);
		$text = $around['before'] . substr($around['quote'], strlen('Artículo 7.- ')) . $around['after'];
		self::assertStringContainsString(substr($text, strlen('Artículo 7.- ')), $article . ' ' . self::$tag, 'as the file says it, each sentence once');
		foreach (['before', 'after'] as $side) {
			self::assertGreaterThan(1000, strlen($around[$side]), $side);
		}

		// Short articles: two on each side, each on its own line.
		self::indexed(self::$directora, 'ley.txt', implode("\n", array_map(static fn (int $n): string => "Artículo $n.- Norma $n" . ($n === 5 ? ' sobre desechos cortopunzantes' : '') . '.', range(1, 9))));
		self::assertSame([
			'before' => "Artículo 3.- Norma 3.\nArtículo 4.- Norma 4.\n",
			'quote' => 'Artículo 5.- Norma 5 sobre desechos cortopunzantes.',
			'after' => "\nArtículo 6.- Norma 6.\nArtículo 7.- Norma 7.",
		], self::around(self::$directora, self::ask(self::$directora, 'desechos cortopunzantes')[0])['data']);

		// The passages of a file, and what stands before and after each one.
		$cases = [
			'two pages that open alike' => [
				['Dosis máxima diaria de paracetamol en gramos: 3', 'Dosis máxima diaria de paracetamol en gramos: 30 en total.'],
				[['', "\nDosis máxima diaria de paracetamol en gramos: 30 en total."], ["Dosis máxima diaria de paracetamol en gramos: 3\n", '']],
			],
			'sheets of one row' => [
				["Consultas\t120\t1", "Consultas\t150\t9", "Consultas\t95\t3"],
				[['', "\nConsultas\t150\t9\nConsultas\t95\t3"], ["Consultas\t120\t1\n", "\nConsultas\t95\t3"], ["Consultas\t120\t1\nConsultas\t150\t9\n", '']],
			],
			'a sentence that goes on in the next page' => [
				['Se indica pasar a', 'administrar 10 mg.'],
				[['', "\nadministrar 10 mg."], ["Se indica pasar a\n", '']],
			],
			'a line that opens a longer one' => [
				["Total de dosis\n3", '3 dosis más en la tarde.'],
				[['', "\n3 dosis más en la tarde."], ["Total de dosis\n3\n", '']],
			],
			'a number alone in a line of the next page' => [
				['Dosis de la tarde en gramos: 3', "3\nSe toma con agua."],
				[['', "\n3\nSe toma con agua."], ["Dosis de la tarde en gramos: 3\n", '']],
			],
			'a sentence that is not at the opening of the next page' => [
				['Por la noche. Con agua. Una al día.', 'Por la noche. Una al día.'],
				[['', "\nPor la noche. Una al día."], ["Por la noche. Con agua. Una al día.\n", '']],
			],
			'a row that the reader repeats' => [
				["Controles\t40\nControles\t55", "Controles\t55\nControles\t70"],
				[['', "\nControles\t70"], ["Controles\t40\n", '']],
			],
		];
		self::withReader(static function (callable $index) use ($cases): void {
			foreach ($cases as $what => [$texts, $sides]) {
				$file = self::upload(self::$directora, 'caso.txt', $what);
				$index($file, ['passages' => array_map(static fn (string $text): array => ['text' => $text, 'place' => 'Página 1'], $texts), 'pages' => 1, 'scanned' => false]);
				$sources = array_filter(self::ask(self::$directora, implode(' ', $texts)), static fn (array $source): bool => $source['fileId'] === $file);
				$sources = array_column($sources, null, 'position');
				self::assertCount(count($texts), $sources, $what);
				foreach ($sides as $position => [$before, $after]) {
					self::assertSame(['before' => $before, 'quote' => $texts[$position], 'after' => $after], self::around(self::$directora, $sources[$position])['data'], "$what, passage $position");
				}
			}
		});
	}

	public function testTheMenuOffersTheSearchOnlyWhereTheSuiteHasItsReaderAndElasticsearch(): void {
		$offered = static fn (): bool => self::ocs(self::$directora, 'GET', '/apps/ia/api/v1/me')['data']['search'];
		// The web server keeps app config for some seconds.
		self::until($offered, 'it is offered');
		$off = [
			'without the reader' => [static fn () => self::readerAt(''), static fn () => self::readerAt(self::$reader)],
			'without Elasticsearch' => [static fn () => self::elasticAt(''), static fn () => self::elasticAt(self::$elastic)],
			// As AIO leaves a server whose Elasticsearch was turned off: the address stays.
			'with the suite\'s search app disabled' => [
				static fn () => self::occ('config:app:set', 'fulltextsearch_elasticsearch', 'enabled', '--value=no'),
				static fn () => self::occ('config:app:delete', 'fulltextsearch_elasticsearch', 'enabled'),
			],
		];
		foreach ($off as $how => [$take, $giveBack]) {
			try {
				$take();
				self::until(static fn (): bool => !$offered(), "it is not offered $how");
			} finally {
				$giveBack();
			}
			self::until($offered, 'it is offered again');
		}
	}

	public function testAccentsAndWordEndingsDoNotCount(): void {
		$file = self::indexed(self::$directora, 'ficha.txt', 'El establecimiento debe conservar la ficha clínica quince años.');
		self::assertSame([$file], self::found(self::$directora, 'conservación de fichas clinicas'));
		foreach (['conservación', 'conservacion', 'fichas', 'clinicas', 'CLÍNICO', 'establecimientos'] as $word) {
			self::assertSame([$file], self::found(self::$directora, $word), $word);
		}
	}

	public function testThePassOverEveryFileReadsWhatEntersAndErasesTheRest(): void {
		$propio = self::upload(self::$directora, 'ronda propia.txt', 'Ronda general propia. ' . self::$tag);
		$team = self::upload(self::$directora, 'Clínica/ronda.txt', 'Ronda general del equipo. ' . self::$tag);
		self::upload(self::$directora, 'Dirección/ronda.json', '{"texto": "Ronda general ajena al lector"}');
		$danado = self::upload(self::$directora, 'dañado.pdf', (string)file_get_contents(__DIR__ . '/fixtures/danado.pdf'));
		// In the trash: one read before, one never read.
		$botado = self::indexed(self::$directora, 'botado.txt', 'Ronda general botada.');
		self::upload(self::$directora, 'botado antes.txt', 'Ronda general botada sin leer. ' . self::$tag);
		self::remove(self::$directora, 'botado.txt');
		self::remove(self::$directora, 'botado antes.txt');
		self::assertNotContains($botado, self::found(self::$directora, 'ronda general botada'));
		// An old version, and a file shared, opened and then erased for good.
		self::upload(self::$directora, 'versiones.txt', 'Ronda general vieja. ' . self::$tag);
		self::upload(self::$directora, 'versiones.txt', 'Ronda general vigente. ' . self::$tag);
		$owner = self::person();
		self::upload($owner, 'borrado.txt', 'Ronda general borrada. ' . self::$tag);
		self::shareWithPerson($owner, '/borrado.txt', self::$medico);
		self::file(self::$medico, 'borrado.txt');
		self::remove($owner, 'borrado.txt');
		self::occ('trashbin:cleanup', $owner);
		self::upload(self::$directora, 'Unidades/Recursos Humanos/ronda.txt', 'Ronda general reservada. ' . self::$tag);
		[, $meeting] = self::freshMeeting();
		self::assertTrue(is_dir(self::recordings() . "/$meeting") || mkdir(self::recordings() . "/$meeting", 0770, true));
		self::transcriptOnDisk($meeting, 'Ronda general transcrita. ' . self::$tag);

		$said = self::occ('ia:index');
		self::assertStringContainsString("No se pudo leer el archivo $danado: archivo dañado.", $said);
		self::assertStringNotContainsString('dañado.pdf', $said, 'files go by their id');
		$texts = self::stored('Ronda general');
		sort($texts);
		self::assertSame(['Ronda general del equipo. ' . self::$tag, 'Ronda general propia. ' . self::$tag, 'Ronda general vigente. ' . self::$tag], $texts);
		self::assertSame([$team], self::found(self::$medico, 'ronda general'));
		self::assertContains($propio, self::found(self::$directora, 'ronda general'));
	}

	public function testAFileThatCannotBeReadOnlyLosesItsPassagesAndSaysWhy(): void {
		$file = self::indexed(self::$directora, 'plan.txt', 'Plan de emergencia ante marejadas.');
		self::assertCount(1, self::stored('marejadas'));
		self::upload(self::$directora, 'plan.txt', '');
		self::assertSame([1, 'No se pudo leer: sin texto.'], self::failed($file));
		self::assertSame([], self::stored('marejadas'));

		$perdido = self::upload(self::$directora, 'perdido.txt', 'Se pierde en el disco.');
		unlink(self::home(self::$directora) . '/perdido.txt');
		self::assertSame([1, 'No se pudo leer: no se pudo abrir.'], self::failed($perdido));
		self::indexed(self::$directora, 'pagina.json', 'Una página de IntraVox.', enters: false);
	}

	public function testAnIndexThatIsMissingOrOfAnotherFormatIsBuiltAgain(): void {
		$file = self::indexed(self::$directora, 'copia.txt', 'El índice es una copia.');
		self::emptied();
		self::elastic('PUT', 'ia-passages-1');
		$answer = self::answer(self::$directora, 'copia del índice');
		self::assertSame([503, '«IA» todavía no ha leído los documentos. Prueba de nuevo más tarde.'], [$answer['status'], $answer['data']['message']]);
		self::index($file);
		self::assertSame([$file], self::found(self::$directora, 'copia del índice'));
		self::assertCount(1, self::elastic('GET', 'ia-passages-*'), 'the one of another format is gone');

		// One that refuses what «IA» stores, as Elasticsearch does with a full disk: said without the passage.
		self::elastic('DELETE', 'ia-passages-2');
		self::elastic('PUT', 'ia-passages-2', ['mappings' => ['dynamic' => 'strict', 'properties' => ['file' => ['type' => 'long']]]]);
		try {
			self::assertSame([1, 'La búsqueda de la suite no responde. Prueba de nuevo más tarde.'], self::failed($file));
			self::assertNotSame([], self::logsHolding("did not store every passage of the file $file"));
		} finally {
			self::elastic('DELETE', 'ia-passages-2');
		}
	}

	public function testAQuestionIsWrittenAndHasAtMostAThousandCharacters(): void {
		self::indexed(self::$directora, 'pregunta.txt', 'La pregunta más larga.');
		self::assertSame(200, self::answer(self::$directora, str_repeat('ñ ', 500))['status']);
		$answer = self::answer(self::$directora, str_repeat('ñ ', 500) . 'ñ');
		self::assertSame([422, 'Tu pregunta puede tener hasta 1000 caracteres.'], [$answer['status'], $answer['data']['message']]);
		$notText = self::ocsBody(self::$directora, 'POST', self::SEARCH, 'question=%FF', 'application/x-www-form-urlencoded');
		foreach ([self::answer(self::$directora, " \n"), $notText] as $answer) {
			self::assertSame([422, 'Escribe tu pregunta.'], [$answer['status'], $answer['data']['message'] ?? null]);
		}
		self::assertSame(401, self::ocs(null, 'POST', self::SEARCH, ['question' => 'pregunta'])['status']);
	}

	public function testWithTheReaderDownTheCommandSaysSoAndTheSearchGoesOn(): void {
		$file = self::indexed(self::$directora, 'caída.txt', 'Qué hacer ante una caída del sistema.');
		$down = [1, 'El lector de documentos de la suite no responde. Prueba de nuevo más tarde.'];
		self::readerAt('http://' . self::NOWHERE . '/');
		try {
			self::assertSame($down, self::failed($file));
			self::assertSame($down, self::failed());
			self::assertSame([$file], self::found(self::$directora, 'caída del sistema'), 'what was read is still found');
		} finally {
			self::readerAt(self::$reader);
		}
	}

	public function testWithElasticsearchDownItSaysSoAndTheRestWorks(): void {
		$file = self::indexed(self::$directora, 'corte.txt', 'Qué hacer ante un corte de luz.');
		$down = 'La búsqueda de la suite no responde. Prueba de nuevo más tarde.';
		$password = 'clave' . bin2hex(random_bytes(4));
		try {
			// Nobody answers; it refuses the password; the suite gave no address.
			foreach (['http://elastic:' . $password . '@' . self::NOWHERE, str_replace(':' . parse_url(self::$elastic, PHP_URL_PASS) . '@', ":$password@", self::$elastic), ''] as $host) {
				self::elasticAt($host);
				$person = self::person();
				// The web server keeps app config for some seconds.
				self::until(static fn (): bool => self::answer($person, 'corte ' . self::$tag) === ['status' => 503, 'data' => ['message' => $down]], 'a search says that Elasticsearch is down');
				self::assertSame([1, $down], self::failed($file));
				self::assertSame(200, self::ocs(self::$directora, 'GET', '/apps/ia/api/v1/reviews')['status'], 'the rest of «IA» works');
				self::elasticAt(self::$elastic);
				self::until(static fn (): bool => self::answer($person, 'corte')['status'] === 200, 'it is back');
			}
		} finally {
			self::elasticAt(self::$elastic);
		}
		self::assertSame([], self::logsHolding($password), 'the password is in no log');
		self::assertNotSame([], self::logsHolding('Elasticsearch did not answer'), 'the failure is');
	}

	public function testAnErrorInsideASearchIsLoggedWithoutTheQuestion(): void {
		self::indexed(self::$directora, 'avería.txt', 'Qué hacer ante una avería.');
		$status = static fn (): int => self::answer(self::$directora, 'avería ' . self::$tag)['status'];
		$dir = sys_get_temp_dir() . '/ia-elastic-' . self::$tag;
		mkdir($dir);
		// PHP's built-in server answers any path with it: a 200 that is not Elasticsearch's.
		file_put_contents("$dir/index.html", '{}');
		$elastic = self::standIn([], '-t', $dir);
		try {
			self::elasticAt('http://' . self::STAND_IN);
			self::until(static fn (): bool => $status() === 500, 'the search fails inside');
		} finally {
			self::elasticAt(self::$elastic);
			proc_terminate($elastic);
			unlink("$dir/index.html");
			rmdir($dir);
		}
		self::until(static fn (): bool => $status() === 200, 'Elasticsearch is back');
		// The class as a logged trace writes it: a PHP warning names only the file.
		self::assertNotSame([], self::logsHolding('Search\\\\PassageIndex'), 'the exception is in the log, with its trace');
		self::assertSame([], self::logsHolding(self::$tag), 'the question is not');
	}

	/** Last: every document and every question of this class held the tag, or was asked beside one that did. */
	public function testNoTextAndNoQuestionIsInTheLog(): void {
		self::indexed(self::$directora, 'registro.txt', 'Nada de esto queda en el registro.');
		self::assertNotSame([], self::ask(self::$directora, 'registro ' . self::$tag));
		self::assertSame([], self::logsHolding(self::$tag));
		self::assertSame([], self::logsHolding('psiquiátrico'));
	}

	/** Makes the team folder $name for $groups, once in this class; a later call only adds groups. */
	private static function teamFolder(string $name, string ...$groups): void {
		self::$folders[$name] ??= self::newTeamFolder($name, array_shift($groups), ...self::PERMISSIONS);
		foreach ($groups as $group) {
			self::occ('groupfolders:group', (string)self::$folders[$name], $group, ...self::PERMISSIONS);
		}
	}

	/** Uploads $text, with the tag at its end, as $person's file $name and reads it into the index, where it enters unless told; its id. */
	private static function indexed(string $person, string $name, string $text, ?int $modified = null, bool $enters = true): int {
		$file = self::upload($person, $name, $text . ' ' . self::$tag, $modified);
		self::index($file, $enters);
		return $file;
	}

	private static function index(int $file, bool $enters = true): void {
		self::assertMatchesRegularExpression($enters ? '/^Pasajes en el índice: [1-9]\d*\.$/' : '/^El archivo no entra en el índice\.$/', trim(self::occ('ia:index', (string)$file)));
	}

	/** @return array{int, string} the exit code and words of `occ ia:index`, which fails */
	private static function failed(int ...$file): array {
		[$code, $said] = self::occExit([], 'ia:index', ...array_map(strval(...), $file));
		return [$code, trim($said)];
	}

	/** @return array{status: int, data: mixed} */
	private static function answer(string $person, string $question): array {
		return self::ocs($person, 'POST', self::SEARCH, ['question' => $question]);
	}

	/** @return list<array<string, mixed>> the passages $question gives $person */
	private static function ask(string $person, string $question): array {
		$answer = self::answer($person, $question);
		self::assertSame(200, $answer['status'], json_encode($answer['data']));
		return $answer['data']['passages'];
	}

	/** @return list<int> the files of the passages $question gives $person */
	private static function found(string $person, string $question): array {
		return array_column(self::ask($person, $question), 'fileId');
	}

	/** @return list<string> the texts in the index that hold $needle, read from Elasticsearch itself */
	private static function stored(string $needle): array {
		$hits = self::elastic('POST', 'ia-passages-*/_search', ['size' => 10000])['hits']['hits'];
		return array_values(array_filter(array_column(array_column($hits, '_source'), 'text'), static fn (string $text): bool => str_contains($text, $needle)));
	}

	/** Deletes «IA»'s index, of whatever format. */
	private static function emptied(): void {
		foreach (array_keys(self::elastic('GET', 'ia-passages-*')) as $index) {
			self::elastic('DELETE', $index);
		}
	}

	/** @return array<mixed> */
	private static function elastic(string $method, string $path, ?array $body = null): array {
		$curl = curl_init(self::$elastic . "/$path");
		curl_setopt_array($curl, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Content-Type: application/json']]
			+ ($body === null ? [] : [CURLOPT_POSTFIELDS => json_encode($body)]));
		$answer = json_decode((string)curl_exec($curl), true);
		self::assertSame(200, curl_getinfo($curl, CURLINFO_RESPONSE_CODE), json_encode($answer));
		return $answer;
	}

	/**
	 * PHP's built-in server at STAND_IN, run with $args.
	 *
	 * @param array<string, string> $env extra environment for it
	 * @return resource
	 */
	private static function standIn(array $env, string ...$args) {
		return proc_open([PHP_BINARY, '-S', self::STAND_IN, ...$args], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, $env + getenv());
	}

	/**
	 * Runs $test with the stand-in of fixtures/reader.php as the suite's reader. $test gets a function that reads a file
	 * into the index with the answer it is given, does what it is told meanwhile, and returns the words of `occ ia:index`.
	 *
	 * @param callable(callable(int, array<string, mixed>, ?callable=): string): void $test
	 */
	private static function withReader(callable $test): void {
		$dir = sys_get_temp_dir() . '/ia-reader-' . self::$tag;
		mkdir($dir);
		$reader = self::standIn(['READER_DIR' => $dir], __DIR__ . '/fixtures/reader.php');
		try {
			self::readerAt('http://' . self::STAND_IN . '/');
			$test(static function (int $file, array $answer, ?callable $meanwhile = null) use ($dir): string {
				file_put_contents("$dir/answer", json_encode($answer));
				$occ = proc_open(['php', self::OCC, 'ia:index', (string)$file], [1 => ['pipe', 'w']], $pipes);
				self::until(static fn (): bool => file_exists("$dir/asked"), 'the reader was asked');
				if ($meanwhile !== null) {
					$meanwhile();
				}
				unlink("$dir/asked");
				$said = (string)stream_get_contents($pipes[1]);
				proc_close($occ);
				return $said;
			});
		} finally {
			self::readerAt(self::$reader);
			proc_terminate($reader);
			array_map(unlink(...), glob("$dir/*"));
			rmdir($dir);
		}
	}

	private static function readerAt(string $url): void {
		self::occ('config:app:set', 'ia', 'reader_url', '--value=' . $url);
	}

	private static function elasticAt(string $host): void {
		self::occ('config:app:set', 'fulltextsearch_elasticsearch', 'elastic_host', '--value=' . $host);
	}
}
