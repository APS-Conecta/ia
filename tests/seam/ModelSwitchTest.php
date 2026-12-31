<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Tests\Seam;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * «Modelo» (APS-Conecta/ia#134): Nextcloud's admins switch the Model to another the «IA» contract
 * (gestion-aio's CONTEXT.md) offers. The new Model downloads, answers, is pointed at and only then
 * is the replaced one deleted; a failure at any step leaves the old one in use, says why and deletes
 * what the switch downloaded (APS-Conecta/ia#251). The harness's own engine proves the switch with
 * real Models, small ones; the outcomes it can't be made to have come from fixtures/engine.php, on
 * the connector's address too, as on the suite.
 */
final class ModelSwitchTest extends SeamTestCase {
	private const SETTINGS = '/apps/ia/api/v1/admin/settings';
	private const MODEL = '/apps/ia/api/v1/admin/model';
	private const GPU = '/apps/ia/api/v1/admin/gpu';
	private const CONNECTOR = 'integration_openai';
	/** What the test moves in the connector and puts back: its address, its Model and that Model's own setting. */
	private const KEYS = ['url', 'default_completion_model_id', 'llm_extra_params'];
	private const CONTRACT = ['engine_url', 'models', 'preselected_model', 'off_list_model', 'gpu_vendor'];
	private const NO_THINKING = '{"reasoning_effort": "none"}';
	/** The harness's engine, and small Models of its registry: 92 MB that answers and 46 MB that only embeds. */
	private const OLLAMA = 'http://ollama:11434/';
	private const SMALL = 'smollm:135m';
	private const EMBEDS = 'all-minilm:22m';
	/** The harness's Model (Makefile, MODEL). */
	private const PINNED = 'gemma4:e2b';
	private const PORT = 11500;
	private const STAND_IN = 'http://127.0.0.1:' . self::PORT . '/';
	/** An address where no engine answers. */
	private const NOBODY = 'http://127.0.0.1:' . (self::PORT + 1) . '/';
	/** The Model in use on the stand-in, and one to switch to. */
	private const OLD = 'viejo:e2b';
	private const NEW = 'nuevo:e4b';
	/** The switch to NEW while the stand-in holds its download half-way. */
	private const HALF = ['model' => self::NEW, 'name' => 'Modelo nuevo', 'step' => 'download', 'progress' => 33, 'error' => null];
	/** Minutes just under and just over 20: a worker's run, 5, and its last task's longest, 15, after which nothing can still ask the replaced Model. */
	private const DRAINING = 18;
	private const DRAINED = 21;
	private const OFF_LIST = 'El modelo que usa «IA» ya no está en la lista de modelos aprobados';

	private static string $admin;
	private static string $dir;
	/** @var resource */
	private static $engine;
	/** @var array<string, string> the connector's settings before the class */
	private static array $before;

	/** The connector's Model as connector() left it. */
	private static string $inUse;

	public static function setUpBeforeClass(): void {
		self::$admin = self::admin();
		foreach (self::KEYS as $key) {
			self::$before[$key] = trim(self::occ('config:app:get', self::CONNECTOR, $key));
		}
		self::$dir = sys_get_temp_dir() . '/ia-engine-' . bin2hex(random_bytes(4));
		mkdir(self::$dir);
		self::$engine = proc_open(['setsid', PHP_BINARY, '-S', '127.0.0.1:' . self::PORT, __DIR__ . '/fixtures/engine.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes,
			null, ['ENGINE_DIR' => self::$dir, 'PHP_CLI_SERVER_WORKERS' => '4'] + getenv());
		self::until(static fn (): bool => @fsockopen('127.0.0.1', self::PORT) !== false, 'the stand-in engine listens');
	}

	protected function setUp(): void {
		array_map(unlink(...), glob(self::$dir . '/*'));
		self::forget();
	}

	public static function tearDownAfterClass(): void {
		self::forget();
		foreach (self::$before as $key => $value) {
			self::occ('config:app:set', self::CONNECTOR, $key, '--value=' . $value);
		}
		foreach (self::CONTRACT as $key) {
			self::occ('config:app:delete', 'ia', $key);
		}
		// Its whole process group (setsid): the built-in server doesn't end its workers.
		posix_kill(-proc_get_status(self::$engine)['pid'], SIGTERM);
		array_map(unlink(...), glob(self::$dir . '/*'));
		rmdir(self::$dir);
		self::workerRenewed();
		self::settle();
		parent::tearDownAfterClass();
	}

	public function testModeloListsExactlyWhatTheContractOffersAndNothingWithoutOne(): void {
		foreach (self::CONTRACT as $key) {
			self::occ('config:app:delete', 'ia', $key);
		}
		self::assertSame(['allowed' => true, 'offered' => [], 'offList' => false, 'switch' => null, 'replaced' => []], self::view(), 'a server with no contract');
		self::assertSame(422, self::switchTo(self::NEW)['status']);

		self::contractOf([self::model(self::OLD), self::model('grande:12b', 'Modelo grande', 7.7), ['model' => 'sin-nombre:1b']]);
		self::connector(self::STAND_IN . 'v1', self::OLD . '-aps');
		self::assertSame([
			['model' => self::OLD, 'name' => 'Modelo viejo', 'downloadGb' => 1.5],
			['model' => 'grande:12b', 'name' => 'Modelo grande', 'downloadGb' => 7.7],
		], self::view()['offered']);
		self::assertSame(self::OLD, self::ocs(self::$admin, 'GET', self::SETTINGS)['data']['models']['model'], 'the Model in use, without the suffix the suite builds it with');

		self::connector('http://otra-maquina:11434/v1', self::OLD);
		self::assertSame([], self::view()['offered'], 'the connector points at another machine, where nothing is this server\'s to switch');
		self::assertSame(422, self::switchTo('grande:12b')['status']);
		self::assertSame([], self::calls());
	}

	public function testOnlyANextcloudAdminSwitches(): void {
		self::standIn(self::NEW);
		$head = self::person();
		$group = self::group($head);
		self::asDelegatedAdmin($group, static function () use ($head): void {
			$view = self::ocs($head, 'GET', self::SETTINGS)['data']['modelSwitch'];
			self::assertFalse($view['allowed']);
			self::assertSame([self::OLD, self::NEW], array_column($view['offered'], 'model'));
			self::assertSame(403, self::switchTo(self::NEW, $head)['status'], 'a delegated administrator of «IA»');
			self::assertSame(200, self::ocs($head, 'GET', self::GPU)['status']);
			$staff = self::person();
			self::assertSame(403, self::switchTo(self::NEW, $staff)['status']);
			self::assertSame(403, self::ocs($staff, 'GET', self::GPU)['status']);
		});
		self::assertNull(self::view()['switch']);
		self::assertUnchanged();
	}

	/** APS-Conecta/ia#250. */
	public function testTheCardIsUnusedOnlyWhenTheContractNamesOneAndTheLoadedModelInUseHasNothingOnIt(): void {
		self::standIn(self::NEW);
		$built = self::OLD . '-aps';
		self::loaded([$built => 0]);
		self::assertFalse(self::gpuUnused(), 'a contract of before the key');
		self::card('');
		self::assertFalse(self::gpuUnused(), 'a server without a card');
		self::assertSame([], self::calls(), 'with no card the engine is not asked');

		foreach (['nvidia', 'amd', 'intel'] as $vendor) {
			self::card($vendor);
			self::assertTrue(self::gpuUnused(), $vendor);
		}
		foreach ([
			'nothing loaded' => [],
			'another Model loaded' => ['bge-m3:latest' => 0, self::NEW => 0],
			'one byte on the card' => [$built => 1],
			'all of it on the card, and another Model on the processor' => [$built => 4_600_000_000, 'bge-m3:latest' => 0],
		] as $case => $models) {
			self::loaded($models);
			self::assertFalse(self::gpuUnused(), $case);
		}

		self::connector(self::STAND_IN . 'v1', self::OLD);
		self::loaded([self::OLD => 0]);
		self::assertTrue(self::gpuUnused(), 'a Model the suite has not built its own from');

		self::contractOf([self::model(self::OLD)], self::NOBODY);
		self::assertFalse(self::gpuUnused(), 'an engine that does not answer');
	}

	public function testAModelTheContractDoesNotOfferOrTheOneInUseIsRefused(): void {
		self::standIn(self::NEW);
		foreach (['no-esta:1b', '../../' . self::NEW, self::NEW . '-aps', '', self::OLD] as $model) {
			$answer = self::switchTo($model);
			self::assertSame(422, $answer['status'], $model);
			self::assertNotSame('', trim($answer['data']['message']), $model);
		}
		self::assertNull(self::view()['switch']);
		self::assertSame([], self::calls());
	}

	public function testTheReplacedModelIsDeletedOnlyOnceNothingCanAskItAndNoOtherIs(): void {
		self::standIn(self::NEW);
		$started = self::switchTo(self::NEW);
		self::assertSame(200, $started['status'], json_encode($started['data']));
		self::assertSame(['model' => self::NEW, 'name' => 'Modelo nuevo', 'step' => 'waiting', 'progress' => 0, 'error' => null], $started['data']['modelSwitch']['switch']);
		self::assertSame(self::OLD . '-aps', self::pointed(), 'the request itself moves nothing');

		self::switchJob();
		$asked = self::calls();
		self::assertSame(['/api/show ' . self::NEW, '/api/pull ' . self::NEW, '/api/generate ' . self::NEW], $asked);
		self::assertSame([self::NEW, ''], [self::pointed(), self::extra()], 'the new Model, with none of the old one\'s settings');
		self::assertSame(['switch' => null, 'replaced' => [self::OLD]], array_intersect_key(self::view(), ['switch' => 0, 'replaced' => 0]));

		// A worker that started before the switch may still ask the old one.
		self::drained(self::DRAINING);
		self::assertSame($asked, self::calls());
		self::assertSame([self::OLD], self::view()['replaced']);

		self::drained();
		$built = self::OLD . '-aps';
		self::assertSame(['/api/generate ' . self::OLD, '/api/delete ' . self::OLD, "/api/generate $built", "/api/delete $built"], array_slice(self::calls(), count($asked)), 'the engine lets go of each tag before it deletes it');
		self::assertSame([], self::view()['replaced']);
	}

	public function testAReplacedModelTheEngineDoesNotSayItLetGoOfIsDeletedAllTheSame(): void {
		self::standIn(self::NEW);
		self::switchTo(self::NEW);
		self::switchJob();
		$address = '127.0.0.1:' . (self::PORT + 2);
		// An engine that hangs up on every call but a delete.
		$engine = proc_open([PHP_BINARY, '-r', <<<'PHP'
			$server = stream_socket_server('tcp://' . $argv[1]);
			while ($call = stream_socket_accept($server, -1)) {
				if (str_starts_with((string)fgets($call), 'DELETE ')) {
					fwrite($call, "HTTP/1.1 200 OK\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
					// Closed with the rest of the call unread, the answer could be lost.
					stream_socket_shutdown($call, STREAM_SHUT_WR);
					stream_get_contents($call);
				}
				fclose($call);
			}
			PHP, $address], [], $pipes);
		try {
			self::until(static fn (): bool => @stream_socket_client("tcp://$address") !== false, 'the engine that hangs up listens');
			self::contractOf([self::model(self::OLD), self::model(self::NEW)], "http://$address/");
			self::drained();
			self::assertSame([], self::view()['replaced']);
		} finally {
			proc_terminate($engine);
			proc_close($engine);
		}
	}

	public function testAReplacedModelSomebodyPutBackIsNotDeleted(): void {
		self::standIn(self::NEW);
		self::switchTo(self::NEW);
		self::switchJob();
		self::connector(self::STAND_IN . 'v1', self::OLD);
		self::drained();
		self::assertSame([], self::deleted());
		self::assertSame([], self::view()['replaced']);
	}

	public function testTheNewModelsOwnSettingGoesWithItAndWithNoneInUseNothingIsReplaced(): void {
		$setting = '{"reasoning_effort": "low"}';
		self::contractOf([self::model(self::OLD), ['settings' => ['llm_extra_params' => $setting]] + self::model(self::NEW)]);
		self::connector(self::STAND_IN . 'v1', '');
		self::switchTo(self::NEW);
		self::switchJob();
		self::assertSame([self::NEW, $setting], [self::pointed(), self::extra()]);
		self::assertSame([], self::view()['replaced']);
	}

	public function testAReplacedModelTheEngineCannotDeleteYetIsTriedAgain(): void {
		self::standIn(self::NEW, 'fijo:e2b');
		self::switchTo(self::NEW);
		self::switchJob();
		self::drained();
		self::assertSame(['fijo:e2b'], self::view()['replaced']);
		self::assertSame(self::NEW, self::pointed());
	}

	/** @return array<string, array{string, string, list<string>}> the Model, the reason and the engine's calls */
	public static function failures(): array {
		return [
			'the disk is full' => ['lleno:e4b', 'No hay espacio en el disco del servidor para descargarlo. Lo que alcanzó a bajar se borra cuando el motor se reinicie, si ya pasó una hora.', ['/api/pull']],
			'the engine stops half-way' => ['cortado:e4b', 'El motor se detuvo a mitad de la descarga.', ['/api/pull']],
			'the new Model does not answer' => ['mudo:e4b', 'Se descargó, pero no respondió a la prueba.', ['/api/pull', '/api/generate']],
		];
	}

	/** @param list<string> $paths */
	#[DataProvider('failures')]
	public function testAFailureLeavesTheOldModelInUseAndSaysWhy(string $model, string $reason, array $paths): void {
		self::standIn($model);
		self::backupHalfADayAway();
		self::assertSame(200, self::switchTo($model)['status']);
		self::switchJob();
		self::assertSame($reason, self::view()['switch']['error']);
		self::assertUnchanged($model);
		self::assertSame(array_map(static fn (string $path): string => "$path $model", ['/api/show', ...$paths]), array_slice(self::calls(), 0, 1 + count($paths)));
		self::assertSame([], self::view()['replaced']);

		// It ended: nothing goes on by itself, and the admin may try again.
		self::tick();
		self::assertSame([], self::switchJobs());
		self::assertSame(200, self::switchTo($model)['status']);
	}

	/** @return array<string, array{string}> what the Engine holds before the switch, after the Model's tag */
	public static function heldBefore(): array {
		return ['the Model itself' => [''], 'the one the suite built from it' => ['-aps']];
	}

	#[DataProvider('heldBefore')]
	public function testAFailureDeletesNoModelTheEngineHeldBeforeTheSwitch(string $built): void {
		self::standIn('mudo:e4b');
		file_put_contents(self::$dir . '/held', "mudo:e4b$built\n");
		self::switchTo('mudo:e4b');
		self::switchJob();
		self::assertSame('Se descargó, pero no respondió a la prueba.', self::view()['switch']['error']);
		self::assertUnchanged();
		self::tick();
		self::assertSame([], self::switchJobs(), 'nothing is left to delete');
	}

	public function testADownloadInVainTheEngineCannotDeleteYetIsTriedAgain(): void {
		self::standIn('mudo:fijo');
		self::switchTo('mudo:fijo');
		self::switchJob();
		self::assertSame(['mudo:fijo'], self::deleted());
		self::assertSame([], self::view()['replaced'], 'no work ever began with it');
		self::tick();
		self::listedJob();
		self::assertSame(['mudo:fijo', 'mudo:fijo'], self::deleted());
	}

	public function testAModelTheListLosesBeforeItsTurnIsNotDownloaded(): void {
		self::standIn(self::NEW);
		self::switchTo(self::NEW);
		self::contractOf([self::model(self::OLD)]);
		self::switchJob();
		self::assertSame('Ya no está en la lista de este servidor.', self::view()['switch']['error']);
		self::assertSame([], self::calls());
		self::assertUnchanged();
	}

	public function testAnEngineThatDoesNotAnswerLeavesTheOldModelInUse(): void {
		self::contractOf([self::model(self::OLD), self::model(self::NEW)], self::NOBODY);
		self::connector(self::NOBODY . 'v1', self::OLD . '-aps');
		self::switchTo(self::NEW);
		self::switchJob();
		self::assertSame('El motor no responde.', self::view()['switch']['error']);
		self::assertUnchanged();
	}

	public function testTheDownloadShowsItsProgressAloneAndGoesOnAfterARestart(): void {
		self::standIn(self::NEW, self::OLD, self::model('otro:e4b'));
		// Nextcloud restarts half-way: the job dies with it, and the next tick's goes on.
		self::halfWay(static function (): void {
			$second = self::switchTo('otro:e4b', self::admin());
			self::assertSame([422, 'Ya hay un cambio de modelo en curso. Espera a que termine.'], [$second['status'], $second['data']['message']]);
			// The scheduler's next tick asks for the job again: the one at work has it.
			self::tick();
			self::switchJob();
			self::assertSame(['/api/show ' . self::NEW, '/api/pull ' . self::NEW], self::calls());
			self::assertSame([], self::view()['replaced']);
			self::assertSame(self::HALF, self::view()['switch']);
		});
		self::assertUnchanged();
		unlink(self::$dir . '/hold');
		self::tick();
		self::switchJob();
		self::assertSame(['/api/show ' . self::NEW, '/api/pull ' . self::NEW, '/api/pull ' . self::NEW, '/api/generate ' . self::NEW], self::calls());
		self::assertSame(self::NEW, self::pointed());
	}

	public function testASwitchTheNightlyBackupCutsGoesOnAfterItWithWhatItDownloaded(): void {
		self::standIn(self::NEW);
		$asked = ['/api/show ' . self::NEW, '/api/pull ' . self::NEW];
		self::halfWay(static function ($job): void {
			self::backupTime(gmdate('H:i'));
			touch(self::$dir . '/cut');
			unlink(self::$dir . '/hold');
			proc_close($job);
		});
		self::assertSame(self::HALF, self::view()['switch'], 'the backup explains why the engine stopped');
		self::assertUnchanged();

		unlink(self::$dir . '/cut');
		self::tick();
		self::switchJob();
		self::assertSame([$asked, self::HALF], [self::calls(), self::view()['switch']], 'the engine is asked nothing until the pause is over');

		self::drained();
		self::assertSame([...$asked, '/api/pull ' . self::NEW, '/api/generate ' . self::NEW], self::calls(), 'nothing it downloaded was deleted');
		self::assertSame(self::NEW, self::pointed());
		self::assertSame(['switch' => null, 'replaced' => [self::OLD]], array_intersect_key(self::view(), ['switch' => 0, 'replaced' => 0]));
	}

	public function testADownloadInVainIsDeletedAlsoWhenARestartCutTheSwitch(): void {
		self::standIn(self::NEW);
		self::halfWay(static function (): void {
		});
		// The engine ended the download, and the suite's list changed, before the job goes on.
		file_put_contents(self::$dir . '/held', self::NEW . "\n");
		self::contractOf([self::model(self::OLD)]);
		self::tick();
		self::switchJob();
		self::assertSame('Ya no está en la lista de este servidor.', self::view()['switch']['error']);
		self::assertUnchanged(self::NEW);
	}

	public function testAModelTheServerStopsOfferingDuringItsDownloadIsNotPutInUse(): void {
		self::standIn(self::NEW);
		self::halfWay(static function ($job): void {
			self::connector('http://otra-maquina:11434/v1', self::OLD . '-aps');
			unlink(self::$dir . '/hold');
			proc_close($job);
		});
		self::assertSame('Ya no está en la lista de este servidor.', self::view()['switch']['error'] ?? null);
		self::assertSame([], self::view()['replaced']);
		self::assertUnchanged(self::NEW);
		self::assertSame(['/api/show ' . self::NEW, '/api/pull ' . self::NEW, '/api/generate ' . self::NEW], array_slice(self::calls(), 0, 3));
	}

	public function testOfTwoAdminsWhoSwitchAtOnceOneIsRefused(): void {
		self::standIn(self::NEW);
		$statuses = self::postedAtOnce([self::$admin, self::admin()], self::MODEL, ['model' => self::NEW]);
		sort($statuses);
		self::assertSame([200, 422], $statuses);
	}

	public function testAModelThatLeftTheListKeepsAnsweringAndTheAdminsAreToldOnce(): void {
		self::standIn(self::NEW);
		$told = count(self::notified(self::$admin, self::OFF_LIST));
		self::tick();
		self::assertCount($told, self::notified(self::$admin, self::OFF_LIST), 'the Model in use is on the list');

		self::occ('config:app:set', 'ia', 'off_list_model', '--type=string', '--value=' . self::OLD);
		self::assertTrue(self::view()['offList']);
		self::tick();
		self::tick();
		$notified = self::notified(self::$admin, self::OFF_LIST);
		self::assertCount($told + 1, $notified, 'told once, however many ticks');
		self::assertStringEndsWith('#configuracion', $notified[0]['link']);
		self::assertUnchanged();

		// The contract names it until the suite's next run: once another is in use, it says nothing of that one.
		self::connector(self::STAND_IN . 'v1', self::NEW);
		self::assertFalse(self::view()['offList']);
		self::tick();
		self::connector(self::STAND_IN . 'v1', self::OLD);
		self::tick();
		self::assertCount($told + 2, self::notified(self::$admin, self::OFF_LIST), 'told anew when it happens anew');
	}

	/** The whole switch on the harness's engine, while a Review is being written: the acceptance criterion, with small Models. */
	public function testASwitchWhileTheModelWritesEndsWithTheNewOneAnsweringThroughTheConnectorAndTheOldOneDeleted(): void {
		$old = 'ia-prueba:e2b';
		foreach ([$old, "$old-aps"] as $copy) {
			self::ollama('POST', 'copy', ['source' => self::PINNED, 'destination' => $copy]);
		}
		self::contractOf([self::model($old), self::model(self::SMALL, 'SmolLM 135M', 0.1)], self::OLLAMA);
		self::connector(self::OLLAMA . 'v1', "$old-aps");
		self::workerRenewed();
		try {
			$owner = self::person();
			$created = self::ocs($owner, 'POST', '/apps/ia/api/v1/reviews', ['fileId' => self::upload($owner, 'curacion.txt', (string)file_get_contents(__DIR__ . '/fixtures/curacion-corto.txt'))]);
			self::assertSame(201, $created['status']);
			self::until(static fn (): bool => array_column(self::tasks(), 'status') === ['STATUS_RUNNING'], 'the Model writes the Review', 300);

			self::assertSame(200, self::switchTo(self::SMALL)['status']);
			self::switchJob();
			self::assertSame(['switch' => null, 'replaced' => [$old]], array_intersect_key(self::view(), ['switch' => 0, 'replaced' => 0]));
			self::assertSame([self::SMALL, ''], [self::pointed(), self::extra()]);
			self::reviewed($owner, $created['data']['review']['id'], 900);

			self::workerRenewed();
			exec('php scripts/model-check.php ' . self::SMALL . ' sha256:' . self::held()[self::SMALL] . ' 2>&1', $said, $status);
			self::assertSame(0, $status, 'the new Model answers through TaskProcessing and the connector: ' . implode("\n", $said));

			// Loaded until the engine is told otherwise (APS-Conecta/gestion-aio#774); a copy has the digest of the pinned Model.
			self::ollama('POST', 'generate', ['model' => "$old-aps", 'keep_alive' => -1]);
			$loaded = static fn (): bool => in_array(self::held()[self::PINNED], array_column(self::ollama('GET', 'ps')['models'], 'digest'), true);
			self::assertTrue($loaded(), 'the replaced Model is still in the engine\'s memory');
			self::drained();
			self::until(static fn (): bool => !$loaded(), 'the replaced Model leaves the engine\'s memory');
			self::assertSame([self::PINNED, self::SMALL], array_values(array_intersect([$old, "$old-aps", self::PINNED, self::SMALL], array_keys(self::held()))), 'the replaced Model goes, both its tags, and no other');
		} finally {
			self::drop(self::SMALL, $old, "$old-aps");
		}
	}

	public function testTheEnginesOwnRefusalsLeaveTheOldModelInUse(): void {
		$missing = 'ia-no-existe:1b';
		self::contractOf([self::model(self::PINNED), self::model($missing), self::model(self::EMBEDS)], self::OLLAMA);
		self::connector(self::OLLAMA . 'v1', self::PINNED);
		try {
			foreach ([$missing => 'El motor no pudo descargarlo. Revisa que el servidor tenga conexión a internet.', self::EMBEDS => 'Se descargó, pero no respondió a la prueba.'] as $model => $reason) {
				self::switchTo($model);
				self::switchJob();
				self::assertSame($reason, self::view()['switch']['error']);
				self::assertSame(self::PINNED, self::pointed());
				self::assertArrayHasKey(self::PINNED, self::held());
				self::assertArrayNotHasKey($model, self::held(), 'what the switch downloaded in vain');
			}
			// One it held before the switch stays.
			self::ollama('POST', 'pull', ['model' => self::EMBEDS, 'stream' => false]);
			self::switchTo(self::EMBEDS);
			self::switchJob();
			self::assertSame('Se descargó, pero no respondió a la prueba.', self::view()['switch']['error']);
			self::assertArrayHasKey(self::EMBEDS, self::held());
		} finally {
			self::drop(self::EMBEDS);
		}
	}

	/** What «Modelo» shows $person. */
	private static function view(?string $person = null): array {
		return self::ocs($person ?? self::$admin, 'GET', self::SETTINGS)['data']['modelSwitch'];
	}

	/** @return array{status: int, data: mixed} $person's answer to switching to $model */
	private static function switchTo(string $model, ?string $person = null): array {
		return self::ocs($person ?? self::$admin, 'POST', self::MODEL, ['model' => $model]);
	}

	/** Whether «Modelo» would say that the card isn't used. */
	private static function gpuUnused(): bool {
		$answer = self::ocs(self::$admin, 'GET', self::GPU);
		self::assertSame(200, $answer['status'], json_encode($answer['data']));
		return $answer['data']['unused'];
	}

	/** Writes the card's vendor in the «IA» contract, '' on a server without one. */
	private static function card(string $vendor): void {
		self::occ('config:app:set', 'ia', 'gpu_vendor', '--type=string', '--value=' . $vendor);
	}

	/** @param array<string, int> $models the Models the stand-in has loaded, each one's bytes on the card by its tag */
	private static function loaded(array $models): void {
		file_put_contents(self::$dir . '/loaded', json_encode((object)$models));
	}

	/**
	 * Runs $then with the process of the job that switches to NEW, once its download is held half-way. A job
	 * $then leaves at work is killed, also when the test fails: it would keep the switch from every later
	 * test and move the connector.
	 *
	 * @param callable(resource): void $then
	 */
	private static function halfWay(callable $then): void {
		touch(self::$dir . '/hold');
		self::switchTo(self::NEW);
		$job = proc_open([PHP_BINARY, '/var/www/html/occ', 'background-job:execute', '--force-execute', self::jobId(self::SWITCH_JOB)], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
		try {
			self::until(static fn (): bool => self::view()['switch'] === self::HALF, 'the progress of the download shows');
			$then($job);
		} finally {
			if (is_resource($job)) {
				proc_terminate($job, 9);
				proc_close($job);
			}
		}
	}

	/** A Model as the «IA» contract carries it, which needs no connector setting of its own. */
	private static function model(string $tag, ?string $name = null, float $gb = 1.5): array {
		return ['model' => $tag, 'name' => $name ?? 'Modelo ' . strstr($tag, ':', true), 'download_gb' => $gb, 'settings' => (object)[]];
	}

	/** Writes the «IA» contract as the suite does (gestion-aio's local_ai.py, write_app_config). */
	private static function contractOf(array $models, string $engine = self::STAND_IN): void {
		self::occ('config:app:set', 'ia', 'engine_url', '--type=string', '--value=' . $engine);
		self::occ('config:app:set', 'ia', 'models', '--type=array', '--value=' . json_encode($models));
		self::occ('config:app:set', 'ia', 'preselected_model', '--type=string', '--value=' . $models[0]['model']);
		self::occ('config:app:set', 'ia', 'off_list_model', '--type=string', '--value=');
	}

	/** Points the connector at $url and $model, with the setting the suite's Models carry. */
	private static function connector(string $url, string $model): void {
		self::$inUse = $model;
		foreach (array_combine(self::KEYS, [$url, $model, self::NO_THINKING]) as $key => $value) {
			self::occ('config:app:set', self::CONNECTOR, $key, '--value=' . $value);
		}
	}

	/** The stand-in serves $old, as the suite builds it, and the contract offers $new and $more too. */
	private static function standIn(string $new, string $old = self::OLD, array ...$more): void {
		self::contractOf([self::model($old), self::model($new), ...$more]);
		self::connector(self::STAND_IN . 'v1', "$old-aps");
	}

	private static function pointed(): string {
		return trim(self::occ('config:app:get', self::CONNECTOR, 'default_completion_model_id'));
	}

	private static function extra(): string {
		return trim(self::occ('config:app:get', self::CONNECTOR, 'llm_extra_params'));
	}

	/** The connector is as it was and no Model was deleted but $vain, which the switch downloaded, both its tags. */
	private static function assertUnchanged(string ...$vain): void {
		self::assertSame([self::$inUse, self::NO_THINKING], [self::pointed(), self::extra()]);
		self::assertSame(array_merge(...array_map(static fn (string $model): array => [$model, "$model-aps"], $vain)), self::deleted());
	}

	/** @return list<string> the calls to the stand-in's own API, each «path model»; not the connector's */
	private static function calls(): array {
		return array_values(array_filter(@file(self::$dir . '/calls', FILE_IGNORE_NEW_LINES) ?: [], static fn (string $call): bool => str_starts_with($call, '/api/')));
	}

	/** @return list<string> the Models the stand-in was asked to delete */
	private static function deleted(): array {
		return array_values(array_map(static fn (string $call): string => explode(' ', $call)[1], array_filter(self::calls(), static fn (string $call): bool => str_starts_with($call, '/api/delete'))));
	}

	/** The scheduler's tick in $minutes and the job it asks for, if any: by default once nothing can still ask the replaced Model. */
	private static function drained(int $minutes = self::DRAINED): void {
		$minute = self::tickIn($minutes);
		// A health probe the tick sent ends here, not 21 minutes on.
		self::work($minute);
		self::listedJob($minute);
	}

	/** @return list<array<string, mixed>> the switch's jobs in the scheduler's list */
	private static function switchJobs(): array {
		return json_decode(self::occ('background-job:list', '--class=' . self::SWITCH_JOB, '--output=json'), true);
	}

	/** No switch, no replaced Model, no nightly backup and no job is left of an earlier test. */
	private static function forget(): void {
		foreach (['model_switch', 'model_replaced', 'backup_time'] as $key) {
			self::occ('config:app:delete', 'ia', $key);
		}
		// With nothing to do, it runs and leaves the list.
		self::listedJob();
	}

	/** The switch's job, when it is in the scheduler's list; at $minutes on the moved clock when given. */
	private static function listedJob(int $minutes = 0): void {
		if (self::switchJobs() !== []) {
			self::switchJob($minutes);
		}
	}

	/** The harness's engine's answer to $method on its API's $path; a refusal answers too. */
	private static function ollama(string $method, string $path, ?array $body = null): array {
		$context = stream_context_create(['http' => ['method' => $method, 'header' => 'Content-Type: application/json', 'content' => $body === null ? '' : json_encode($body), 'ignore_errors' => true, 'timeout' => 60]]);
		return json_decode((string)file_get_contents(self::OLLAMA . 'api/' . $path, false, $context), true) ?? [];
	}

	/** @return array<string, string> the Models the harness's engine holds, each tag's digest */
	private static function held(): array {
		return array_column(self::ollama('GET', 'tags')['models'], 'digest', 'name');
	}

	/** Deletes the test's own Models from the harness's engine; one it does not hold is no matter. */
	private static function drop(string ...$models): void {
		foreach ($models as $model) {
			self::ollama('DELETE', 'delete', ['model' => $model]);
		}
	}
}
