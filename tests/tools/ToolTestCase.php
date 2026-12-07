<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Tests\Tools;

use PHPUnit\Framework\TestCase;

/**
 * What the tests of the scripts in tools/ share: a fresh temporary directory per test, and a script
 * of the tool in the directory static::TOOL run through its command line, by Python when it is a .py.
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
}
