<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

/*
 * The search quality test's scoring (APS-Conecta/ia#209), which informs and decides nothing: how
 * often an answer of questions.json is the first passage, and among the first 6, for words, for
 * meaning and for both, and each question's position. «Both» joins the two rankings by reciprocal
 * rank fusion, the meaning's ranking weighing `weight` and the words' 1 - `weight`; a sweep of
 * the weight follows the table. Only the questions the rankings hold are scored, so a partial
 * run prints a partial table. The tool prints question numbers, never a passage's text.
 *
 * Usage: php score.php [--questions questions.json] [--rankings rankings.json] [--weight 0.5]
 *   rankings.json: {"words": {"<question number>": ["<passage id>", …]}, "meaning": {…}, "vectors": "<made>/<all>"},
 *   each list best first, the question numbers counting from 0 in questions.json (run.php writes it)
 */

require __DIR__ . '/lib.php';

/** The constant of reciprocal rank fusion: how fast a rank's share falls (Cormack et al., 2009). */
const FUSION_K = 60;

/** @return list<string> the two rankings joined, the meaning's weighing $weight */
function fuse(array $words, array $meaning, float $weight): array {
	$score = [];
	foreach ($words as $rank => $id) {
		$score[$id] = ($score[$id] ?? 0) + (1 - $weight) / (FUSION_K + $rank + 1);
	}
	foreach ($meaning as $rank => $id) {
		$score[$id] = ($score[$id] ?? 0) + $weight / (FUSION_K + $rank + 1);
	}
	arsort($score);
	return array_map('strval', array_keys($score));
}

/** @return ?int the 1-based position of the first answer in the ranking, null when none is in it */
function position(array $ranking, array $answers): ?int {
	$found = array_filter(array_map(fn ($answer) => array_search($answer, $ranking, true), $answers), fn ($rank) => $rank !== false);
	return $found === [] ? null : min($found) + 1;
}

/** @return string the cell of a group: the questions whose position is 1, and within TOP, of those scored */
function cell(array $positions): string {
	$first = count(array_filter($positions, fn ($p) => $p === 1));
	$top = count(array_filter($positions, fn ($p) => $p !== null && $p <= TOP));
	return sprintf('%2d / %2d of %2d', $first, $top, count($positions));
}

$options = options(['questions' => __DIR__ . '/questions.json', 'rankings' => __DIR__ . '/rankings.json', 'weight' => '0.5']);
$weight = (float)$options['weight'];
($weight >= 0 && $weight <= 1) || refuse('the weight is between 0 and 1');
$questions = loadJson($options['questions']);
$rankings = loadJson($options['rankings']);
$scored = array_intersect_key($questions, $rankings['words'] ?? []);
$scored !== [] || refuse('the rankings hold no question of the set');

$positions = function (callable $ranking) use ($scored): array {
	$byGroup = [];
	foreach ($scored as $number => $question) {
		$byGroup[$question['group']][$number] = position($ranking($number), $question['answers']);
	}
	return $byGroup;
};
$words = fn ($n) => $rankings['words'][$n];
$meaning = fn ($n) => $rankings['meaning'][$n];
$both = fn (float $w) => fn ($n) => fuse($rankings['words'][$n], $rankings['meaning'][$n], $w);

echo 'Questions scored: ' . count($scored) . ' of ' . count($questions) . '; passages with vectors: ' . ($rankings['vectors'] ?? 'unknown') . "\n";
echo 'Right article first / among the first ' . TOP . "\n";
$rows = ['words' => $words, 'meaning' => $meaning, "both (meaning weighs $weight)" => $both($weight)];
foreach ($rows as $label => $ranking) {
	$groups = $positions($ranking);
	echo sprintf('%-30s', $label) . implode('   ', array_map(fn ($g) => "$g " . cell($groups[$g] ?? []), ['staff', 'exact'])) . "\n";
}
echo "\nThe meaning's weight, 0 = words alone, 1 = meaning alone\n";
for ($w = 0; $w <= 10; $w++) {
	$groups = $positions($both($w / 10));
	echo sprintf('%-30s', 'weight ' . $w / 10) . implode('   ', array_map(fn ($g) => "$g " . cell($groups[$g] ?? []), ['staff', 'exact'])) . "\n";
}
echo "\nPosition of the right article, per question (- when not in the ranking)\n";
$each = [$positions($words), $positions($meaning), $positions($both($weight))];
foreach ($scored as $number => $question) {
	$cells = array_map(fn ($groups) => $groups[$question['group']][$number] ?? '-', $each);
	echo sprintf('%2d  %-6s words %-3s meaning %-3s both %-3s', $number + 1, $question['group'], ...$cells) . "\n";
}
