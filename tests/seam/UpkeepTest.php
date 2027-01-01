<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Tests\Seam;

/**
 * The index of «Buscar en documentos» follows the files with nobody asking (APS-Conecta/ia#212, ADR 0008): people change
 * files as their clients do, the scheduler runs the index's job, and a question tells what it found. A stand-in passes
 * each document on to the harness's own reader and counts them.
 */
final class UpkeepTest extends IndexTestCase {
	private const INDEX_JOB = 'OCA\\Ia\\BackgroundJob\\IndexJob';

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		self::standInStarts('reader', ['READER_BEHIND' => self::$reader]);
		self::readerAt('http://' . self::STAND_IN . '/');
	}

	public static function tearDownAfterClass(): void {
		self::readerAt(self::$reader);
		self::standInStops();
		parent::tearDownAfterClass();
	}

	protected function setUp(): void {
		parent::setUp();
		self::offHoursLater();
		// What earlier tests, of other classes too, left in line.
		self::sql('DELETE FROM *PREFIX*ia_index_files');
	}

	public function testAFileUploadedByDayIsFoundAfterTheNextTurns(): void {
		$file = self::uploadTagged('Clínica/pauta.txt', 'Pauta de vacunación contra la hepatitis.');
		self::assertSame([], self::stored('hepatitis'));
		// A restart cut the job: Nextcloud keeps it from running for 12 hours, and the next tick puts it in line again.
		self::sql('UPDATE *PREFIX*jobs SET reserved_at = ' . time() . " WHERE class = '" . self::INDEX_JOB . "'");
		self::scheduler();
		self::assertSame([], self::stored('hepatitis'));
		self::tick();
		self::scheduler();
		self::assertSame([$file], self::found(self::$medico, 'hepatitis'));

		// Where the suite has no Elasticsearch the job does nothing, a warning in the log every 5 minutes included.
		$late = self::uploadTagged('Clínica/tarde.txt', 'Pauta de vacunación contra la influenza.');
		$logs = self::logsHolding('Elasticsearch did not answer');
		self::occ('config:app:set', 'fulltextsearch_elasticsearch', 'enabled', '--value=no');
		self::elasticAt('http://' . self::NOWHERE);
		self::indexJob();
		self::assertSame($logs, self::logsHolding('Elasticsearch did not answer'));
		self::elasticAt(self::$elastic);
		self::occ('config:app:delete', 'fulltextsearch_elasticsearch', 'enabled');
		self::indexJob();
		self::assertContains($late, self::found(self::$medico, 'influenza'));

		// While another process has the upkeep (Lock), a turn does nothing.
		$locked = self::uploadTagged('Clínica/ocupado.txt', 'Pauta de vacunación contra la varicela.');
		$asks = self::asks();
		$lock = fopen(sys_get_temp_dir() . '/ia-index', 'r');
		self::assertTrue(flock($lock, LOCK_EX));
		try {
			self::indexJob();
			self::assertSame($asks, self::asks());
			self::assertSame([], self::found(self::$medico, 'varicela'));
		} finally {
			flock($lock, LOCK_UN);
		}
		self::indexJob();
		self::assertSame([$locked], self::found(self::$medico, 'varicela'));

		// A folder copied with all it holds, and a file of a format the reader doesn't know.
		self::folder(self::$directora, 'originales');
		$original = self::uploadTagged('originales/receta.txt', 'Receta magistral de crema.');
		self::uploadTagged('originales/receta.json', 'Receta magistral ajena al lector.');
		self::transfer(self::$directora, 'COPY', 'originales', 'copias');
		$copy = self::file(self::$directora, 'copias/receta.txt')['fileId'];
		self::indexJob();
		self::assertEqualsCanonicalizing([$original, $copy], self::found(self::$directora, 'receta magistral'));
	}

	public function testAfterAnEditOnlyTheNewTextIsFound(): void {
		$file = self::uploadTagged('Clínica/clave.txt', 'La clave antigua es zafiro.');
		self::indexJob();
		self::assertSame([$file], self::found(self::$medico, 'zafiro'));
		self::uploadTagged('Clínica/clave.txt', 'La clave nueva es topacio.');
		self::indexJob();
		self::assertSame([], self::found(self::$medico, 'zafiro'));
		self::assertSame([$file], self::found(self::$medico, 'topacio'));
		self::assertSame([], self::stored('zafiro'));

		// Its old version again, restored as Files does it.
		$versions = '/remote.php/dav/versions/' . self::$directora;
		[, $list] = self::davTo(self::$directora, 'PROPFIND', "$versions/versions/$file");
		preg_match_all("~$versions/versions/$file/(\d+)<~", $list, $found);
		self::assertSame(201, self::davTo(self::$directora, 'MOVE', "$versions/versions/$file/" . min($found[1]), "$versions/restore/target")[0]);
		self::indexJob();
		self::assertSame([$file], self::found(self::$medico, 'zafiro'));
	}

	public function testAfterAMoveTheSourceShowsTheNewPlaceAndTheReaderIsNotAskedAgain(): void {
		self::folder(self::$directora, 'traslado');
		self::folder(self::$directora, 'traslado/interior');
		$alone = self::uploadTagged('suelto.txt', 'Instructivo de triage telefónico.');
		$inside = self::uploadTagged('traslado/interior/dentro.txt', 'Instructivo de triage presencial.');
		self::indexJob();
		self::assertSame([], self::found(self::$medico, 'instructivo de triage'));
		$asks = self::asks();

		// The file with another name, and a folder with all it holds, to where he finds them.
		self::transfer(self::$directora, 'MOVE', 'suelto.txt', 'Clínica/con otro nombre.txt');
		self::transfer(self::$directora, 'MOVE', 'traslado', 'Clínica/trasladado');
		self::indexJob();
		$places = array_map(static fn (array $source): array => [$source['fileId'], $source['folder'], $source['name']], self::ask(self::$medico, 'instructivo de triage'));
		self::assertEqualsCanonicalizing([[$alone, '/Clínica', 'con otro nombre.txt'], [$inside, '/Clínica/trasladado/interior', 'dentro.txt']], $places);
		self::assertSame($asks, self::asks());

		// A name of a format the reader doesn't know takes it out.
		self::transfer(self::$directora, 'MOVE', 'Clínica/con otro nombre.txt', 'Clínica/ya no.json');
		self::indexJob();
		self::assertSame([$inside], self::found(self::$medico, 'instructivo de triage'));
	}

	public function testARenamedDocumentHasTheTypeOfItsNewNameAndTheReaderIsNotAskedAgain(): void {
		$file = self::uploadTagged('Clínica/Acta del vivero.txt', "Protocolo de riego\nSe riega al alba.");
		self::indexJob();
		$type = static fn (): ?string => array_column(self::documentList(self::$medico)['documents'], 'type', 'fileId')[$file] ?? null;
		self::assertSame('acta', $type());
		$asks = self::asks();

		// A name that says nothing leaves it to the first lines, which the index holds.
		self::transfer(self::$directora, 'MOVE', 'Clínica/Acta del vivero.txt', 'Clínica/doc001.txt');
		self::indexJob();
		self::assertSame('protocolo', $type());
		self::assertSame($asks, self::asks());

		// A rename whose note is lost: the night finds it.
		self::transfer(self::$directora, 'MOVE', 'Clínica/doc001.txt', 'Clínica/Resumen del riego.txt');
		self::sql('DELETE FROM *PREFIX*ia_index_files WHERE state = 0');
		self::indexJob();
		self::assertSame('protocolo', $type(), 'by day nothing tells of it');
		self::atNight();
		self::assertSame('informe', $type());
	}

	public function testWhatIsDeletedOrGoesToRecursosHumanosIsNotFoundAtOnceAndThenErased(): void {
		self::folder(self::$directora, 'Clínica/carpeta');
		self::folder(self::$directora, 'Clínica/reservada');
		$trashed = self::uploadTagged('Clínica/botado.txt', 'Informe de brote, botado.');
		$under = self::uploadTagged('Clínica/carpeta/dentro.txt', 'Informe de brote, en una carpeta.');
		self::uploadTagged('Clínica/ficha.txt', 'Informe de brote, a personal.');
		self::uploadTagged('Clínica/reservada/dentro.txt', 'Informe de brote, en una carpeta a personal.');
		$stays = self::uploadTagged('Clínica/queda.txt', 'Informe de brote, queda.');
		self::indexJob();
		self::assertCount(5, self::found(self::$directora, 'informe de brote'));

		self::remove(self::$directora, 'Clínica/botado.txt');
		self::remove(self::$directora, 'Clínica/carpeta');
		self::transfer(self::$directora, 'MOVE', 'Clínica/ficha.txt', 'Unidades/Recursos Humanos/ficha.txt');
		self::transfer(self::$directora, 'MOVE', 'Clínica/reservada', 'Unidades/Recursos Humanos/reservada');
		foreach ([self::$directora, self::$medico] as $person) {
			self::assertSame([$stays], self::found($person, 'informe de brote'));
		}
		// With Elasticsearch down the erasing waits for the next turn.
		self::elasticAt('http://' . self::NOWHERE);
		self::indexJob();
		self::elasticAt(self::$elastic);
		self::assertCount(5, self::stored('Informe de brote'));
		self::indexJob();
		self::assertSame(['Informe de brote, queda. ' . self::$tag], self::stored('Informe de brote'));

		// Back from the trash, they are read again.
		$trash = '/remote.php/dav/trashbin/' . self::$directora;
		[, $list] = self::davTo(self::$directora, 'PROPFIND', "$trash/trash");
		preg_match_all("~$trash/trash/((?:botado\.txt|carpeta)\.d\d+)/?<~", $list, $found);
		self::assertCount(2, $found[1]);
		foreach ($found[1] as $item) {
			self::assertSame(201, self::davTo(self::$directora, 'MOVE', "$trash/trash/$item", "$trash/restore/$item")[0]);
		}
		self::indexJob();
		self::assertEqualsCanonicalizing([$stays, $trashed, $under], self::found(self::$medico, 'informe de brote'));
	}

	public function testALongScanWaitsByDayAndIsReadInOffHours(): void {
		$short = self::scans(self::$directora, 'cinco.zip', 5);
		$long = self::scans(self::$directora, 'seis.zip', 6);
		self::indexJob();
		self::assertSame([$short], array_values(array_unique(self::found(self::$directora, 'teleferico'))));
		self::assertSame(['ocr_pages=5', 'ocr_pages=5'], array_map(static fn (string $ask): string => explode('&', $ask)[1], array_slice(self::asks(), -2)));
		$asks = self::asks();
		self::indexJob();
		self::assertSame($asks, self::asks(), 'by day it is asked for once');

		self::atNight();
		self::assertContains($long, self::found(self::$directora, 'teleferico'));
	}

	public function testAFileThatCannotBeReadIsListedWithItsReasonAndAskedForOnce(): void {
		$files = [
			'pide contraseña' => self::upload(self::$directora, 'protegido.pdf', self::fixture('protegido.pdf')),
			'archivo dañado' => self::upload(self::$directora, 'roto.pdf', self::fixture('danado.pdf')),
			'solo imágenes sin texto' => self::upload(self::$directora, 'en blanco.png', self::image('')),
			'sin texto' => self::upload(self::$directora, 'nada.txt', ' '),
		];
		$listed = static fn (): array => array_filter($files, static fn (int $file, string $reason): bool => str_contains(self::occ('ia:index', '--unread'), "No se pudo leer el archivo $file: $reason."), ARRAY_FILTER_USE_BOTH);
		self::indexJob();
		self::assertSame($files, $listed());
		self::assertStringNotContainsString('protegido', self::occ('ia:index', '--unread'), 'files go by their id');
		// What this instance holds from before is read first.
		self::atNight();
		$asks = self::asks();

		// Another turn, another name and a night bring nothing new to the reader.
		self::indexJob();
		self::transfer(self::$directora, 'MOVE', 'protegido.pdf', 'con clave.pdf');
		self::indexJob();
		self::atNight();
		self::assertSame($asks, self::asks());
		self::assertSame($files, $listed());

		// Changed, it is read; asked for by hand, it is read again; in the trash, it is on no list.
		self::uploadTagged('con clave.pdf', self::fixture('protocolo.pdf'));
		self::indexJob();
		self::assertContains($files['pide contraseña'], self::found(self::$directora, 'curaciones'));
		self::occExit([], 'ia:index', (string)$files['archivo dañado']);
		self::assertCount(count($asks) + 2, self::asks());
		self::remove(self::$directora, 'nada.txt');
		self::folder(self::$directora, 'carpeta');
		self::transfer(self::$directora, 'MOVE', 'en blanco.png', 'carpeta/en blanco.png');
		self::indexJob();
		self::remove(self::$directora, 'carpeta');
		self::indexJob();
		self::atNight();
		self::assertSame(['archivo dañado' => $files['archivo dañado']], $listed());
	}

	public function testTheOtherWorkOfIaGoesFirst(): void {
		$name = 'protocolo-12-paginas.pdf';
		$review = self::ocs(self::$directora, 'POST', '/apps/ia/api/v1/reviews', ['fileId' => self::upload(self::$directora, $name, self::fixture($name))])['data'];
		self::assertSame('offHours', $review['start']);
		$file = self::uploadTagged('Clínica/espera.txt', 'Circular sobre estacionamientos.');
		$notRead = static function (string $why): void {
			self::indexJob();
			self::assertSame([], self::found(self::$medico, 'estacionamientos'), $why);
		};
		self::atNight(static function () use ($review, $name, $notRead): void {
			$notRead('the Review waits for its turn');
			$minute = self::tickIn(5);
			self::assertSame('working', self::state(self::$directora, $review['review']['id']));
			$notRead('the Model has it');
			// It ends: its task is lost, and its file broke.
			self::loseTask();
			self::work($minute);
			self::upload(self::$directora, $name, self::fixture('danado.pdf'));
			self::tickIn(5);
			self::assertSame('failed', self::state(self::$directora, $review['review']['id']));
		});
		self::whileAPieceIsTranscribed(static fn () => $notRead('the Speech model has a Piece'));
		self::backupTime(gmdate('H:i', time() + 10 * 60));
		$notRead('the nightly backup is near');
		self::occ('config:app:delete', 'ia', 'backup_time');

		// An Off-hours Review keeps nothing waiting by day.
		self::ocs(self::$directora, 'POST', '/apps/ia/api/v1/reviews', ['fileId' => self::upload(self::$directora, "otro $name", self::fixture($name))]);
		self::indexJob();
		self::assertSame([$file], self::found(self::$medico, 'estacionamientos'));
		// It ends too, for the next tests' nights.
		self::upload(self::$directora, "otro $name", self::fixture('danado.pdf'));
		self::atNight(static fn () => self::tick());
		self::assertSame([], self::rows('ia_runs', "state IN ('waiting', 'working')"));
	}

	public function testTheNightFindsWhatNoEventToldAndReadsNothingTwice(): void {
		$kept = self::uploadTagged('Clínica/sigue.txt', 'Catastro de equipos, sigue igual.');
		$gone = self::uploadTagged('se va.txt', 'Catastro de equipos, se va.');
		self::folder(self::$directora, 'carpeta.txt');
		// What it finds changed on disk in the team folders, of the tests before this one, is read first.
		self::occ('files:scan', self::$directora);
		self::atNight();
		self::assertEqualsCanonicalizing([$kept, $gone], self::found(self::$directora, 'catastro de equipos'));
		$home = self::home(self::$directora);
		file_put_contents("$home/llega.txt", 'Catastro de equipos, llega. ' . self::$tag);
		unlink("$home/se va.txt");
		self::occ('files:scan', self::$directora);
		$arrived = self::file(self::$directora, 'llega.txt')['fileId'];
		self::indexJob();
		self::assertSame([$kept], self::found(self::$directora, 'catastro de equipos'), 'by day nothing tells of it');

		$asks = self::asks();
		self::atNight();
		self::assertEqualsCanonicalizing([$kept, $arrived], self::found(self::$directora, 'catastro de equipos'));
		self::assertSame([], self::stored('Catastro de equipos, se va. ' . self::$tag));
		self::assertCount(count($asks) + 1, self::asks(), 'only what arrived is read');

		// A move whose note is lost: he finds the file in its new place, and the reader is not asked again.
		$asks = self::asks();
		self::assertSame([$kept], self::found(self::$medico, 'catastro de equipos'));
		self::transfer(self::$directora, 'MOVE', 'llega.txt', 'Clínica/llega.txt');
		// The notes alone: without its row, an Unread file of an earlier test would be asked for again.
		self::sql('DELETE FROM *PREFIX*ia_index_files WHERE state = 0');
		self::atNight();
		self::assertEqualsCanonicalizing([$kept, $arrived], self::found(self::$medico, 'catastro de equipos'));
		self::assertSame($asks, self::asks());

		// An index that was lost is built again the next night, with no command.
		self::emptied();
		self::atNight();
		self::assertEqualsCanonicalizing([$kept, $arrived], self::found(self::$directora, 'catastro de equipos'));
		// The update that brings the table finds it there on an install that has it.
		self::migrate('000300Date20261226000000');
	}

	public function testEachPersonIsToldHowManyOfTheDocumentsTheyCanOpenAreReadAtNight(): void {
		self::teamFolder('Reservada', self::$personal);
		self::folder(self::$directora, 'Clínica/reunión');
		// A scan too long for the day in each place: hers, both's, one that he can't open, one that nobody reads and one she shares.
		$copies = ['Clínica/largo.zip', 'Clínica/reunión/largo.zip', 'Dirección/largo.zip', 'Reservada/largo.zip', 'Unidades/Recursos Humanos/largo.zip', 'prestado.zip'];
		self::scans(self::$directora, 'largo.zip', 6);
		foreach ($copies as $copy) {
			self::transfer(self::$directora, 'COPY', 'largo.zip', $copy);
		}
		self::shareWithPerson(self::$directora, '/prestado.zip', self::$medico);
		self::scans(self::$medico, 'propio.zip', 6);
		self::keptFromHim('reunión');
		self::indexJob();
		self::assertSame(self::waits(toRead: 6), self::waiting(self::$directora));
		self::assertSame(self::waits(toRead: 4), self::waiting(self::$medico));

		// Protected, its files are nobody's at once: they are still in line.
		self::whileReservadaIsProtected(static function (): void {
			self::until(static fn (): bool => self::waiting(self::$directora) === self::waits(toRead: 5), 'the protected one is not counted');
			self::assertSame(self::waits(toRead: 3), self::waiting(self::$medico));
		});
		// The next tests' nights don't read them.
		foreach (['largo.zip', ...$copies] as $file) {
			self::remove(self::$directora, $file);
		}
		self::remove(self::$medico, 'propio.zip');
	}

	public function testAHundredDocumentsThatWaitAreCountedAndOfMoreItIsOnlySaidThatTheyAreMore(): void {
		$person = self::person();
		self::upload($person, 'documento 1.txt', "Artículo 1.- Uno.\nArtículo 2.- Dos.");
		foreach (range(2, 101) as $number) {
			file_put_contents(self::home($person) . "/documento $number.txt", "Documento $number.");
		}
		self::occ('files:scan', $person);
		// The first upload leaves a note of the whole home, which would be read by day.
		self::sql('DELETE FROM *PREFIX*ia_index_files WHERE state = 0');
		// A night in which «IA» has other work: it finds them all and reads none.
		self::atNight(static fn () => self::whileAPieceIsTranscribed(self::indexJob(...)));
		self::assertSame(self::waits(toRead: 100, more: true), self::waiting($person));
		self::remove($person, 'documento 2.txt');
		self::assertSame(self::waits(toRead: 100), self::waiting($person));

		self::atNight();
		self::assertSame(self::waits(), self::waiting($person), 'on a server without an embedding model nothing is prepared');
		self::withEmbeddingModel(static function () use ($person): void {
			self::until(static fn (): bool => self::waiting($person) === self::waits(toPrepare: 100), 'they lack their vectors');
			self::indexed($person, 'uno más.txt', 'Otro documento.');
			self::assertSame(self::waits(toPrepare: 100, more: true), self::waiting($person));
		});
		self::deleteAccount($person);
	}

	public function testEachPersonIsToldHowManyOfTheDocumentsTheyCanOpenGetTheirVectorsAtNight(): void {
		self::emptied();
		self::teamFolder('Reservada', self::$personal);
		self::folder(self::$directora, 'Clínica/comité');
		// More passages than get their vectors by day.
		self::indexed(self::$directora, 'Dirección/largo.txt', implode("\n", preg_filter('/.+/', 'Artículo $0.- Norma $0.', range(1, 101))));
		foreach (['Clínica/equipo.txt', 'Clínica/ficha.txt', 'Clínica/comité/acta.txt', 'Reservada/plan.txt', 'propio.txt', 'prestado.txt'] as $name) {
			self::indexed(self::$directora, $name, 'Un documento.');
		}
		self::shareWithPerson(self::$directora, '/prestado.txt', self::$medico);
		self::indexed(self::$medico, 'propio.txt', 'Un documento.');
		self::keptFromHim('comité');
		self::withEmbeddingModel(static function (): void {
			self::until(static fn (): bool => self::waiting(self::$directora) === self::waits(toPrepare: 7), 'they lack their vectors');
			self::assertSame(self::waits(toPrepare: 5), self::waiting(self::$medico));

			// With nothing of it told to the index yet, what nobody may be given and what changed since it was read count no more.
			self::transfer(self::$directora, 'MOVE', 'Clínica/ficha.txt', 'Unidades/Recursos Humanos/ficha.txt');
			self::uploadTagged('Clínica/equipo.txt', 'Otra cosa.');
			self::assertSame(self::waits(toPrepare: 5), self::waiting(self::$directora));
			self::assertSame(self::waits(toPrepare: 3), self::waiting(self::$medico));
			self::whileReservadaIsProtected(static function (): void {
				self::until(static fn (): bool => self::waiting(self::$directora) === self::waits(toPrepare: 4), 'the protected one is not counted');
				self::assertSame(self::waits(toPrepare: 2), self::waiting(self::$medico));
			});
		});
	}

	/** Last: every document of this class held the tag. */
	public function testNoTextIsInTheLog(): void {
		self::assertSame([], self::logsHolding(self::$tag));
	}

	/** @return list<string> what the reader was asked with so far, a document each */
	private static function asks(): array {
		return @file(self::$dir . '/asks', FILE_IGNORE_NEW_LINES) ?: [];
	}

	/** What $person is told of the documents that wait for the night. */
	private static function waiting(string $person): array {
		$answer = self::ocs($person, 'GET', self::SEARCH . '/waiting');
		self::assertSame(200, $answer['status'], json_encode($answer['data']));
		return $answer['data'];
	}

	/** The same, when so many wait for their vectors or to be read, $more of those that there are. */
	private static function waits(int $toPrepare = 0, int $toRead = 0, bool $more = false): array {
		return ['toPrepare' => ['count' => $toPrepare, 'more' => $more && $toPrepare > 0], 'toRead' => ['count' => $toRead, 'more' => $more && $toRead > 0]];
	}

	private static function whileReservadaIsProtected(callable $run): void {
		self::protectedFolders('Reservada');
		try {
			$run();
		} finally {
			self::occ('config:app:delete', 'ia', 'protected_folders');
		}
	}

	/** Runs $run on a server with an embedding model, whose Engine is stopped. */
	private static function withEmbeddingModel(callable $run): void {
		self::embeddingsAt(json_encode(['url' => 'http://' . self::NOWHERE . '/', 'model' => 'uno']));
		try {
			$run();
		} finally {
			self::embeddingsAt('[]');
		}
	}

	/** The scheduler's own run of the index's job, if Nextcloud lets it have it. */
	private static function scheduler(): void {
		self::occ('background-job:worker', '--once', self::INDEX_JOB);
	}
}
