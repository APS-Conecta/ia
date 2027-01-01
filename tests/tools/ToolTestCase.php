<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Tests\Tools;

use PHPUnit\Framework\TestCase;

/**
 * What the tests in tests/tools/ share, those of the scripts in tools/ and of the Makefile's instance-up, deps and instance-logs:
 * a fresh temporary directory per test, a script of the tool in the directory static::TOOL run through its
 * command line, by Python when it is a .py, and a PHP server that stands in for one the script or target asks.
 */
abstract class ToolTestCase extends TestCase {
	protected string $dir;

	protected function setUp(): void {
		$this->dir = sys_get_temp_dir() . '/ia-tool-' . bin2hex(random_bytes(4));
		mkdir($this->dir);
	}

	protected function tearDown(): void {
		exec('rm -rf ' . escapeshellarg($this->dir));
	}

	/** @return array{int, string, string} the exit code, stdout and stderr of a script of the tool */
	protected static function script(string $script, string ...$args): array {
		$process = proc_open([str_ends_with($script, '.py') ? 'python3' : PHP_BINARY, static::TOOL . '/' . $script, ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
		self::assertIsResource($process);
		$out = (string)stream_get_contents($pipes[1]);
		$err = (string)stream_get_contents($pipes[2]);
		return [proc_close($process), $out, $err];
	}

	/**
	 * @param array<string, string>|null $env the server's environment, the test's own when null
	 * @return array{resource, string} PHP's server running $router, which the caller stops, and its address, http://127.0.0.1:<port>
	 */
	protected static function phpServer(string $router, ?array $env = null): array {
		$server = proc_open([PHP_BINARY, '-S', '127.0.0.1:0', $router], [1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
		self::assertIsResource($server);
		// The server's first line, which comes once it listens, names its port.
		$line = (string)fgets($pipes[2]);
		if (preg_match('#http://127\.0\.0\.1:[1-9]\d*#', $line, $address) !== 1) {
			proc_terminate($server);
			self::fail("The PHP server did not start: $line");
		}
		return [$server, $address[0]];
	}
}
