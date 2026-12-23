<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

/*
 * The search quality test's second question (APS-Conecta/ia#209): what does bge-m3 need in memory
 * beside the Model, with both loaded, and how long does one question's vector and one passage's
 * take? It loads the Model, makes `repeat` vectors of a question and of a passage of the median
 * length (the first is cold), and prints what Ollama says it holds loaded and, when `--container`
 * names Ollama's container, what Docker says that container uses. Start Ollama with compose.yaml
 * (it lets two models stay loaded).
 *
 * Usage: php models.php [--model gemma4:e2b] [--repeat 5] [--ollama http://localhost:11434] [--container <name>]
 */

require __DIR__ . '/lib.php';

$o = options(['model' => 'gemma4:e2b', 'repeat' => '5', 'ollama' => 'http://localhost:11434', 'container' => '']);
$passages = array_column(loadJson(__DIR__ . '/laws.json'), 'text');
usort($passages, fn ($a, $b) => strlen($a) <=> strlen($b));
$passage = $passages[intdiv(count($passages), 2)];
$question = loadJson(__DIR__ . '/questions.json')[0]['question'];

/** @return string what Ollama holds loaded: each model's memory, and how much of it is on the GPU */
$loaded = fn () => implode('; ', array_map(
	fn ($m) => sprintf('%s %.2f GB (%.2f GB on the GPU)', $m['name'], $m['size'] / 1e9, $m['size_vram'] / 1e9),
	answer('GET', $o['ollama'] . '/api/ps')['models'] ?? [],
));

echo 'Machine: ' . machine() . "\n";
$start = microtime(true);
answer('POST', $o['ollama'] . '/api/generate', ['model' => $o['model'], 'prompt' => 'Hola', 'stream' => false, 'options' => ['num_predict' => 4], 'keep_alive' => '10m']);
echo sprintf("%s loaded and answered in %.1f s\n", $o['model'], microtime(true) - $start);
foreach (['question' => $question, 'passage (' . strlen($passage) . ' characters)' => $passage] as $label => $text) {
	$times = array_map(fn () => embed($o['ollama'], [$text])[1], range(1, (int)$o['repeat']));
	echo sprintf("One %s: cold %.1f s, then median %.1f s\n", $label, $times[0], median(array_slice($times, 1) ?: $times));
}
echo 'Loaded after the vectors: ' . $loaded() . "\n";
answer('POST', $o['ollama'] . '/api/generate', ['model' => $o['model'], 'prompt' => 'Hola', 'stream' => false, 'options' => ['num_predict' => 4], 'keep_alive' => '10m']);
echo 'Loaded after the Model answers again: ' . $loaded() . "\n";
if ($o['container'] !== '') {
	passthru('docker stats --no-stream --format ' . escapeshellarg('Container {{.Name}} uses {{.MemUsage}}') . ' ' . escapeshellarg($o['container']));
}
