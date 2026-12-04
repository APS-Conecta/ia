<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

/*
 * The Acta quality check's report (APS-Conecta/ia#67): each synthetic meeting's Acta against the
 * key generate.py writes, found versus expected Acuerdos and Pendientes. A report, never a gate:
 * the pass mark is the quality check's (spec ia#53, Testing Decisions), so it exits 0 whatever it
 * finds, and 2 on a key it can't use. It prints each meeting's title and counts only, never what
 * an Acta says.
 *
 * An expected Acuerdo is found when one row of the Acta's «Acuerdos» table names it in its Acuerdo
 * cell (a word of the key's «about» starts a word there), its responsible in the Responsable cell
 * and its deadline in the Plazo cell (one of the key's forms, as whole words); an expected
 * Pendiente when one paragraph under «PENDIENTES» names it. Case and accents don't count, and one
 * row or paragraph is found for one expected item at most. A meeting with no readable Acta finds
 * nothing.
 *
 * Usage: php compare.php <key.json> <actas-dir>
 *   actas-dir: each meeting's Acta as <slug>.odt, as tests/browser/acta-quality.js saves it
 */

/** Stops with a usage error: nothing is printed on stdout. */
function refuse(string $why): never {
	fwrite(STDERR, "compare.php: $why\n");
	exit(2);
}

/** $text in lower case, without accents and with single spaces. */
function plain(string $text): string {
	$lower = strtr(mb_strtolower($text), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
	return trim((string)preg_replace('/\s+/u', ' ', $lower));
}

/** Whether one of $forms is in $text as whole words, or, with $prefix, starts a word there. */
function names(string $text, array $forms, bool $prefix = false): bool {
	foreach ($forms as $form) {
		$end = $prefix ? '' : '(?![\p{L}\p{N}])';
		if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote(plain($form), '/') . $end . '/u', plain($text)) === 1) {
			return true;
		}
	}
	return false;
}

/**
 * The Acta in $file: the cells of each row of its «Acuerdos» table but the first, and the
 * paragraphs under its «PENDIENTES» heading. Null when there is no readable ODT.
 *
 * @return array{acuerdos: list<list<string>>, pendientes: list<string>}|null
 */
function acta(string $file): ?array {
	$zip = new ZipArchive();
	if (!is_file($file) || $zip->open($file, ZipArchive::RDONLY) !== true) {
		return null;
	}
	$xml = $zip->getFromName('content.xml');
	$zip->close();
	$dom = new DOMDocument();
	if ($xml === false || !@$dom->loadXML($xml)) {
		return null;
	}
	$path = new DOMXPath($dom);
	$path->registerNamespace('table', 'urn:oasis:names:tc:opendocument:xmlns:table:1.0');
	$path->registerNamespace('text', 'urn:oasis:names:tc:opendocument:xmlns:text:1.0');
	$path->registerNamespace('office', 'urn:oasis:names:tc:opendocument:xmlns:office:1.0');
	$acuerdos = [];
	foreach ($path->query('//table:table[@table:name="Acuerdos"]/table:table-row[position() > 1]') as $row) {
		$acuerdos[] = array_map(static fn (DOMNode $cell): string => $cell->textContent, iterator_to_array($path->query('table:table-cell', $row)));
	}
	$pendientes = [];
	$under = false;
	foreach ($path->query('//office:text/*') as $block) {
		if ($block->localName === 'h') {
			$under = plain($block->textContent) === 'pendientes';
		} elseif ($under && $block->localName === 'p') {
			$pendientes[] = $block->textContent;
		}
	}
	return ['acuerdos' => $acuerdos, 'pendientes' => $pendientes];
}

/**
 * How many of $expected one of $found answers, each of $found answering one at most.
 *
 * @template T
 * @param list<array<string, list<string>>> $expected
 * @param list<T> $found
 * @param callable(array<string, list<string>>, T): bool $answers
 */
function matched(array $expected, array $found, callable $answers): int {
	$count = 0;
	foreach ($expected as $item) {
		foreach ($found as $i => $one) {
			if ($answers($item, $one)) {
				unset($found[$i]);
				$count++;
				break;
			}
		}
	}
	return $count;
}

[, $keyFile, $actas] = $argv + [null, null, null];
if ($keyFile === null || $actas === null) {
	refuse('usage: compare.php <key.json> <actas-dir>');
}
$meetings = json_decode((string)@file_get_contents($keyFile), true)['meetings'] ?? null;
if (!is_array($meetings) || $meetings === []) {
	refuse("$keyFile holds no meetings");
}
$listed = static fn (mixed $value): bool => is_array($value) && $value !== [] && array_is_list($value) && array_filter($value, 'is_string') === $value;
foreach ($meetings as $meeting) {
	$fields = ['acuerdos' => ['about', 'responsible', 'deadline'], 'pendientes' => ['about']];
	$valid = is_string($meeting['slug'] ?? null) && is_string($meeting['title'] ?? null);
	foreach ($fields as $section => $keys) {
		$valid = $valid && is_array($meeting[$section] ?? null) && $meeting[$section] !== []
			&& array_filter($meeting[$section], static fn (mixed $item): bool => count(array_filter($keys, static fn (string $key): bool => $listed($item[$key] ?? null))) === count($keys)) === $meeting[$section];
	}
	if (!$valid) {
		refuse("$keyFile holds a meeting with no slug, title, Acuerdos (about, responsible, deadline) or Pendientes (about)");
	}
}

$totals = ['acuerdos' => [0, 0], 'pendientes' => [0, 0]];
foreach ($meetings as $meeting) {
	$acta = acta("$actas/{$meeting['slug']}.odt");
	$found = [
		'acuerdos' => $acta === null ? 0 : matched($meeting['acuerdos'], $acta['acuerdos'], static fn (array $item, array $row): bool => names($row[1] ?? '', $item['about'], true)
			&& names($row[2] ?? '', $item['responsible']) && names($row[3] ?? '', $item['deadline'])),
		'pendientes' => $acta === null ? 0 : matched($meeting['pendientes'], $acta['pendientes'], static fn (array $item, string $line): bool => names($line, $item['about'], true)),
	];
	foreach ($totals as $section => [$sum, $of]) {
		$totals[$section] = [$sum + $found[$section], $of + count($meeting[$section])];
	}
	echo "{$meeting['title']}: " . ($acta === null ? 'no Acta, ' : '')
		. "Acuerdos {$found['acuerdos']} of " . count($meeting['acuerdos']) . ", Pendientes {$found['pendientes']} of " . count($meeting['pendientes']) . "\n";
}
foreach ($totals as $section => [$sum, $of]) {
	echo ucfirst($section) . ": $sum of $of (" . number_format(100 * $sum / $of, 1) . " %)\n";
}
