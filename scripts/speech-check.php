<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

/*
 * The harness's proof that the Speech model answers, run inside the instance's Nextcloud
 * container before the seam suite (make speech-check): one core:audio2text task in Spanish,
 * scheduled through TaskProcessing's own OCS API on a spoken WAV in the admin's Files, comes back
 * successful with text from the standard connector's speech address, through AIO's worker. The
 * task and the file are deleted afterwards.
 *
 * Usage: php speech-check.php <wav>   (the dev instance's admin / admin)
 */

[, $wav] = $argv + [null, null];
if ($wav === null || !is_file($wav)) {
	fwrite(STDERR, "usage: speech-check.php <wav>\n");
	exit(2);
}

const WAIT = 5 * 60; // seconds: the Speech model's first answer on a CPU runner
const DAV = 'http://localhost/remote.php/dav/files/admin/ia-speech-check.wav';

/** @return array{int, string} the status and the body */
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
		CURLOPT_USERPWD => 'admin:admin',
	]);
	$text = curl_exec($curl);
	if ($text === false) {
		fail("$method $url: " . curl_error($curl));
	}
	return [(int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE), (string)$text];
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

function fail(string $why): never {
	fwrite(STDERR, "speech-check: $why\n");
	exit(1);
}

[$status] = call('PUT', DAV, [], (string)file_get_contents($wav));
if (!in_array($status, [201, 204], true)) {
	fail("uploading the WAV answered $status");
}
[, $found] = call('PROPFIND', DAV, ['Depth: 0'], '<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns"><d:prop><oc:fileid/></d:prop></d:propfind>');
if (preg_match('~<oc:fileid>(\d+)</oc:fileid>~', $found, $id) !== 1) {
	fail('the uploaded WAV has no file id');
}

[$status, $scheduled] = ocs('POST', '/schedule', [
	'type' => 'core:audio2text',
	'appId' => 'ia-harness',
	'input' => ['input' => (int)$id[1], 'language' => 'es'],
]);
$task = $scheduled['task'] ?? null;
if ($status !== 200 || $task === null) {
	call('DELETE', DAV);
	fail("scheduling a core:audio2text task answered $status: " . json_encode($scheduled));
}

$deadline = time() + WAIT;
do {
	sleep(2);
	[, $read] = ocs('GET', "/task/{$task['id']}");
	$task = $read['task'] ?? $task;
} while (in_array($task['status'], ['STATUS_SCHEDULED', 'STATUS_RUNNING'], true) && time() < $deadline);

ocs('DELETE', "/task/{$task['id']}");
call('DELETE', DAV);
if ($task['status'] !== 'STATUS_SUCCESSFUL') {
	fail("the task ended {$task['status']}: " . json_encode($task['errorMessage'] ?? null));
}
$text = trim((string)($task['output']['output'] ?? ''));
if ($text === '') {
	fail('the Speech model answered no text for spoken Spanish');
}
echo 'The Speech model answered through TaskProcessing: ' . mb_strlen($text) . " characters of text.\n";
