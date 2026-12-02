<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

/*
 * The harness's proof that the Model answers, run inside the instance's Nextcloud container
 * before the seam suite (make model-check): Ollama holds the Model at the pinned digest, and one
 * core:text2text task scheduled through TaskProcessing's own OCS API comes back successful from
 * the standard connector, through AIO's worker. The task is deleted afterwards.
 *
 * Usage: php model-check.php <model> <digest>   (the dev instance's admin / admin)
 */

const CHECK = 'model-check';
require __DIR__ . '/harness.php';

[, $model, $digest] = $argv + [null, null, null];
if ($model === null || $digest === null) {
	fwrite(STDERR, "usage: model-check.php <model> <digest>\n");
	exit(2);
}

const WAIT = 15 * 60; // seconds: a cold CPU load of the Model plus one short answer

[, $tags] = call('GET', 'http://ollama:11434/api/tags');
$held = [];
foreach (json_decode($tags, true)['models'] ?? [] as $entry) {
	$held[$entry['name']] = 'sha256:' . $entry['digest'];
}
if (($held[$model] ?? null) !== $digest) {
	fail(CHECK, "Ollama holds $model at " . ($held[$model] ?? 'no digest') . ", not the pinned $digest");
}
echo "Ollama holds $model at the pinned digest.\n";

$output = answered('core:text2text', ['input' => 'Responde solo con la palabra: listo'], WAIT);
echo 'The Model answered through TaskProcessing: ' . trim((string)($output['output'] ?? '')) . "\n";
