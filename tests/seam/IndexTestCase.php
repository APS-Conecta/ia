<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Tests\Seam;

use ZipArchive;

/**
 * What the tests of «Buscar en documentos» share (ADR 0008): its people and team folders, a question, and the index
 * asked of Elasticsearch itself, for what must not be in it.
 */
abstract class IndexTestCase extends SeamTestCase {
	protected const SEARCH = '/apps/ia/api/v1/search';
	protected const SEARCH_FOLDERS = self::SEARCH . '/folders';
	protected const QUESTIONS = '/apps/ia/api/v1/questions/';
	protected const TOPICS = '/apps/ia/api/v1/topics';
	protected const DOCUMENT_LIST = '/apps/ia/api/v1/document-list';
	protected const TYPE_OF = '/apps/ia/api/v1/admin/document-list/';
	protected const NOT_FOUND = ['status' => 404, 'data' => ['message' => 'Esta pregunta ya no está. Pregunta de nuevo.']];
	/** What a document says, the question it answers, and one that follows it. */
	protected const LAW = 'Los prestadores deben conservar la ficha clínica por al menos quince años.';
	protected const QUESTION = '¿Cuántos años se conserva la ficha clínica?';
	protected const FOLLOW_UP = '¿Y quién puede pedir una copia?';
	/** Where the stand-in for the Model listens. */
	protected const MODEL_STAND_IN = '127.0.0.1:8097';
	/** An address nothing answers at. */
	protected const NOWHERE = '127.0.0.1:9';
	/** Where a stand-in for the reader or for Elasticsearch listens. */
	protected const STAND_IN = '127.0.0.1:8098';
	/** Seconds in which what the engine or the web server's app config holds up shows: an account may ask 30 questions a minute. */
	protected const SHOWS = 20;
	/** Seconds to read all that the instance holds. */
	private const NIGHT = 900;
	/** What a group may do in a team folder of this class. */
	protected const PERMISSIONS = ['read', 'write', 'delete', 'share'];

