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

const CHECK = 'speech-check';
require __DIR__ . '/harness.php';

[, $wav] = $argv + [null, null];
if ($wav === null || !is_file($wav)) {
	fwrite(STDERR, "usage: speech-check.php <wav>\n");
	exit(2);
}

const WAIT = 5 * 60; // seconds: the Speech model's first answer on a CPU runner
const DAV = 'http://localhost/remote.php/dav/files/admin/ia-speech-check.wav';

[$status] = call('PUT', DAV, [], (string)file_get_contents($wav));
if (!in_array($status, [201, 204], true)) {
	fail(CHECK, "uploading the WAV answered $status");
}
register_shutdown_function(static fn () => call('DELETE', DAV));
[, $found] = call('PROPFIND', DAV, ['Depth: 0'], '<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns"><d:prop><oc:fileid/></d:prop></d:propfind>');
if (preg_match('~<oc:fileid>(\d+)</oc:fileid>~', $found, $id) !== 1) {
	fail(CHECK, 'the uploaded WAV has no file id');
}

$output = answered('core:audio2text', ['input' => (int)$id[1], 'language' => 'es'], WAIT);
$text = trim((string)($output['output'] ?? ''));
if ($text === '') {
	fail(CHECK, 'the Speech model answered no text for spoken Spanish');
}
echo 'The Speech model answered through TaskProcessing: ' . mb_strlen($text) . " characters of text.\n";
