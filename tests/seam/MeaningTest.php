<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Tests\Seam;

/**
 * «Buscar en documentos» by meaning too (APS-Conecta/ia#213, ADR 0008): with the harness's embedding model, whose vectors
 * the index's upkeep makes, a question finds a passage it shares no word with. What the real one can't be made to do,
 * such as to hang or to refuse one text, comes from the stand-in of fixtures/engine.php.
 */
final class MeaningTest extends IndexTestCase {
	/** A question, a text that answers it with none of its words, and words that nothing here is near of. */
	protected const QUESTION = '¿Cuánto tiempo hay que conservar la ficha clínica?';
	private const MEANING = 'El archivo con los antecedentes médicos de cada paciente se guarda durante quince años.';
	private const NOBODY = 'xilófono desafinado';
	/** Seconds in which what the engine or the web server's app config holds up shows: an account may ask 30 questions a minute. */
	private const SHOWS = 20;
	/** Seconds after which a vector still comes in time, and those that a question may take when the engine never answers: the 10 it waits, and what a search takes on a slow machine. */
	private const LATE = 8;
	private const PROMPT = 13;

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		self::standInStarts('engine');
	}

	public static function tearDownAfterClass(): void {
		self::standInStops();
		parent::tearDownAfterClass();
	}

	protected function setUp(): void {
		parent::setUp();
		array_map(unlink(...), glob(self::$dir . '/*'));
		self::offHoursLater();
		self::emptied();
		// What earlier tests, of other classes too, left in line.
		self::sql('DELETE FROM *PREFIX*ia_index_files');
		// A Review that waits for Off hours goes before the index at night.
		self::sql("DELETE FROM *PREFIX*ia_runs WHERE state = 'waiting'");
		self::embeddingsAt(self::$embeddings);
	}

	public function testAQuestionThatSharesNoWordWithAPassageFindsItOnceItHasItsVector(): void {
		$file = self::put('Clínica/archivo.txt', self::MEANING);
		$other = self::put('Clínica/casino.txt', 'El casino sirve el almuerzo desde las doce y media.');
		self::assertSame([], self::found(self::$medico, self::QUESTION));
		self::assertSame([$file], self::found(self::$medico, 'antecedentes médicos'), 'by its words at once');
		self::indexJob();
		self::assertFoundByMeaning([$file, $other], self::$medico);
		self::assertSame([], self::found(self::$medico, self::NOBODY), 'nothing is near it');

		// A move keeps its vector, and a change of the file makes another.
		self::folder(self::$directora, 'Clínica/otra');
		self::transfer(self::$directora, 'MOVE', 'Clínica/archivo.txt', 'Clínica/otra/archivo.txt');
		self::indexJob();
		self::assertFoundByMeaning([$file, $other], self::$medico);
		self::assertSame('/Clínica/otra', self::ask(self::$medico, self::QUESTION)[0]['folder']);
		self::put('Clínica/otra/archivo.txt', 'La bicicleta se estaciona junto al portón norte.');
		self::indexJob();
		self::assertSame([], self::found(self::$medico, self::QUESTION));
	}

	public function testAnExactNumberStillFindsItsPassageFirst(): void {
		$articles = [
			'33' => 'Las personas pueden reclamar ante el prestador, que debe responder por escrito.',
			'34' => 'La Superintendencia de Salud vela por el cumplimiento de esta ley.',
			'35' => 'Las personas deben respetar el reglamento interno del establecimiento.',
			'35 bis' => 'Los funcionarios agredidos en su trabajo tienen derecho a defensa jurídica.',
			'35 ter' => 'El establecimiento denuncia los delitos contra su personal dentro de un día.',
			'35 quáter' => 'El personal recibe cada año un curso de primeros auxilios.',
			'35 sexies' => 'La dirección publica sus horarios de atención en la entrada.',
			'36' => 'Quien trate mal a un funcionario puede ser atendido en otro lugar.',
			'135' => 'Los montos se reajustan una vez al año.',
		];
		self::put('Clínica/ley.txt', implode("\n", array_map(static fn (string $n, string $text): string => "Artículo $n.- $text", array_map(strval(...), array_keys($articles)), $articles)));
		self::indexJob();
		$first = static fn (string $question): ?string => self::ask(self::$medico, $question)[0]['place'] ?? null;
		self::until(static fn (): bool => $first('¿me defiende un abogado si un paciente me golpea?') === 'Artículo 35 bis', 'the search goes by meaning too', self::SHOWS);
		$named = [];
		foreach (['35 bis', '35 quater', '35 quáter', '35 sexies', '35', '34', '135'] as $number) {
			$named[$number] = $first("artículo $number");
		}
		self::assertSame([
			'35 bis' => 'Artículo 35 bis',
			'35 quater' => 'Artículo 35 quáter',
			'35 quáter' => 'Artículo 35 quáter',
			'35 sexies' => 'Artículo 35 sexies',
			'35' => 'Artículo 35',
			'34' => 'Artículo 34',
			'135' => 'Artículo 135',
		], $named);
	}

	public function testWithNoVectorForTheQuestionTheSameSearchAnswersByWordsInAboutTheUsualTime(): void {
		$byMeaning = self::put('Clínica/archivo.txt', self::MEANING);
		$byWords = self::put('Clínica/conservar.txt', 'Conservar las vacunas entre dos y ocho grados.');
		self::indexJob();
		// Hers, as his 30 questions a minute go to the tests beside this one.
		$found = static fn (): array => self::found(self::$directora, self::QUESTION);
		self::until(static function () use ($byMeaning): bool {
			['passages' => $passages, 'wordsOnly' => $wordsOnly] = self::answer(self::$directora, self::QUESTION)['data'];
			$meant = in_array($byMeaning, array_column($passages, 'fileId'), true);
			self::assertSame(!$meant, $wordsOnly);
			return $meant;
		}, 'the search goes by meaning too', self::SHOWS);
		$off = [
			'the engine is stopped' => json_encode(['url' => 'http://' . self::NOWHERE . '/', 'model' => 'bge-m3:latest']),
			'the engine never answers' => self::standInModel('cualquiera'),
			'the contract gives none' => '[]',
			'the contract gives half' => json_encode(['url' => 'http://' . self::STAND_IN . '/']),
		];
		touch(self::$dir . '/hold');
		foreach ($off as $why => $embeddings) {
			self::embeddingsAt($embeddings);
			// The web server keeps app config for some seconds.
			self::until(static fn (): bool => $found() === [$byWords], "by words alone: $why", self::SHOWS);
			$asked = microtime(true);
			['id' => $id, 'passages' => $passages, 'wordsOnly' => $wordsOnly] = self::answer(self::$directora, self::QUESTION)['data'];
			self::assertLessThan(self::PROMPT, microtime(true) - $asked, $why);
			self::assertSame([[$byWords], true], [array_column($passages, 'fileId'), $wordsOnly], $why);
		}
		// It is not kept: the Question looked at again doesn't say it, nor does its Topic.
		self::assertArrayNotHasKey('wordsOnly', self::opened(self::$directora, $id));
		self::assertArrayNotHasKey('wordsOnly', self::ocs(self::$directora, 'GET', self::TOPICS . "/$id")['data']['questions'][0]);
		self::embeddingsAt(self::$embeddings);
		self::until(static fn (): bool => in_array($byMeaning, $found(), true), 'by meaning again', self::SHOWS);
	}

	public function testAQuestionWaitsForAVectorThatTakesSeconds(): void {
		self::embeddingsAt(self::standInModel('uno'));
		$file = self::put('Clínica/horario.txt', 'El vacunatorio abre a las ocho.');
		self::indexJob();
		self::until(static fn (): bool => self::found(self::$medico, self::NOBODY) === [$file], 'the search goes by meaning too', self::SHOWS);
		file_put_contents(self::$dir . '/late', (string)self::LATE);
		$asked = microtime(true);
		self::assertSame([$file], self::found(self::$medico, self::NOBODY));
		self::assertGreaterThanOrEqual(self::LATE, microtime(true) - $asked, 'the vector was late');
	}

	public function testTheNearestPassageThatItsPersonCanOpenDecidesWhetherAQuestionFindsByMeaning(): void {
		self::embeddingsAt(self::standInModel('uno'));
		self::folder(self::$directora, 'Clínica/aparte');
		// More passages than a search looks at, each as near as can be.
		$closed = self::put('Clínica/aparte/cerrado.txt', self::articles(51));
		$under = self::put('Clínica/lejos.txt', 'PARECIDO 46.');
		self::keptFromHim('aparte');
		self::indexJob();
		self::until(static fn (): bool => self::found(self::$directora, self::NOBODY) === array_fill(0, 6, $closed), 'the search goes by meaning too', self::SHOWS);
		$asked = self::textsAsked();
		self::assertSame([], self::found(self::$medico, self::NOBODY), 'what he can\'t open brings him nothing');
		self::assertSame($asked + 1, self::textsAsked(), 'his question had its vector');

		$near = self::put('Clínica/cerca.txt', 'PARECIDO 48.');
		self::indexJob();
		self::assertSame([$near, $under], self::found(self::$medico, self::NOBODY));
	}

	public function testARenamedFileIsFoundByItsNewNameWhichTheIndexDoesNotHold(): void {
		self::embeddingsAt(self::standInModel('uno'));
		$file = self::put('Clínica/pauta.txt', 'El vacunatorio abre a las ocho.');
		self::folder(self::$directora, 'Clínica/turnos');
		$other = self::put('Clínica/turnos/casino.txt', 'El casino abre a las doce.');
		self::indexJob();
		$byMeaning = static fn (): array => self::found(self::$medico, self::NOBODY);
		self::until(static fn (): bool => count($byMeaning()) === 2, 'the search goes by meaning too', self::SHOWS);
		self::assertSame([], self::found(self::$medico, 'VIOLETA'));

		// Of the two, only the file's own name counts. The engine refuses its vector once, which the log tells.
		$name = 'VIOLETA ' . bin2hex(random_bytes(4));
		self::transfer(self::$directora, 'MOVE', 'Clínica/pauta.txt', "Clínica/$name.txt");
		self::transfer(self::$directora, 'MOVE', 'Clínica/turnos', "Clínica/$name");
		touch(self::$dir . '/once');
		$asked = self::textsAsked();
		self::indexJob();
		// Its own twice, between them the check that the engine takes another text, and the text that keeps the model loaded.
		self::assertSame($asked + 4, self::textsAsked());
		self::assertSame([$file, $other], self::found(self::$medico, 'VIOLETA'));
		self::assertSame([$other, $file], $byMeaning());
		$held = json_encode(self::elastic('POST', 'ia-passages-*/_search', ['size' => 100]), JSON_UNESCAPED_UNICODE);
		self::assertStringContainsString('El vacunatorio abre', $held);
		self::assertStringNotContainsString('VIOLETA', $held);
		self::assertSame([], self::logsHolding($name));
		// A night of the tests after this one would read it, and its name find it there.
		self::remove(self::$directora, "Clínica/$name.txt");
	}

	public function testAFileThatIsGoneWithNoEventIsErasedInsteadOfGettingItsVector(): void {
		self::embeddingsAt(self::standInModel('uno'));
		self::put('se va.txt', 'Catastro de equipos.');
		unlink(self::home(self::$directora) . '/se va.txt');
		self::occ('files:scan', self::$directora);
		// Her first upload leaves a note of her whole home.
		self::sql('DELETE FROM *PREFIX*ia_index_files');
		self::indexJob();
		self::assertSame([], self::stored('Catastro de equipos.'));
	}

	public function testAPassageFoundByMeaningIsOnlyForWhoeverCanOpenItsFileNow(): void {
		// Every file says the same, so that whoever finds one by meaning would find them all.
		self::folder(self::$directora, 'Clínica/reservado');
		$invitados = self::group(self::$medico);
		self::teamFolder('Invitados', self::$direccion, $invitados);
		$files = [];
		foreach (['Clínica/equipo.txt', 'Clínica/cambia.txt', 'Clínica/se va.txt', 'Clínica/reservado/cerrado.txt', 'Dirección/acta.txt', 'Invitados/invitado.txt', 'propio.txt', 'prestado.txt', 'por vencer.txt'] as $name) {
			$files[$name] = self::put($name, self::MEANING);
		}
		$share = self::shareWithPerson(self::$directora, '/prestado.txt', self::$medico);
		$expiry = self::shareWithPerson(self::$directora, '/por vencer.txt', self::$medico);
		self::indexJob();
		// She can open nine and a search gives six: he, whom three are kept from, gets the other six.
		$his = array_diff_key($files, ['Dirección/acta.txt' => 0, 'propio.txt' => 0, 'Clínica/reservado/cerrado.txt' => 0]);
		self::keptFromHim('reservado');
		self::assertFoundByMeaning(array_values($his), self::$medico);
		self::assertCount(6, self::found(self::$directora, self::QUESTION));

		// One after another they leave his reach, with nothing read again, and at the very next search.
		$gone = [
			'por vencer.txt' => static fn () => self::sql("UPDATE *PREFIX*share SET expiration = '2026-01-01' WHERE id = $expiry"),
			'prestado.txt' => static fn () => self::ocs(self::$directora, 'DELETE', "/apps/files_sharing/api/v1/shares/$share"),
			'Invitados/invitado.txt' => static fn () => self::occ('groupfolders:group', (string)self::$folders['Invitados'], $invitados, '--delete'),
			'Clínica/se va.txt' => static fn () => self::transfer(self::$directora, 'MOVE', 'Clínica/se va.txt', 'Unidades/Recursos Humanos/se va.txt'),
			'Clínica/cambia.txt' => static fn () => self::upload(self::$directora, 'Clínica/cambia.txt', 'Otra cosa. ' . self::$tag),
		];
		foreach ($gone as $name => $leave) {
			$leave();
			unset($his[$name]);
			self::assertFoundByMeaning(array_values($his), self::$medico, $name);
		}
		self::assertNotContains($files['Clínica/se va.txt'], self::found(self::$directora, self::QUESTION), '«Recursos Humanos» is for nobody');
		self::assertCount(9, self::stored(self::MEANING), 'all of it is still in the index');
	}

	public function testVectorsGoBehindTheOtherWorkAndWaitForOffHoursWhenTheyAreMany(): void {
		self::embeddingsAt(self::standInModel('uno'));
		$waiting = static fn (): array => self::ocs(self::$medico, 'GET', self::SEARCH . '/waiting')['data']['toPrepare'];
		$none = ['count' => 0, 'more' => false];
		$few = self::put('Clínica/pocos.txt', self::articles(100));
		self::assertSame($none, $waiting(), 'a turn does these by day');
		self::whileAPieceIsTranscribed(static fn () => self::indexJob());
		self::backupTime(gmdate('H:i', time() + 10 * 60));
		self::indexJob();
		self::occ('config:app:delete', 'ia', 'backup_time');
		self::assertSame(0, self::textsAsked(), 'not while «IA» has other work, nor near the nightly backup');
		self::indexJob();
		self::assertSame(100, self::withVector('uno', $few));

		// A rename whose note is lost: the night finds it.
		$renamed = self::put('Clínica/pauta.txt', 'El vacunatorio abre a las ocho.');
		self::indexJob();
		self::assertSame(1, self::withVector('uno', $renamed));
		self::transfer(self::$directora, 'MOVE', 'Clínica/pauta.txt', 'Clínica/VIOLETA.txt');
		self::sql('DELETE FROM *PREFIX*ia_index_files WHERE state = 0');
		// One more than those of a day's documents.
		$many = self::put('Clínica/muchos.txt', self::articles(101));
		self::indexJob();
		self::assertSame(0, self::withVector('uno', $many));
		self::until(static fn (): bool => $waiting() === ['count' => 1, 'more' => false], 'he is told of the one that waits for the night', self::SHOWS);
		self::atNight(static fn () => self::until(static function () use ($many): bool {
			self::indexJob();
			return self::withVector('uno', $many) === 101;
		}, 'every passage has its vector'));
		self::assertSame($none, $waiting());
		self::assertSame($renamed, self::found(self::$medico, 'VIOLETA')[0]);
		$asked = self::textsAsked();
		self::atNight(static fn () => self::indexJob());
		self::assertSame($asked + 1, self::textsAsked(), 'the next night, only the text that keeps the model loaded');
	}

	public function testAnotherModelMakesAllVectorsAgainWithWordsAnsweringMeanwhile(): void {
		$file = self::put('Clínica/archivo.txt', self::MEANING);
		self::indexJob();
		self::assertFoundByMeaning([$file], self::$medico);
		self::embeddingsAt(self::standInModel('otro:v1.5'));
		self::until(static fn (): bool => self::found(self::$medico, self::QUESTION) === [], 'the first model\'s vectors answer no more', self::SHOWS);
		self::assertSame([$file], self::found(self::$medico, 'antecedentes médicos'));
		self::indexJob();
		self::assertFoundByMeaning([$file], self::$medico);
		self::assertSame(0, self::withVector('bge-m3:latest', $file), 'the old vectors are gone');
	}

	public function testAnEngineThatStopsHalfWayGoesOnWhereItWasAndATextItCannotTakeHoldsNobody(): void {
		self::embeddingsAt(self::standInModel('uno'));
		$file = self::put('Clínica/cinco.txt', "Artículo 1.- Uno.\nArtículo 2.- IMPOSIBLE.\nArtículo 3.- Tres.\nArtículo 4.- Cuatro.\nArtículo 5.- Cinco.");
		// The first; the second in vain; the check that the engine takes another text; the second again in vain; the third.
		file_put_contents(self::$dir . '/limit', '5');
		self::indexJob();
		self::assertSame(2, self::withVector('uno', $file));
		unlink(self::$dir . '/limit');
		$asked = self::textsAsked();
		self::indexJob();
		self::assertSame(4, self::withVector('uno', $file));
		// The two left, and the text that keeps the model loaded.
		self::assertSame($asked + 3, self::textsAsked());
		self::indexJob();
		self::assertSame($asked + 4, self::textsAsked(), 'nothing is asked for twice');
	}

	public function testATextRefusedOnceHasItsVectorAfterTheSameTurn(): void {
		self::embeddingsAt(self::standInModel('uno'));
		$file = self::put('Clínica/horario.txt', 'El vacunatorio abre a las ocho.');
		touch(self::$dir . '/once');
		self::indexJob();
		self::assertFileDoesNotExist(self::$dir . '/once', 'its first ask was refused');
		self::assertSame(1, self::withVector('uno', $file));
	}

	public function testEveryVectorIsMadeOnTheProcessorWhileTheContractSaysSo(): void {
		$usual = ['num_thread' => 2];
		$processor = ['num_thread' => 2, 'num_gpu' => 0];
		self::embeddingsAt(self::standInModel('uno'));
		self::put('Clínica/turnos.txt', self::articles(2));
		// The suite says it while a job makes vectors.
		touch(self::$dir . '/hold');
		$job = proc_open([PHP_BINARY, self::OCC, 'background-job:execute', '--force-execute', self::jobId('OCA\\Ia\\BackgroundJob\\IndexJob')], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
		self::until(static fn (): bool => self::textsAsked() === 1, 'the first passage is asked for');
		self::occ('config:app:set', 'ia', 'embeddings_device', '--value=cpu');
		unlink(self::$dir . '/hold');
		self::assertSame(0, proc_close($job));
		self::assertSame([$usual, $processor, $processor], self::optionsAsked(), 'two passages, and the text that keeps the model loaded');
		self::assertQuestionAskedWith($processor);

		foreach (['cuda', '', null] as $device) {
			self::occ(...['config:app:' . ($device === null ? 'delete' : 'set'), 'ia', 'embeddings_device', ...($device === null ? [] : ["--value=$device"])]);
			$why = json_encode($device);
			self::put('Clínica/turnos.txt', "El turno $why empieza a las ocho.");
			self::indexJob();
			self::assertSame([$usual, $usual], self::optionsAsked(), $why);
			self::assertQuestionAskedWith($usual);
		}
	}

	/** Last: every document of this class held the tag, and its questions these words. */
	public function testNoTextAndNoQuestionIsInTheLog(): void {
		self::assertNotSame([], self::logsHolding('The embedding model did not answer'), 'the failures are');
		foreach ([self::$tag, 'conservar la ficha', 'antecedentes médicos', self::NOBODY] as $text) {
			self::assertSame([], self::logsHolding($text));
		}
	}

	/** Uploads $text, with the tag at its end, as the directora's file $name and reads it into the index; its id. */
	private static function put(string $name, string $text): int {
		$file = self::upload(self::$directora, $name, "$text " . self::$tag);
		self::assertStringContainsString('Pasajes en el índice', self::occ('ia:index', (string)$file));
		return $file;
	}

	/**
	 * QUESTION, which shares no word with any document here, gives $person the files $files, each once. A question whose
	 * vector comes late is answered by words alone, that is with none, so an empty answer is asked for again.
	 */
	private static function assertFoundByMeaning(array $files, string $person, string $why = ''): void {
		$found = [];
		self::until(static function () use (&$found, $person): bool {
			$found = self::found($person, self::QUESTION);
			return $found !== [];
		}, 'the search goes by meaning too', self::SHOWS);
		self::assertEqualsCanonicalizing($files, $found, $why);
	}

	/** The contract with the stand-in's embedding model $model. */
	private static function standInModel(string $model): string {
		return json_encode(['url' => 'http://' . self::STAND_IN . '/', 'model' => $model]);
	}

	/** How many texts the stand-in was asked for so far. */
	private static function textsAsked(): int {
		return count(@file(self::$dir . '/calls') ?: []);
	}

	/** @return list<array<string, int>> the options of each text the stand-in was asked for since the last call */
	private static function optionsAsked(): array {
		$lines = @file(self::$dir . '/options') ?: [];
		@unlink(self::$dir . '/options');
		return array_map(static fn (string $line): array => json_decode($line, true), $lines);
	}

	/** A question's vector is asked for with $options, once the web server reads the contract again. */
	private static function assertQuestionAskedWith(array $options): void {
		self::until(static function () use ($options): bool {
			self::found(self::$medico, self::NOBODY);
			return self::optionsAsked() === [$options];
		}, 'a question asks with ' . json_encode($options), self::SHOWS);
	}

	/** A text of $count passages. */
	private static function articles(int $count): string {
		return implode("\n", array_map(static fn (int $n): string => "Artículo $n.- Norma $n.", range(1, $count)));
	}

	/** How many passages of $file have a vector of $model, read from Elasticsearch itself. */
	private static function withVector(string $model, int $file): int {
		$query = ['bool' => ['filter' => [['term' => ['file' => $file]], ['exists' => ['field' => self::vectorField($model)]]]]];
		return self::elastic('POST', 'ia-passages-*/_search', ['size' => 0, 'query' => $query])['hits']['total']['value'];
	}
}
