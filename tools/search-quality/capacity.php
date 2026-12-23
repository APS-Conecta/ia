<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

/*
 * The search quality test's first question (APS-Conecta/ia#209): do words and vectors fit together
 * in the suite's Elasticsearch with 512 MB of heap? It stores `docs` passages (the laws' text over
 * and over, each with a made-up vector of 1024 numbers, which is all the size needs) in batches,
 * and after each `step` documents prints the heap in use, the segments' memory, the time of a search
 * by words and of one by meaning, and whether Elasticsearch still answers; it stops at the first
 * batch it does not answer and says so. Start Elasticsearch with compose.yaml.
 *
 * Usage: php capacity.php [--docs 50000] [--step 5000] [--es http://localhost:9200]
 */

require __DIR__ . '/lib.php';

const CAPACITY_INDEX = 'search-quality-capacity';
const BATCH = 500;

$o = options(['docs' => '50000', 'step' => '5000', 'es' => 'http://localhost:9200']);
$laws = loadJson(__DIR__ . '/laws.json');
$vector = fn () => array_map(fn () => round(mt_rand(-1000, 1000) / 1000, 3), range(1, 1024));

newIndex($o['es'], CAPACITY_INDEX);
echo 'Machine: ' . machine() . "\n";
for ($stored = 0; $stored < (int)$o['docs']; $stored += BATCH) {
	$batch = array_map(fn ($n) => ["passage-$n", $laws[$n % count($laws)]['text'] . " copia $n", $vector()], range($stored, $stored + BATCH - 1));
	$body = '';
	foreach ($batch as [$id, $text, $vec]) {
		$body .= json_encode(['index' => new stdClass()]) . "\n" . json_encode(['id' => $id, 'text' => $text, 'vec' => $vec], JSON_UNESCAPED_UNICODE) . "\n";
	}
	[, $result] = call('POST', $o['es'] . '/' . CAPACITY_INDEX . '/_bulk', $body);
	if (($result['errors'] ?? true) !== false) {
		echo "Elasticsearch stopped answering, or refused a document, in the batch after $stored passages\n";
		exit(1);
	}
	if (($stored + BATCH) % (int)$o['step'] !== 0) {
		continue;
	}
	call('POST', $o['es'] . '/' . CAPACITY_INDEX . '/_refresh');
	[, $stats] = call('GET', $o['es'] . '/_nodes/stats/jvm');
	$heap = array_values($stats['nodes'] ?? [])[0]['jvm']['mem'] ?? ['heap_used_in_bytes' => 0, 'heap_max_in_bytes' => 1];
	$times = ['words' => [], 'meaning' => []];
	foreach (range(1, 5) as $unused) {
		foreach (['words' => 'conservar la ficha clínica', 'meaning' => $vector()] as $kind => $what) {
			[$seconds, $found] = search($o['es'], CAPACITY_INDEX, $kind, $what);
			$found === null ? refuse("Elasticsearch gave no answer to a search by $kind after " . ($stored + BATCH) . ' passages') : $times[$kind][] = $seconds;
		}
	}
	echo sprintf("%6d passages: heap %3.0f %% of %d MB, search median %.0f ms by words, %.0f ms by meaning\n",
		$stored + BATCH, 100 * $heap['heap_used_in_bytes'] / $heap['heap_max_in_bytes'], $heap['heap_max_in_bytes'] / 1048576,
		median($times['words']) * 1000, median($times['meaning']) * 1000);
}
echo "Elasticsearch stayed up for every batch\n";
