<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Tests\Tools;

/**
 * The Makefile's instance-up when GitHub refuses the download of a store app (#280): make, curl and the
 * refusals are real, the releases come from a server of the test, and a docker of the test stands in for
 * the instance.
 */
final class InstanceUpTest extends ToolTestCase {
	/**
	 * What instance-up asks of the instance, over the folder apps/: an app is enabled once it is there, and
	 * app:install downloads it in one attempt, as Nextcloud does (Installer::downloadApp).
	 */
	private const DOCKER = <<<'SH'
		#!/bin/sh
		for app; do :; done
		case "$*" in
			*' app:enable '*) test -d "$HOME/apps/$app" ;;
			*' app:install '*) curl -fsS -o "$HOME/store.tar.gz" "$RELEASES/$app/store.tar.gz" && tar -xz -C "$HOME/apps" -f "$HOME/store.tar.gz" ;;
			*' tar '*) tar -xz -C "$HOME/apps" ;;
		esac
		SH;

	/** Answers 403 to the first REFUSALS requests for the app REFUSED, and that app's archive to any other. */
	private const SERVER = <<<'PHP'
		<?php
		$app = explode('/', $_SERVER['REQUEST_URI'])[1];
		file_put_contents(__DIR__ . "/$app.requests", "$_SERVER[REQUEST_URI]\n", FILE_APPEND);
		if ($app === getenv('REFUSED') && count(file(__DIR__ . "/$app.requests")) <= (int)getenv('REFUSALS')) {
			http_response_code(403);
			return;
		}
		readfile(__DIR__ . "/$app.tar.gz");
		PHP;

	/** @var resource|null */
	private $server = null;

	protected function setUp(): void {
		parent::setUp();
		mkdir("$this->dir/bin");
		mkdir("$this->dir/apps/ia", recursive: true);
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
		$socket = stream_socket_server('tcp://127.0.0.1:0');
		$address = (string)stream_socket_get_name($socket, false);
		fclose($socket);
		$log = ['file', "$this->dir/server.log", 'a'];
		$server = proc_open([PHP_BINARY, '-S', $address, "$this->dir/server.php"], [1 => $log, 2 => $log], $pipes, null, ['REFUSED' => $refused, 'REFUSALS' => (string)$refusals]);
		self::assertIsResource($server);
		$this->server = $server;
		$deadline = microtime(true) + 10;
		while (!($up = @stream_socket_client("tcp://$address")) && microtime(true) < $deadline) {
			usleep(20_000);
		}
		self::assertIsResource($up, 'The releases server did not start.');
		fclose($up);
		$make = proc_open(
			['make', '-C', dirname(__DIR__, 2), 'instance-up', "APP_RELEASES=http://$address",
				'CONNECTOR_SHA256=' . hash_file('sha256', "$this->dir/integration_openai.tar.gz"),
				'GROUPFOLDERS_SHA256=' . hash_file('sha256', "$this->dir/groupfolders.tar.gz"), ...$variables],
			[1 => ['pipe', 'w'], 2 => ['redirect', 1]],
			$pipes,
			null,
			['HOME' => $this->dir, 'PATH' => "$this->dir/bin:" . getenv('PATH'), 'RELEASES' => "http://$address"],
		);
		self::assertIsResource($make);
		$output = (string)stream_get_contents($pipes[1]);
		return [proc_close($make), $output];
	}

	/** @return list<string> the addresses asked for that app's archive */
	private function requests(string $app): array {
		return is_file("$this->dir/$app.requests") ? file("$this->dir/$app.requests", FILE_IGNORE_NEW_LINES) : [];
	}

	/** @return array<string, array{string}> */
	public static function storeAppsProvider(): array {
		return ['the connector' => ['integration_openai'], 'Team folders' => ['groupfolders']];
	}

	/** @dataProvider storeAppsProvider */
	public function testOneRefusedDownloadDoesNotStopTheInstance(string $app): void {
		[$exit, $output] = $this->instanceUp($app, 1);
		self::assertSame(0, $exit, $output);
		self::assertFileExists("$this->dir/apps/integration_openai/integration_openai.txt");
		self::assertFileExists("$this->dir/apps/groupfolders/groupfolders.txt");
		self::assertCount(2, $this->requests($app));
		self::assertSame("60\n", file_get_contents("$this->dir/waits"));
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
}
