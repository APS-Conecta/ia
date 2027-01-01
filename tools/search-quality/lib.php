<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

/** What the scripts of the search quality test (APS-Conecta/ia#209) share; how two rankings are joined, and their weight, are «IA»'s own. */

require_once __DIR__ . '/../../lib/Search/Search.php';

/** The embedding model's tag, the first six passages, which the page shows (spec ia#208), and the first 20, which the Model gets (spec ia#309). */
const EMBEDDING_MODEL = 'bge-m3';
const TOP = 6;
const MOST = 20;

/** Stops with a usage error or a refused call: nothing is printed on stdout. */
function refuse(string $why): never {
	fwrite(STDERR, basename($_SERVER['argv'][0] ?? 'script') . ": $why\n");
	exit(2);
}

/** @return array<string, string> the `--name value` options of the command line */
function options(array $defaults): array {
	$given = [];
	for ($i = 1; $i < count($GLOBALS['argv']); $i += 2) {
		$name = ltrim($GLOBALS['argv'][$i], '-');
		isset($defaults[$name], $GLOBALS['argv'][$i + 1]) || refuse('unknown option or missing value: ' . $GLOBALS['argv'][$i]);
		$given[$name] = $GLOBALS['argv'][$i + 1];
	}
	return $given + $defaults;
}

/** @return array<mixed> the JSON file, decoded */
function loadJson(string $file): array {
	$value = json_decode((string)@file_get_contents($file), true);
	return is_array($value) ? $value : refuse("$file holds no JSON");
}

/** @return array{float, ?array<mixed>} the seconds the call took, and the JSON answer to it (null when none came); a string body is sent as it is, as bulk lines */
function call(string $method, string $url, array|string|null $body = null, int $timeout = 600): array {
	$start = microtime(true);
	$raw = @file_get_contents($url, false, stream_context_create(['http' => [
		'method' => $method, 'timeout' => $timeout, 'ignore_errors' => true,
		'header' => 'Content-Type: ' . (is_string($body) ? 'application/x-ndjson' : 'application/json') . "\r\n",
		'content' => is_string($body) ? $body : ($body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR)),
	]]));
	$answer = is_string($raw) ? json_decode($raw, true) : null;
	return [microtime(true) - $start, is_array($answer) ? $answer : null];
}

/** @return array<mixed> the answer of a call that must answer, else a refusal naming the call and the server's error */
function answer(string $method, string $url, array|string|null $body = null): array {
	$answer = call($method, $url, $body)[1] ?? refuse("$method $url gave no JSON");
	return isset($answer['error']) ? refuse("$method $url: " . json_encode($answer['error'], JSON_UNESCAPED_UNICODE)) : $answer;
}

/** @return array{list<list<float>>, float} the embedding model's vector for each text, and the seconds it took */
function embed(string $ollama, array $texts): array {
	$start = microtime(true);
	return [answer('POST', "$ollama/api/embed", ['model' => EMBEDDING_MODEL, 'input' => $texts])['embeddings'] ?? refuse('Ollama gave no embeddings'), microtime(true) - $start];
}

/** @return list<string> what $questions, those of documents-questions.json, name or quote that $passages don't hold: the questions' numbers, never a text */
function wrong(array $questions, array $passages): array {
	$documents = array_column($passages, 'document', 'document');
	$texts = array_column($passages, 'text', 'id');
	$wrong = [];
	foreach ($questions as $number => $question) {
		$quotes = $question['quotes'] ?? [];
		$there = array_intersect_key($quotes, $texts);
		foreach (array_keys(array_filter([
			'names no document' => $question['documents'] === [],
			'names a document that is not there' => array_diff($question['documents'], $documents) !== [],
			'is on the actas and quotes nothing' => $quotes === [] && str_starts_with($question['group'], 'actas'),
			'names a passage that is not there' => count($there) < count($quotes),
			"quotes what its passage doesn't say" => array_filter($there, fn ($quote, $id) => !str_contains($texts[$id], $quote), ARRAY_FILTER_USE_BOTH) !== [],
		])) as $what) {
			$wrong[] = 'question ' . ($number + 1) . " $what";
		}
	}
	return $wrong;
}

/** The machine a measurement ran on, for the comment that reports it: cores, processor, memory. */
function machine(): string {
	$cpu = (string)@file_get_contents('/proc/cpuinfo');
	preg_match('/model name\s*:\s*(.+)/', $cpu, $name);
	preg_match('/MemTotal:\s*(\d+) kB/', (string)@file_get_contents('/proc/meminfo'), $memory);
	return sprintf('%d cores, %s, %.0f GB memory', substr_count($cpu, 'processor'), $name[1] ?? 'unknown processor', (int)($memory[1] ?? 0) / 1048576);
}

/** The median of a list of seconds. */
function median(array $values): float {
	sort($values);
	return (float)$values[intdiv(count($values), 2)];
}

/** The index mapping both measurements use: Spanish words and a vector of the embedding model's size. */
const INDEX_BODY = [
	'settings' => ['number_of_shards' => 1, 'number_of_replicas' => 0],
	'mappings' => ['properties' => [
		'id' => ['type' => 'keyword'],
		'text' => ['type' => 'text', 'analyzer' => 'spanish'],
		'vec' => ['type' => 'dense_vector', 'dims' => 1024, 'index' => true, 'similarity' => 'cosine'],
	]],
];

/** Makes the index again, empty. */
function newIndex(string $es, string $index): void {
	call('DELETE', "$es/$index");
	answer('PUT', "$es/$index", INDEX_BODY);
}

/** @return string the `_bulk` body that stores documents ([id, text, vector or null]) */
function bulkBody(array $documents): string {
	$lines = '';
	foreach ($documents as [$id, $text, $vector]) {
		$lines .= json_encode(['index' => new stdClass()]) . "\n" . json_encode(['id' => $id, 'text' => $text] + ($vector === null ? [] : ['vec' => $vector]), JSON_UNESCAPED_UNICODE) . "\n";
	}
	return $lines;
}

/** Stores documents ([id, text, vector or null]) in the index, one request. */
function store(string $es, string $index, array $documents): void {
	answer('POST', "$es/$index/_bulk", bulkBody($documents))['errors'] === false || refuse('Elasticsearch refused a document');
}

/** @return array{float, ?list<string>} the seconds a search took, and the passage ids it found, best first (null when Elasticsearch gave no answer, or answered with an error) */
function search(string $es, string $index, string $kind, array|string $question): array {
	$body = ['size' => 50, '_source' => ['id']] + ($kind === 'words'
		? ['query' => ['match' => ['text' => $question]]]
		: ['knn' => ['field' => 'vec', 'query_vector' => $question, 'k' => 50, 'num_candidates' => 100]]);
	[$seconds, $hits] = call('POST', "$es/$index/_search", $body);
	return [$seconds, $hits === null || isset($hits['error']) ? null : array_column(array_column($hits['hits']['hits'] ?? [], '_source'), 'id')];
}
