<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

/*
 * The harness's answer to whether Ollama holds the Model at the pinned digest, asked inside the
 * instance's Nextcloud container by the Makefile's instance-up before it pulls: exit 0 when it
 * does — every blob is already present, while the pull would still ask registry.ollama.ai for
 * its manifest, which a registry outage fails even with the Model cached (#83) — and exit 1
 * when it does not, so the pull runs. The suite's provisionador asks Ollama the same question
 * before the suite pulls (gestion-aio local_ai.py), and model-check verifies the digest again
 * at the gate, whatever the pull did.
 *
 * Usage: php model-held.php <model> <digest>
 */

const CHECK = 'model-held';
require __DIR__ . '/harness.php';

[, $model, $digest] = $argv + [null, null, null];
if ($model === null || $digest === null) {
	fwrite(STDERR, "usage: model-held.php <model> <digest>\n");
	exit(2);
}

$held = held();
if (($held[$model] ?? null) === $digest) {
	echo "Ollama holds $model at the pinned digest.\n";
	exit(0);
}
fwrite(STDERR, "Ollama holds $model at " . ($held[$model] ?? 'no digest') . ", not the pinned $digest.\n");
exit(1);
