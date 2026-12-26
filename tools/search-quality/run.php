<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

/*
 * The search quality test's run (APS-Conecta/ia#209), by hand: it indexes laws.json in
 * Elasticsearch with Spanish analysis, searches each question of questions.json by words and by
 * meaning (bge-m3's vectors on the suite's Ollama), writes both rankings, and prints score.php's table.
 *
 * Vectors are made for as long as `budget` seconds allow and kept in `vectors`, a line per passage,
 * so a run on part of the set ends in about a minute and the next one goes on where it stopped;
 * `--budget 0` goes on until every passage has its vector. Meaning ranks only the passages that
 * have one, and the table says how many do. The comment on APS-Conecta/ia#208 names the machine
 * the run took place on: this prints it.
 *
 * Usage: php run.php [--questions 36] [--budget 60] [--weight 0.8] [--es http://localhost:9200]
 *   [--ollama http://localhost:11434] [--vectors <file>] [--rankings <file>], both beside this script by default
 * Start Elasticsearch and Ollama with compose.yaml beside this script.
 */

require __DIR__ . '/lib.php';

const INDEX = 'search-quality';

$o = options(['questions' => '1000', 'budget' => '60', 'weight' => (string)OCA\Ia\Search\Search::MEANING, 'es' => 'http://localhost:9200', 'ollama' => 'http://localhost:11434',
	'vectors' => __DIR__ . '/vectors.jsonl', 'rankings' => __DIR__ . '/rankings.json']);
$passages = loadJson(__DIR__ . '/laws.json');
$questions = array_slice(loadJson(__DIR__ . '/questions.json'), 0, (int)$o['questions'], true);

// A vector belongs to a passage's id and text: a changed text is made again.
$key = fn (array $passage) => $passage['id'] . '|' . sha1($passage['text']);
$vectors = [];
foreach (is_file($o['vectors']) ? file($o['vectors'], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [] as $line) {
	$saved = json_decode($line, true);
	$vectors[$saved['key']] = $saved['vector'];
}
$deadline = microtime(true) + (float)$o['budget'];
$seconds = [];
foreach ($passages as $passage) {
	if (isset($vectors[$key($passage)]) || ((float)$o['budget'] > 0 && microtime(true) > $deadline)) {
		continue;
	}
	[[$vector], $took] = embed($o['ollama'], [$passage['text']]);
	$vectors[$key($passage)] = $vector;
	$seconds[] = $took;
	file_put_contents($o['vectors'], json_encode(['key' => $key($passage), 'vector' => $vector]) . "\n", FILE_APPEND);
}

newIndex($o['es'], INDEX);
store($o['es'], INDEX, array_map(fn ($passage) => [$passage['id'], $passage['text'], $vectors[$key($passage)] ?? null], $passages));
answer('POST', $o['es'] . '/' . INDEX . '/_refresh');

$rankings = ['words' => [], 'meaning' => [], 'vectors' => count(array_intersect_key($vectors, array_flip(array_map($key, $passages)))) . '/' . count($passages)];
/** @return array{float, list<string>} what search() gives, or a refusal when Elasticsearch gave no answer */
$ask = fn (string $kind, array|string $what) => [($found = search($o['es'], INDEX, $kind, $what))[0], $found[1] ?? refuse('Elasticsearch gave no answer')];
$asked = ['words' => [], 'meaning' => [], 'vector' => []];
foreach ($questions as $number => $question) {
	[[$vector], $asked['vector'][]] = embed($o['ollama'], [$question['question']]);
	[$asked['words'][], $rankings['words'][$number]] = $ask('words', $question['question']);
	[$asked['meaning'][], $rankings['meaning'][$number]] = $ask('meaning', $vector);
}
file_put_contents($o['rankings'], json_encode($rankings));

echo 'Machine: ' . machine() . "\n";
echo sprintf("Vectors made this run: %d, median %.1f s a passage and %.1f s a question; search median %.0f ms by words, %.0f ms by meaning\n",
	count($seconds), $seconds === [] ? 0 : median($seconds), median($asked['vector']), median($asked['words']) * 1000, median($asked['meaning']) * 1000);
passthru(PHP_BINARY . ' ' . escapeshellarg(__DIR__ . '/score.php') . ' --questions ' . escapeshellarg(__DIR__ . '/questions.json')
	. ' --rankings ' . escapeshellarg($o['rankings']) . ' --weight ' . escapeshellarg($o['weight']));