	/** A word that every document and question of this class holds, to look for in the logs. */
	protected static string $tag;
	/** Two people of each test's own, so that no test spends another's questions per minute. */
	protected static string $directora;
	protected static string $medico;
	/** The group of the directors alone, the one of everybody here, and the one «Recursos Humanos» is for. */
	protected static string $direccion;
	protected static string $personal;
	protected static string $hr;
	/** @var array<string, int> the team folders, by name */
	protected static array $folders = [];
	/** Elasticsearch's address, the reader's and the embedding model's contract, as the instance has them. */
	protected static string $elastic;
	protected static string $reader;
	protected static string $embeddings;
	/** The connector's address of the Model, as the instance has it, and the folder and the process of its stand-in. */
	protected static string $connector;
	protected static string $modelDir;
	/** @var resource */
	private static $model;
	/** The folder and the process of the stand-in that a class runs from its first test to its last (standInStarts). */
	protected static string $dir;
	/** @var resource */
	private static $standIn;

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
		// By words alone, as before a document has its vectors: MeaningTest turns the embedding model on.
		self::$embeddings = trim(self::occ('config:app:get', 'ia', 'embeddings'));
		self::embeddingsAt('[]');
		// What a run before this one stored.
		self::emptied();
		self::$tag = 'marca' . bin2hex(random_bytes(4));
		// A question asks the Model for its answer: the stand-in's comes at once, and the real one goes on with its own work.
		self::$modelDir = sys_get_temp_dir() . '/ia-model-' . self::$tag;
		mkdir(self::$modelDir);
		self::$model = self::standInAt(self::MODEL_STAND_IN, ['ENGINE_DIR' => self::$modelDir], __DIR__ . '/fixtures/engine.php');
		self::$connector = trim(self::occ('config:app:get', 'integration_openai', 'url'));
		self::modelAt('http://' . self::MODEL_STAND_IN . '/v1');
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
		self::$folders = [];
		self::occ('config:system:delete', 'skeletondirectory');
		self::occ('log:manage', '--level=warning');
		self::embeddingsAt(self::$embeddings);
		self::modelAt(self::$connector);
		proc_terminate(self::$model);
		array_map(unlink(...), glob(self::$modelDir . '/*'));
		rmdir(self::$modelDir);
		parent::tearDownAfterClass();
	}

	protected function setUp(): void {
		self::$directora = self::person();
		self::$medico = self::person();
		foreach ([[self::$direccion, self::$directora], [self::$hr, self::$directora], [self::$personal, self::$directora], [self::$personal, self::$medico]] as [$group, $person]) {
			self::occ('group:adduser', $group, $person);
		}
	}

	/** Uploads a ZIP file of $pages images with a word in each as $person's file $name; its id. */
	protected static function scans(string $person, string $name, int $pages): int {
		$path = self::$modelDir . "/$name";
		$zip = new ZipArchive();
		$zip->open($path, ZipArchive::CREATE);
		for ($page = 1; $page <= $pages; $page++) {
			$zip->addFromString("$page.png", self::image('TELEFERICO'));
		}
		$zip->close();
		return self::upload($person, $name, (string)file_get_contents($path));
	}

	/** A page of a scan, with $word on it. */
	protected static function image(string $word): string {
		$small = imagecreate(130, 40);
		imagecolorallocate($small, 255, 255, 255);
		imagestring($small, 5, 20, 12, $word, imagecolorallocate($small, 0, 0, 0));
		ob_start();
		imagepng(imagescale($small, 130 * 5, 40 * 5, IMG_BICUBIC));
		return (string)ob_get_clean();
	}

	/** Makes the team folder $name for $groups, once in this class; a later call only adds groups. */
	protected static function teamFolder(string $name, string ...$groups): void {
		self::$folders[$name] ??= self::newTeamFolder($name, array_shift($groups), ...self::PERMISSIONS);
		foreach ($groups as $group) {
			self::occ('groupfolders:group', (string)self::$folders[$name], $group, ...self::PERMISSIONS);
		}
	}

	/** The id of the team folder $path, as the directora, who opens them all, finds it. */
	protected static function id(string $path): int {
		return self::file(self::$directora, $path)['fileId'];
	}

	/** Where $person's trash bin has the one file or folder that was called $name. */
	private static function trashed(string $person, string $name): string {
		$trash = "/remote.php/dav/trashbin/$person/trash";
		[, $list] = self::davTo($person, 'PROPFIND', $trash);
		self::assertSame(1, preg_match_all("~$trash/(" . preg_quote($name, '~') . '\.d\d+)/?<~', $list, $found), "$name is in the trash");
		return "$trash/{$found[1][0]}";
	}

	/** Brings the file or folder that was called $name back from $person's trash bin. */
	protected static function restored(string $person, string $name): void {
		$item = self::trashed($person, $name);
		self::assertSame(201, self::davTo($person, 'MOVE', $item, str_replace('/trash/', '/restore/', $item))[0]);
	}

	/** Erases it from there for good. */
	protected static function erased(string $person, string $name): void {
		self::assertSame(204, self::davTo($person, 'DELETE', self::trashed($person, $name))[0]);
	}

	/** Has the médico not open the folder $name of «Clínica», which stays one of his team folders. */
	protected static function keptFromHim(string $name): void {
		$clinica = (string)self::$folders['Clínica'];
		self::occ('groupfolders:permissions', $clinica, '--enable');
		self::occ('groupfolders:permissions', $clinica, '--user', self::$medico, $name, '--', '-read');
	}

	/** Uploads $text, with the tag at its end, as the directora's file $name; its id. */
	protected static function uploadTagged(string $name, string $text): int {
		return self::upload(self::$directora, $name, "$text " . self::$tag);
	}

	/** Uploads $text, with the tag at its end, as $person's file $name and reads it into the index, where it enters unless told; its id. */
	protected static function indexed(string $person, string $name, string $text, ?int $modified = null, bool $enters = true): int {
		$file = self::upload($person, $name, $text . ' ' . self::$tag, $modified);
		self::index($file, $enters);
		return $file;
	}

	protected static function index(int $file, bool $enters = true): void {
		self::assertMatchesRegularExpression($enters ? '/^Pasajes en el índice: [1-9]\d*\.$/' : '/^El archivo no entra en el índice\.$/', trim(self::occ('ia:index', (string)$file)));
	}

	/**
	 * What $question answers $person, without the Run that writes its answer, which the index's job would wait for.
	 *
	 * @return array{status: int, data: mixed}
	 */
	protected static function answer(string $person, string $question): array {
		$answer = self::ocs($person, 'POST', self::SEARCH, ['question' => $question]);
		self::sql("DELETE FROM *PREFIX*ia_runs WHERE kind = 'answer'");
		return $answer;
	}

	/** @return list<array<string, mixed>> the passages $question gives $person */
	protected static function ask(string $person, string $question): array {
		$answer = self::answer($person, $question);
		self::assertSame(200, $answer['status'], json_encode($answer['data']));
		return $answer['data']['passages'];
	}

	/** @return list<int> the files of the passages $question gives $person */
	protected static function found(string $person, string $question): array {
		return array_column(self::ask($person, $question), 'fileId');
	}

	/**
	 * @param array<string, int|string|list<int>> $filters
	 * @return array<string, mixed> the Document list that $filters leave $person
	 */
	protected static function documentList(string $person, array $filters = []): array {
		$answer = self::ocs($person, 'POST', self::DOCUMENT_LIST, $filters);
		self::assertSame(200, $answer['status'], json_encode($answer['data']));
		return $answer['data'];
	}

	/** What the Model answers from now on. */
	protected static function says(string $answer): void {
		file_put_contents(self::$modelDir . '/answer', $answer);
	}

	/** Keeps the Model's answers back until what it gives is unlocked or closed. @return resource */
	protected static function modelHeld() {
		$held = fopen(self::$modelDir . '/lock', 'c');
		flock($held, LOCK_EX);
		return $held;
	}

	/**
	 * @param ?list<int> $folders the ids of the team folders picked, sent only when given
	 * @return array<string, mixed> the Question $question of $person's as asking it answers, in the Topic that the Question $topic opened, or in one of its own
	 */
	protected static function asked(string $person, string $question, ?int $topic = null, ?array $folders = null): array {
		$answer = self::ocs($person, 'POST', self::SEARCH, ['question' => $question] + ($topic === null ? [] : ['topic' => $topic]) + ($folders === null ? [] : ['folders' => $folders]));
		self::assertSame(200, $answer['status'], json_encode($answer['data']));
		return $answer['data'];
	}

	/** @return array<string, mixed> $person's Question $id, as opening it answers */
	protected static function opened(string $person, int $id): array {
		$answer = self::ocs($person, 'GET', self::QUESTIONS . $id);
		self::assertSame(200, $answer['status'], json_encode($answer['data']));
		return $answer['data'];
	}

	/** @return array<string, mixed> the same, once its answer waits for nothing more */
	protected static function answered(string $person, int $id, int $seconds = self::SOON): array {
		self::until(static fn (): bool => !in_array(self::opened($person, $id)['answer']['state'], ['waiting', 'working'], true), 'the answer is written', $seconds);
		return self::opened($person, $id);
	}

	/** @return list<string> the texts in the index that hold $needle, read from Elasticsearch itself */
	protected static function stored(string $needle): array {
		$hits = self::elastic('POST', 'ia-passages-*/_search', ['size' => 10000])['hits']['hits'];
		return array_values(array_filter(array_column(array_column($hits, '_source'), 'text'), static fn (string $text): bool => str_contains($text, $needle)));
	}

	/** The Off hours of a night not compared yet, with $run in them: by default, allIsRead(). */
	protected static function atNight(?callable $run = null): void {
		self::occExit([], 'config:app:delete', 'ia', 'index_compared');
		self::offHoursNow();
		($run ?? self::allIsRead(...))();
		self::offHoursLater();
	}

	/** Runs the turns it takes, in Off hours, to look at and read all that waits. */
	protected static function allIsRead(): void {
		self::until(static function (): bool {
			self::indexJob();
			return self::rows('ia_index_files', 'state < 3') === [];
		}, 'every file is read', self::NIGHT);
	}

	/** Runs $run while the Speech model has a Piece of a Meeting: work of «IA» that goes before the index's. */
	protected static function whileAPieceIsTranscribed(callable $run): void {
		self::sql("INSERT INTO *PREFIX*ia_pieces (meeting_id, sequence, offset_ms, duration_ms, state) VALUES (0, 0, 0, 1000, 'transcribing')");
		try {
			$run();
		} finally {
			self::sql('DELETE FROM *PREFIX*ia_pieces WHERE meeting_id = 0');
		}
	}

	/** Deletes «IA»'s index, of whatever format. */
	protected static function emptied(): void {
		foreach (array_keys(self::elastic('GET', 'ia-passages-*')) as $index) {
			self::elastic('DELETE', $index);
		}
	}

	/**
	 * @param array<mixed>|string|null $body a string for a request of several lines
	 * @return array<mixed>
	 */
	protected static function elastic(string $method, string $path, array|string|null $body = null): array {
		$curl = curl_init(self::$elastic . "/$path");
		curl_setopt_array($curl, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Content-Type: application/json']]
			+ ($body === null ? [] : [CURLOPT_POSTFIELDS => is_string($body) ? $body : json_encode($body)]));
		$answer = json_decode((string)curl_exec($curl), true);
		self::assertSame(200, curl_getinfo($curl, CURLINFO_RESPONSE_CODE), json_encode($answer));
		return $answer;
	}

	/** The field where the index keeps the vectors of the embedding model $model. */
	protected static function vectorField(string $model): string {
		return 'vector_' . strtr($model, '.', '_');
	}

	/**
	 * PHP's built-in server at STAND_IN, run with $args.
	 *
	 * @param array<string, string> $env extra environment for it
	 * @return resource
	 */
	protected static function standIn(array $env, string ...$args) {
		return self::standInAt(self::STAND_IN, $env, ...$args);
	}

	/** @return resource */
	private static function standInAt(string $address, array $env, string ...$args) {
		return proc_open([PHP_BINARY, '-S', $address, ...$args], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, $env + getenv());
	}

	/**
	 * Runs fixtures/$fixture.php at STAND_IN until standInStops(), with $env and the folder $dir, which it gets as
	 * ENGINE_DIR or READER_DIR.
	 *
	 * @param array<string, string> $env
	 */
	protected static function standInStarts(string $fixture, array $env = []): void {
		self::$dir = sys_get_temp_dir() . "/ia-$fixture-" . self::$tag;
		mkdir(self::$dir);
		self::$standIn = self::standIn([strtoupper($fixture) . '_DIR' => self::$dir] + $env, __DIR__ . "/fixtures/$fixture.php");
	}

	protected static function standInStops(): void {
		proc_terminate(self::$standIn);
		array_map(unlink(...), glob(self::$dir . '/*'));
		rmdir(self::$dir);
	}

	/**
	 * Runs $test with the stand-in of fixtures/reader.php as the suite's reader. $test gets a function that reads a file
	 * into the index with the answer it is given, does what it is told meanwhile, and returns the words of `occ ia:index`.
	 *
	 * @param callable(callable(int, array<string, mixed>, ?callable=): string): void $test
	 */
	protected static function withReader(callable $test): void {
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

	protected static function readerAt(string $url): void {
		self::occ('config:app:set', 'ia', 'reader_url', '--value=' . $url);
	}

	protected static function elasticAt(string $host): void {
		self::occ('config:app:set', 'fulltextsearch_elasticsearch', 'elastic_host', '--value=' . $host);
	}

	/** Points the connector at the Model at $url, and waits until TaskProcessing's worker asks there. */
	protected static function modelAt(string $url): void {
		self::occ('config:app:set', 'integration_openai', 'url', '--value=' . $url);
		self::workerRenewed();
	}

	/** Writes the contract's `protected_folders`, as the installer does. The web server keeps app config for 3 seconds more. */
	protected static function protectedFolders(string ...$folders): void {
		self::occ('config:app:set', 'ia', 'protected_folders', '--type=array', '--value=' . json_encode($folders));
	}

	/** Writes the contract's `embeddings`, $json, as the installer does. */
	protected static function embeddingsAt(string $json): void {
		self::occ('config:app:set', 'ia', 'embeddings', '--type=array', '--value=' . $json);
	}
}
