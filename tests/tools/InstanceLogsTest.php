<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Tests\Tools;

/**
 * The Makefile's instance-logs, which leaves the evidence of a red seam shard in its job's log (#349): make and the script
 * are real, and a docker of the test stands in for the instance, with the logs that the test writes.
 */
final class InstanceLogsTest extends ToolTestCase {
	private const ROOT = __DIR__ . '/../..';
	/** Runs in the test's folder what is asked of Nextcloud's container, and prints <service>.log for another's log. */
	private const DOCKER = <<<'SH'
		#!/bin/sh
		cd "$HOME" || exit 1
		case "$*" in
			*' exec '*) while [ "$1" != nextcloud ]; do shift; done; shift; exec "$@" ;;
			*' logs '*'--tail '*) for service; do test ! -f "$service.log" || cat "$service.log"; done ;;
		esac
		SH;

	protected function setUp(): void {
		parent::setUp();
		mkdir("$this->dir/bin");
		mkdir("$this->dir/data");
		mkdir("$this->dir/custom_apps");
		symlink((string)realpath(self::ROOT), "$this->dir/custom_apps/ia");
		file_put_contents("$this->dir/bin/docker", self::DOCKER);
		chmod("$this->dir/bin/docker", 0755);
	}

	/** @param list<array<string, mixed>> $entries */
	private function log(string $file, array $entries): void {
		file_put_contents("$this->dir/$file", implode("\n", array_map(json_encode(...), $entries)) . "\n{\"message\": \"cut in ha");
	}

	private function printed(): string {
		$make = proc_open(['make', '-s', '-C', self::ROOT, 'instance-logs'], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, null,
			['HOME' => $this->dir, 'PATH' => "$this->dir/bin:" . getenv('PATH')]);
		self::assertIsResource($make);
		$output = (string)stream_get_contents($pipes[1]);
		self::assertSame(0, proc_close($make), $output);
		return $output;
	}

	public function testItPrintsTheMessagesAloneOfIaAndOfElasticsearchAndWhatTheReaderAndItsParserSaid(): void {
		$rest = ['user' => 'persona', 'url' => '/ruta', 'exception' => ['Trace' => [['args' => ['texto']]]]];
		$entry = static fn (string $app, int $level, string $message): array => ['time' => '2027-01-01T00:40:00+00:00', 'app' => $app, 'level' => $level, 'message' => $message] + $rest;
		$this->log('data/nextcloud.log', [$entry('ia', 1, 'info'), $entry('ia', 2, 'a warning'), $entry('files', 3, 'of another app'), $entry('ia', 3, 'an error')]);
		$this->log('fulltextsearch.log', [
			['@timestamp' => '2027-01-01T00:40:01Z', 'log.level' => 'WARN', 'message' => 'status: 503', 'log.logger' => 'rest.suppressed', 'error.message' => 'texto', 'error.stack_trace' => 'texto'],
		]);
		file_put_contents("$this->dir/reader.log", "supervisor: BrokenPipeError\n");
		file_put_contents("$this->dir/reader-parser.log", "parser: OSError\n");
		self::assertSame("2027-01-01T00:40:00+00:00 ia 2 a warning\n2027-01-01T00:40:00+00:00 ia 3 an error\nsupervisor: BrokenPipeError\nparser: OSError\n"
			. "2027-01-01T00:40:01Z rest.suppressed WARN status: 503\n", $this->printed());
	}

	public function testALogThatIsNotThereTakesNothingFromTheOthers(): void {
		file_put_contents("$this->dir/reader.log", "supervisor: BrokenPipeError\n");
		self::assertStringContainsString("supervisor: BrokenPipeError\n", $this->printed());
	}
}
