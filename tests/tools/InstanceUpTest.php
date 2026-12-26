<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Tests\Tools;

/**
 * The Makefile's instance-up when GitHub refuses the download of a store app (#280), and instance-up and deps when
 * a registry refuses an image (#285): make, curl and the refusals are real, the releases and the images come from
 * a server of the test, and a docker of the test stands in for the instance and the build.
 */
final class InstanceUpTest extends ToolTestCase {
	/**
	 * What instance-up asks of the instance, over the folder apps/, which stands for custom_apps/: app:enable and
	 * app:install each download a missing app in one attempt, as Nextcloud's do (Installer::downloadApp).
	 * Without a ~/.cache, the start leaves one that nobody else can write in, as Docker's root does for the Model's folder.
	 * The start and the build ask the registry in one attempt for each image that images/ does not hold, as docker
	 * does, and print its refusal. A command that contains the text in the file fails is written to failed, and fails.
	 */
	private const DOCKER = <<<'SH'
		#!/bin/sh
		for app; do :; done
		download() { curl -fsS -o "$HOME/store.tar.gz" "$RELEASES/$app/store.tar.gz" && tar -xz -C "$HOME/apps" -f "$HOME/store.tar.gz"; }
		held() { test -e "$HOME/images/$(echo "$1" | tr / _)"; }
		pull() { curl -sS --fail-with-body -o "$HOME/answer" "$RELEASES/registry/$1" || { cat "$HOME/answer" >&2; exit 1; }; touch "$HOME/images/$(echo "$1" | tr / _)"; }
		missing() { for image; do held "$image" || pull "$image"; done; }
		if test -f "$HOME/fails" && echo "$*" | grep -qF -- "$(cat "$HOME/fails")"; then
			echo "$*" >> "$HOME/failed"
			echo 'E: Failed to fetch http://deb.debian.org/debian/pool/p.deb  502 Bad Gateway' >&2
			exit 1
		fi
		case "$*" in
			'image inspect '*) held "$app" ;;
			'pull '*) pull "$app" ;;
			*'/model-held.php '*) held "$(echo "$*" | sed 's/.*model-held.php //; s/ .*//')" ;;
			*' ollama pull '*) pull "$app" ;;
			'build '*) missing $(grep -oE '^FROM [^ ]+|--from=[^ ]+' Dockerfile.test | sed 's/.*[ =]//') ;;
			*' pull --policy missing') missing $(sed -n 's/^ *image: //p' compose.dev.yaml) ;;
			*' up -d --wait') test -d "$HOME/.cache" || touch "$HOME/.cache"; missing $(sed -n 's/^ *image: //p' compose.dev.yaml) ;;
			*' test -d custom_apps/'*) test -d "$HOME/apps/${app#custom_apps/}" ;;
			*' app:enable '*) test -d "$HOME/apps/$app" || download ;;
			*' app:install '*) download ;;
			*' tar '*) tar -xz -C "$HOME/apps" ;;
		esac
		SH;

	/**
	 * Answers 403 to the first REFUSALS requests for the app REFUSED, and that app's archive to any other. The registry
	 * is one more app: it refuses with 502 and REFUSAL, what docker prints for the refusal under test.
	 */
	private const SERVER = <<<'PHP'
		<?php
		$app = explode('/', $_SERVER['REQUEST_URI'])[1];
		file_put_contents(__DIR__ . "/$app.requests", "$_SERVER[REQUEST_URI]\n", FILE_APPEND);
		if ($app === getenv('REFUSED') && count(file(__DIR__ . "/$app.requests")) <= (int)getenv('REFUSALS')) {
			http_response_code($app === 'registry' ? 502 : 403);
			echo getenv('REFUSAL');
			return;
		}
		$app === 'registry' || readfile(__DIR__ . "/$app.tar.gz");
		PHP;

	/** @var resource|null */
	private $server = null;

	protected function setUp(): void {
		parent::setUp();
		mkdir("$this->dir/bin");
		mkdir("$this->dir/apps/ia", recursive: true);
		mkdir("$this->dir/images");
		file_put_contents("$this->dir/bin/docker", self::DOCKER);
		// The wait between two attempts is written down, not waited.
		file_put_contents("$this->dir/bin/sleep", "#!/bin/sh\necho \"\$1\" >> \"\$HOME/waits\"\n");
		chmod("$this->dir/bin/docker", 0755);
		chmod("$this->dir/bin/sleep", 0755);
		file_put_contents("$this->dir/server.php", self::SERVER);
		foreach (['integration_openai', 'groupfolders'] as $app) {
			mkdir("$this->dir/$app");
			file_put_contents("$this->dir/$app/$app.txt", $app);
			exec('tar -cz -C ' . escapeshellarg($this->dir) . ' -f ' . escapeshellarg("$this->dir/$app.tar.gz") . " $app");
		}
	}

	protected function tearDown(): void {
		if ($this->server !== null) {
			proc_terminate($this->server);
			proc_close($this->server);
		}
		parent::tearDown();
	}

	/** @return array{int, string} make instance-up's exit code and output, with that app refused that many times */
	private function instanceUp(string $refused = '', int $refusals = 0, string ...$variables): array {
		return $this->make('instance-up', $refused, $refusals, '', ...$variables);
	}

	/** @return array{int, string} the target's exit code and output, with that app, or the registry, refused that many times */
	private function make(string $target, string $refused = '', int $refusals = 0, string $refusal = '', string ...$variables): array {
		[$this->server, $address] = self::phpServer("$this->dir/server.php", ['REFUSED' => $refused, 'REFUSALS' => (string)$refusals, 'REFUSAL' => $refusal]);
		$make = proc_open(
			['make', '-C', dirname(__DIR__, 2), $target, "APP_RELEASES=$address",
				'CONNECTOR_SHA256=' . hash_file('sha256', "$this->dir/integration_openai.tar.gz"),
				'GROUPFOLDERS_SHA256=' . hash_file('sha256', "$this->dir/groupfolders.tar.gz"), ...$variables],
			[1 => ['pipe', 'w'], 2 => ['redirect', 1]],
			$pipes,
			null,
			['HOME' => $this->dir, 'PATH' => "$this->dir/bin:" . getenv('PATH'), 'RELEASES' => $address],
		);
		self::assertIsResource($make);
		$output = (string)stream_get_contents($pipes[1]);
		return [proc_close($make), $output];
	}

	/** @return list<string> the addresses asked for that app's archive, or of the registry */
	private function requests(string $app): array {
		return is_file("$this->dir/$app.requests") ? file("$this->dir/$app.requests", FILE_IGNORE_NEW_LINES) : [];
	}

	/** @return array<string, array{string}> */
	public static function storeAppsProvider(): array {
		return ['the connector' => ['integration_openai'], 'Team folders' => ['groupfolders']];
	}

	/** @dataProvider storeAppsProvider */
	public function testTwoRefusedDownloadsDoNotStopTheInstance(string $app): void {
		[$exit, $output] = $this->instanceUp($app, 2);
		self::assertSame(0, $exit, $output);
		self::assertFileExists("$this->dir/apps/integration_openai/integration_openai.txt");
		self::assertFileExists("$this->dir/apps/groupfolders/groupfolders.txt");
		self::assertCount(3, $this->requests($app));
		foreach ($this->requests($app) as $address) {
			self::assertStringStartsWith("/$app/releases/download/v", $address);
		}
		self::assertSame("60\n60\n", file_get_contents("$this->dir/waits"));
	}

	/** @dataProvider storeAppsProvider */
	public function testADownloadThatStaysRefusedStopsTheInstanceAndNamesTheApp(string $app): void {
		[$exit, $output] = $this->instanceUp($app, 99);
		self::assertNotSame(0, $exit, $output);
		self::assertMatchesRegularExpression("/^::error::The download of $app [0-9.]+ failed on attempt 3$/m", $output);
		self::assertCount(3, $this->requests($app));
		self::assertStringNotContainsString('Instance ready', $output);
	}

	public function testAnArchiveInTheCacheIsNotDownloadedAgain(): void {
		self::assertSame(0, $this->instanceUp()[0]);
		exec('rm -rf ' . escapeshellarg("$this->dir/apps/integration_openai") . ' ' . escapeshellarg("$this->dir/apps/groupfolders"));
		proc_terminate($this->server);
		[$exit, $output] = $this->instanceUp('integration_openai', 99);
		self::assertSame(0, $exit, $output);
		self::assertFileExists("$this->dir/apps/integration_openai/integration_openai.txt");
		self::assertCount(1, $this->requests('integration_openai'));
		self::assertCount(1, $this->requests('groupfolders'));
	}

	public function testAnArchiveThatIsNotThePinnedOneIsRefused(): void {
		[$exit, $output] = $this->instanceUp('', 0, 'GROUPFOLDERS_SHA256=' . str_repeat('0', 64));
		self::assertNotSame(0, $exit, $output);
		self::assertMatchesRegularExpression('/^::error::The download of groupfolders [0-9.]+ failed on attempt 3$/m', $output);
		self::assertDirectoryDoesNotExist("$this->dir/apps/groupfolders");
	}

	/** Docker 29's words for a registry that answers 502 (the first two are of #285's run). */
	private const TOKEN_502 = 'Error response from daemon: unknown: failed to resolve reference "docker.io/ollama/ollama@sha256:910d": failed to authorize: failed to fetch oauth token: unexpected status from POST request to https://auth.docker.io/token: 502 Bad Gateway';
	private const MANIFEST_502 = 'Error response from daemon: unknown: failed to resolve reference "docker.io/library/php:8.2-cli": unexpected status from HEAD request to https://registry-1.docker.io/v2/library/php/manifests/8.2-cli: 502 Bad Gateway';

	/** @return array<string, array{string, string}> the target, and what docker prints when a registry refuses for a moment */
	public static function momentaryRefusalsProvider(): array {
		$request = 'Error response from daemon: failed to resolve reference "ghcr.io/a/b:1": failed to do request: Head "https://ghcr.io/v2/a/b/manifests/1": ';
		return [
			'the instance, 502 for the token' => ['instance-up', self::TOKEN_502],
			'the test image, 502 for the manifest' => ['deps', self::MANIFEST_502],
			'too many requests' => ['deps', str_replace('502 Bad Gateway', '429 Too Many Requests', self::MANIFEST_502)],
			'a connection closed' => ['deps', $request . 'EOF'],
			'a connection reset' => ['deps', $request . 'read tcp 10.0.0.2:443: read: connection reset by peer'],
			'a connection refused' => ['deps', $request . 'dial tcp 127.0.0.1:1: connect: connection refused'],
			'no connection in time' => ['deps', $request . 'dial tcp 10.255.255.1:443: i/o timeout'],
			'no answer in time' => ['deps', $request . 'context deadline exceeded'],
		];
	}

	/** @dataProvider momentaryRefusalsProvider */
	public function testAnImageRefusedOnceIsAskedForAgain(string $target, string $refusal): void {
		[$exit, $output] = $this->make($target, 'registry', 1, $refusal);
		self::assertSame(0, $exit, $output);
		self::assertStringContainsString($refusal, $output);
		self::assertSame("60\n", file_get_contents("$this->dir/waits"));
		// The image refused is asked for twice, any other once.
		self::assertCount(count(array_unique($this->requests('registry'))) + 1, $this->requests('registry'));
	}

	/** @return array<string, array{string, string, string}> */
	public static function lastingRefusalsProvider(): array {
		return [
			'the instance' => ['instance-up', self::TOKEN_502, "The pull of the instance's images"],
			'the test image' => ['deps', self::MANIFEST_502, 'The pull of php:8.2-cli'],
		];
	}

	/** @dataProvider lastingRefusalsProvider */
	public function testAnImageThatStaysRefusedStopsTheTargetWithTheRegistrysAnswer(string $target, string $refusal, string $pull): void {
		[$exit, $output] = $this->make($target, 'registry', 99, $refusal);
		self::assertNotSame(0, $exit, $output);
		self::assertSame(3, substr_count($output, $refusal), $output);
		self::assertMatchesRegularExpression('/^::error::' . preg_quote($pull) . ' failed on attempt 3$/m', $output);
		self::assertCount(3, $this->requests('registry'));
		self::assertSame("60\n60\n", file_get_contents("$this->dir/waits"));
	}

	/** @return array<string, array{string, string}> the target, and what docker prints for an image that no registry has */
	public static function unknownImagesProvider(): array {
		$digest = 'docker.io/ollama/ollama@sha256:' . str_repeat('0', 64);
		return [
			'a wrong digest' => ['instance-up', "Error response from daemon: failed to resolve reference \"$digest\": $digest: not found"],
			'a missing tag' => ['deps', 'Error response from daemon: failed to resolve reference "docker.io/library/php:8.2-cli": docker.io/library/php:8.2-cli: not found'],
		];
	}

	/** @dataProvider unknownImagesProvider */
	public function testAnImageThatDoesNotExistFailsAtOnce(string $target, string $refusal): void {
		[$exit, $output] = $this->make($target, 'registry', 99, $refusal);
		self::assertNotSame(0, $exit, $output);
		self::assertStringContainsString($refusal, $output);
		self::assertCount(1, $this->requests('registry'));
		self::assertFileDoesNotExist("$this->dir/waits");
	}

	/** @dataProvider lastingRefusalsProvider */
	public function testAnImageThatDockerHoldsIsNotAskedForAgain(string $target, string $refusal): void {
		self::assertSame(0, $this->make($target)[0]);
		$requests = $this->requests('registry');
		self::assertNotEmpty($requests);
		proc_terminate($this->server);
		[$exit, $output] = $this->make($target, 'registry', 99, $refusal);
		self::assertSame(0, $exit, $output);
		self::assertSame($requests, $this->requests('registry'));
	}

	/** @return array<string, array{string}> */
	public static function modelsProvider(): array {
		return ['the Model' => ['model:1'], 'the embedding model' => ['embedding:1']];
	}

	/** @dataProvider modelsProvider */
	public function testAModelRefusedTwiceIsAskedForAgain(string $model): void {
		$models = ['MODEL=model:1', 'EMBEDDING_MODEL=embedding:1'];
		self::assertSame(0, $this->make('instance-up', '', 0, '', ...$models)[0]);
		self::assertContains("/registry/$model", $this->requests('registry'));
		unlink("$this->dir/images/$model");
		unlink("$this->dir/registry.requests");
		proc_terminate($this->server);
		[$exit, $output] = $this->make('instance-up', 'registry', 2, 'Error: pull model manifest: 502: ', ...$models);
		self::assertSame(0, $exit, $output);
		self::assertSame(array_fill(0, 3, "/registry/$model"), $this->requests('registry'));
		self::assertSame("60\n60\n", file_get_contents("$this->dir/waits"));
	}

	/** @return array<string, array{string, string}> the target, and a text of the docker command that fails in it */
	public static function onceOnlyProvider(): array {
		return ['a build error' => ['deps', 'build '], 'a failed test' => ['test-seam-suite-1', 'vendor/bin/phpunit']];
	}

	/** @dataProvider onceOnlyProvider */
	public function testABuildErrorOrAFailedTestIsNeverRunAgain(string $target, string $command): void {
		file_put_contents("$this->dir/fails", $command);
		touch("$this->dir/images/embedding:1");
		[$exit, $output] = $this->make($target, '', 0, '', 'EMBEDDING_MODEL=embedding:1');
		self::assertNotSame(0, $exit, $output);
		self::assertStringContainsString('502 Bad Gateway', $output);
		self::assertCount(1, file("$this->dir/failed"));
		self::assertFileDoesNotExist("$this->dir/waits");
	}
}
