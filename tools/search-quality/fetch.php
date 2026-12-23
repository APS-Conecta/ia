<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

/*
 * Writes laws.json, the search quality test's corpus (APS-Conecta/ia#209): one passage per
 * article of each law, from LeyChile's public text, run once by hand and kept in the repo. The
 * first four laws hold the answers of questions.json; the other two are text to confuse the search.
 *
 * Usage: php fetch.php [--out laws.json]
 */

require __DIR__ . '/lib.php';

/** LeyChile's idNorma of each law, as www.bcn.cl/leychile/navegar?idNorma=N names it. */
const LAWS = [
	'Ley 20.584' => 1039348,
	'Ley 19.966' => 229834,
	'Ley 19.628' => 141599,
	'Decreto 41 de 2012' => 1046753,
	'Ley 21.719' => 1209272,
	'Ley 21.663' => 1202434,
];

/** @return list<string> the text of each leaf of LeyChile's tree of a norm, its margin notes (modification annotations) left out */
function leaves(array $nodes): array {
	$texts = [];
	foreach ($nodes as $node) {
		if (isset($node['h'])) {
			array_push($texts, ...leaves($node['h']));
		} elseif (isset($node['t'])) {
			$text = html_entity_decode(strip_tags(str_replace('</div>', "\n", preg_replace('~<span class="n".*?</span>~s', '', $node['t']))), ENT_QUOTES | ENT_HTML5);
			$texts[] = trim((string)preg_replace(['/[ \x{A0}\t]+/u', '/\s*\n\s*/'], [' ', "\n"], $text));
		}
	}
	return $texts;
}

$out = options(['out' => __DIR__ . '/laws.json'])['out'];
$passages = [];
foreach (LAWS as $law => $idNorma) {
	$context = stream_context_create(['http' => ['header' => "User-Agent: Mozilla/5.0\r\n", 'timeout' => 60]]);
	$norm = json_decode((string)@file_get_contents("https://nuevo.leychile.cl/servicios/Navegar/get_norma_json?idNorma=$idNorma", false, $context), true);
	is_array($norm) || refuse("LeyChile gave no text for $law");
	// A leaf holds one article, or several; a line that starts an article starts a passage. «Artículo 5º
	// bis.-» becomes «Artículo 5 bis»; a later article of the same name (a law that rewrites another's)
	// gets « (2)».
	foreach (array_merge(...array_map(fn ($leaf) => preg_split('/\n(?="?Art[íi]culo\s+\d)/iu', $leaf), leaves($norm['html']))) as $text) {
		if (!preg_match('/^"?Art[íi]culo\s+(\d+)\s*[º°o]?(?:\s+(bis|ter|quáter|quinquies|sexies|septies))?\s*\./iu', $text, $name)) {
			continue;
		}
		$id = "$law, Artículo $name[1]" . (isset($name[2]) ? ' ' . strtolower($name[2]) : '');
		for ($copy = 2; isset($passages[$id]); $copy++) {
			$id = preg_replace('/ \(\d+\)$/', '', $id) . " ($copy)";
		}
		$passages[$id] = ['id' => $id, 'law' => $law, 'text' => ltrim($text, '"')];
	}
}
file_put_contents($out, json_encode(array_values($passages), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
echo count($passages) . " passages\n";
