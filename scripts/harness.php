<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

/*
 * What the harness's checks (model-check.php, model-held.php, speech-check.php) share, run inside
 * the instance's Nextcloud container: an HTTP call, TaskProcessing's OCS API as the dev instance's
 * admin, and one task scheduled through it and polled until it settles. A check defines CHECK, its
 * name, before it requires this file.
 */

/** @return array{int, string} the status and the body; the instance's admin signs only calls to the instance */
function call(string $method, string $url, array $headers = [], ?string $body = null): array {
	$curl = curl_init($url);
	if ($body !== null) {
		curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
	}
	curl_setopt_array($curl, [
		CURLOPT_CUSTOMREQUEST => $method,
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_TIMEOUT => 60,
		CURLOPT_HTTPHEADER => $headers,
	]);
	if (str_starts_with($url, 'http://localhost')) {
		curl_setopt($curl, CURLOPT_USERPWD, 'admin:admin');
	}
	$text = curl_exec($curl);
	if ($text === false) {
		fail(CHECK, "$method $url: " . curl_error($curl));
	}
	return [(int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE), (string)$text];
}

/**
 * The models Ollama holds, each tag's digest as its registry names it: what "Ollama holds the
 * Model at the pinned digest" means, asked by model-check's gate and by instance-up's pull
 * decision (model-held) alike.
 */
function held(): array {
	[, $tags] = call('GET', 'http://ollama:11434/api/tags');
	$held = [];
	foreach (json_decode($tags, true)['models'] ?? [] as $entry) {
		$held[$entry['name']] = 'sha256:' . $entry['digest'];
	}
	return $held;
}

/** @return array{int, mixed} the status and the OCS data */
function ocs(string $method, string $path, ?array $body = null): array {
	$headers = ['OCS-APIRequest: true', 'Accept: application/json'];
	if ($body !== null) {
		$headers[] = 'Content-Type: application/json';
	}
	[$status, $text] = call($method, "http://localhost/ocs/v2.php/taskprocessing$path", $headers, $body === null ? null : json_encode($body, JSON_THROW_ON_ERROR));
	return [$status, json_decode($text, true)['ocs']['data'] ?? null];
}

function fail(string $check, string $why): never {
	fwrite(STDERR, "$check: $why\n");
	exit(1);
}

/**
 * Schedules a task of $type on $input as the harness, asks for it every 2 s until it settles or
 * $wait seconds pass, and deletes it; fails unless it succeeded.
 *
 * @return array<string, mixed> the task's output
 */
function answered(string $type, array $input, int $wait): array {
	[$status, $scheduled] = ocs('POST', '/schedule', ['type' => $type, 'appId' => 'ia-harness', 'input' => $input]);
	$task = $scheduled['task'] ?? null;
	if ($status !== 200 || $task === null) {
		fail(CHECK, "scheduling a $type task answered $status: " . json_encode($scheduled));
	}
	$deadline = time() + $wait;
	do {
		sleep(2);
		[, $read] = ocs('GET', "/task/{$task['id']}");
		$task = $read['task'] ?? $task;
	} while (in_array($task['status'], ['STATUS_SCHEDULED', 'STATUS_RUNNING'], true) && time() < $deadline);
	ocs('DELETE', "/task/{$task['id']}");
	if ($task['status'] !== 'STATUS_SUCCESSFUL') {
		fail(CHECK, "the task ended {$task['status']}: " . json_encode($task['errorMessage'] ?? null));
	}
	return $task['output'] ?? [];
}
