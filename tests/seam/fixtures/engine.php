<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

/*
 * A stand-in for the engine (Ollama's API) where the harness's own can't be made to fail or wait on
 * demand (ModelSwitchTest): PHP's built-in server runs it with ENGINE_DIR, the folder where it logs
 * each call as «path model», one per line, holds a download half-way while the file `hold` is there, stops
 * it there when the file `cut` is, holds from the start the Models that the file `held` lists, one per line, and has
 * loaded those of the JSON file `loaded`, each with its bytes on the graphics card by its tag.
 * The Model's tag says how it behaves: `lleno:` finds the disk full, `cortado:` stops half-way,
 * `mudo:` downloads and doesn't answer; any other works. One with `fijo` in it can't be deleted.
 *
 * It is an embedding model too (MeaningTest): every text gets the same vector, of 8 numbers, but one with «PARECIDO 46» in
 * it, whose own has a cosine of 0.46 to that one, or of what it says, one with «VIOLETA», whose cosine to that one is 0, and
 * one with «IMPOSIBLE», which is refused. While the file `hold` is there it holds
 * each text, with the file `late` there it takes the seconds that one says, after as many as the file `limit` says it
 * refuses them all, and with the file `once` there it refuses the next one, whatever it says, and deletes the file.
 * The file `options` gets the options each text came with, one JSON object per line.
 *
 * As the Model itself (IndexTestCase) it says what the file `answer` holds, or «OK», and leaves what it was asked in the
 * file `prompt`. While a test locks the file `lock` it keeps the answer back, and with the file `down` there it gives none.
 */

$path = (string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$asked = json_decode((string)file_get_contents('php://input'), true);
$model = (string)($asked['model'] ?? '');
$text = (string)($asked['input'] ?? '');
$dir = getenv('ENGINE_DIR');
file_put_contents("$dir/calls", "$path $model\n", FILE_APPEND | LOCK_EX);

/** One line of the engine's answer, sent at once. */
function say(array $line): void {
	echo json_encode($line), "\n";
	flush();
}

$behaviour = strstr($model, ':', true);
header('Content-Type: application/json');
switch ($path) {
	case '/api/show':
		http_response_code(in_array($model, @file("$dir/held", FILE_IGNORE_NEW_LINES) ?: [], true) ? 200 : 404);
		break;
	case '/api/pull':
		say(['status' => 'pulling manifest']);
		if ($behaviour === 'lleno') {
			say(['error' => 'write /root/.ollama/models/blobs/sha256-0-partial: no space left on device']);
			break;
		}
		say(['status' => 'pulling 0', 'digest' => 'sha256:0', 'total' => 1_000_000_000, 'completed' => 500_000_000]);
		while (file_exists("$dir/hold")) {
			usleep(100_000);
			clearstatcache();
		}
		if ($behaviour !== 'cortado' && !file_exists("$dir/cut")) {
			say(['status' => 'success']);
		}
		break;
	case '/api/ps':
		$loaded = json_decode(@file_get_contents("$dir/loaded") ?: '{}', true);
		say(['models' => array_map(static fn (string $tag, int $onCard): array => ['name' => $tag, 'model' => $tag, 'size' => 4_600_000_000, 'size_vram' => $onCard], array_keys($loaded), $loaded)]);
		break;
	case '/api/generate':
		if ($behaviour === 'mudo') {
			http_response_code(500);
			say(['error' => 'llama runner process has terminated']);
			break;
		}
		say(['model' => $model, 'response' => 'Hola', 'done' => true]);
		break;
	case '/api/embed':
		file_put_contents("$dir/options", json_encode($asked['options'] ?? null) . "\n", FILE_APPEND);
		while (file_exists("$dir/hold")) {
			usleep(100_000);
			clearstatcache();
		}
		sleep((int)@file_get_contents("$dir/late"));
		$limit = (int)(@file_get_contents("$dir/limit") ?: PHP_INT_MAX);
		if (str_contains($text, 'IMPOSIBLE') || substr_count((string)file_get_contents("$dir/calls"), $path) > $limit || @unlink("$dir/once")) {
			http_response_code(500);
			say(['error' => 'failed to encode response: json: unsupported value: NaN']);
			break;
		}
		$likeness = preg_match('/PARECIDO (\d+)/', $text, $says) ? (int)$says[1] / 100 : (str_contains($text, 'VIOLETA') ? 0 : 1);
		say(['model' => $model, 'embeddings' => [[...array_fill(0, 4, $likeness / 2), ...array_fill(0, 4, sqrt(1 - $likeness ** 2) / 2)]]]);
		break;
	case '/api/delete':
		http_response_code(str_contains($model, 'fijo') ? 500 : 200);
		break;
	case '/v1/chat/completions':
		$prompt = (string)(end($asked['messages'])['content'] ?? '');
		// Not Health's probe, which can come at any time.
		if (!str_starts_with($prompt, 'Responde solo con la palabra')) {
			file_put_contents("$dir/prompt", $prompt);
		}
		flock(fopen("$dir/lock", 'c'), LOCK_SH);
		if (file_exists("$dir/down")) {
			http_response_code(500);
			say(['error' => 'llama runner process has terminated']);
			break;
		}
		say(['id' => 'uno', 'object' => 'chat.completion', 'model' => $model, 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2],
			'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => @file_get_contents("$dir/answer") ?: 'OK'], 'finish_reason' => 'stop']]]);
		break;
	default:
		http_response_code(404);
}
