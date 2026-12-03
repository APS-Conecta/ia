<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

/*
 * The Reading quality test's comparison (APS-Conecta/ia#17), which alone decides the gate: each
 * protocol's Reading, as «Documentos» lists it, against the answer key generate.php writes. A
 * Reading is right when it is read and both its expiry date and its set of Cargos equal the key's;
 * a protocol «Documentos» doesn't list, or whose Reading isn't read, is wrong in both. It prints
 * counts and the rate only, never a document's name or Reading, and exits 0 when the rate reaches
 * 90 %, 1 below it and 2 on input it can't use, such as a listing whose documents show no Cargos:
 * «IA» hides them (APS-Conecta/ia#51), so the gate runs on a build that shows them.
 *
 * Usage: php compare.php <answer-key.json> <documents.json>
 *   documents.json: the OCS body of GET /ocs/v2.php/apps/ia/api/v1/documents?format=json, as the
 *   test Bulletin's Editor
 */

/** The gate: the share of right Readings «IA» needs, in percent. */
const GATE = 90;

/** Stops with a usage error: nothing is printed on stdout. */
function refuse(string $why): never {
	fwrite(STDERR, "compare.php: $why\n");
	exit(2);
}

/** @return array<mixed> the JSON in $file, decoded */
function decoded(string $file): array {
	$value = json_decode((string)@file_get_contents($file), true);
	return is_array($value) ? $value : refuse("$file holds no JSON object");
}

[, $keyFile, $documentsFile] = $argv + [null, null, null];
if ($keyFile === null || $documentsFile === null) {
	refuse('usage: compare.php <answer-key.json> <documents.json>');
}
$protocols = decoded($keyFile)['protocols'] ?? null;
if (!is_array($protocols) || $protocols === []) {
	refuse("$keyFile holds no protocols");
}
foreach ($protocols as $protocol) {
	if (!is_array($protocol) || !array_key_exists('expires', $protocol) || ($protocol['expires'] !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$protocol['expires']) !== 1) || !is_array($protocol['cargos'] ?? null)) {
		refuse("$keyFile holds a protocol with no expiry date (Y-m-d or null) or Cargos");
	}
}
$listed = decoded($documentsFile)['ocs']['data']['documents'] ?? null;
if (!is_array($listed)) {
	refuse("$documentsFile is no OCS body of «Documentos»");
}
$documents = [];
foreach ($listed as $document) {
	$name = (string)($document['name'] ?? '');
	if (isset($documents[$name])) {
		refuse("$documentsFile lists two documents of one name: the key can't tell them apart");
	}
	if (!is_array($document['cargos'] ?? null)) {
		refuse("$documentsFile lists a document with no Cargos: run the gate on a build of «IA» that shows them (APS-Conecta/ia#51)");
	}
	$documents[$name] = $document;
}

$sorted = static function (array $cargos): array {
	sort($cargos);
	return $cargos;
};
$read = $expiry = $cargos = $both = 0;
foreach ($protocols as $name => $protocol) {
	$document = $documents[$name] ?? null;
	if (($document['status'] ?? null) !== 'read') {
		continue;
	}
	$read++;
	$rightExpiry = $document['expires'] === $protocol['expires'];
	$rightCargos = $sorted($document['cargos']) === $sorted($protocol['cargos']);
	$expiry += (int)$rightExpiry;
	$cargos += (int)$rightCargos;
	$both += (int)($rightExpiry && $rightCargos);
}
$total = count($protocols);
$passes = $both * 100 >= GATE * $total;
printf("Protocols: %d\nRead: %d\nExpiry date right: %d\nCargos right: %d\nBoth right: %d\nRate: %.1f %%\nGate: %s\n",
	$total, $read, $expiry, $cargos, $both, $both * 100 / $total, $passes ? 'passes' : 'fails');
exit($passes ? 0 : 1);
