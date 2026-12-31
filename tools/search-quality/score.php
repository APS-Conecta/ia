<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

/*
 * The search quality test's scoring (APS-Conecta/ia#209), which informs and decides nothing: how
 * often an answer of questions.json is the first passage, and among the first 6, for words, for
 * meaning and for both, and each question's position. For documents-questions.json (APS-Conecta/ia#316)
 * it counts the right document and, on the actas, the right passage, first, among the first 6 and among
 * the first 20, once each question's documents, passages and quotes are found in `passages`. «Both» joins the two rankings as «IA» does
 * (Search::joined), the meaning's ranking weighing `weight` and the words' 1 - `weight`; a sweep of
 * the weight follows the table. Rankings that hold «IA»'s own answers (IaRankingTest.php) get a row
 * for them in place of «both» and the sweep. Only the questions the rankings hold are scored, so a partial
 * run prints a partial table. Rankings that hold the questions of unanswered-questions.json, which no made-up document
 * answers (APS-Conecta/ia#317), get a row for each of their groups: how many find something by meaning when each passage must
 * reach Search::LIKENESS, and how many in «IA», where only the nearest must, with the passages each way finds in all.
 * The tool prints question numbers, never a passage's text.
 *
 * Usage: php score.php [--questions questions.json] [--rankings rankings.json] [--weight 0.8] [--passages documents.json]
 *   rankings.json: {"words": {"<question number>": ["<passage id>", …]}, "meaning": {…}, "ia": {…}, "vectors": "<made>/<all>"},
 *   each list best first, the question numbers counting from 0 in questions.json (run.php writes it), and in
 *   "unanswered", {"meaning": […], "likeness": [[<cosine of each passage near it>, …], …]} (rank.php writes it)
 */

use OCA\Ia\Search\Search;

require __DIR__ . '/lib.php';

/** @return list<string> the two rankings joined, the meaning's weighing $weight */
function fuse(array $words, array $meaning, float $weight): array {
	return array_map('strval', array_keys(Search::joined(array_flip($words), array_flip($meaning), $weight)));
}

/** @return ?int the 1-based position of the first answer in the ranking, null when none is in it */
function position(array $ranking, array $answers): ?int {
	$found = array_filter(array_map(fn ($answer) => array_search($answer, $ranking, true), $answers), fn ($rank) => $rank !== false);
	return $found === [] ? null : min($found) + 1;
}

/** @return list<string> the ranking with the document of each passage in its place */
function documents(array $ranking): array {
	return array_map(fn ($id) => substr($id, 0, (int)strrpos($id, ', ')), $ranking);
}

/** @return string the cell of a column: the questions whose position is 1, and within each of $tops, of those scored */
function cell(array $positions, array $tops): string {
	$within = fn ($top) => sprintf('%2d', count(array_filter($positions, fn ($p) => $p !== null && $p <= $top)));
	return implode(' / ', array_map($within, [1, ...$tops])) . sprintf(' of %2d', count($positions));
}

$options = options(['questions' => __DIR__ . '/questions.json', 'rankings' => __DIR__ . '/rankings.json', 'weight' => (string)Search::MEANING, 'passages' => __DIR__ . '/documents.json']);
$weight = (float)$options['weight'];
($weight >= 0 && $weight <= 1) || refuse('the weight is between 0 and 1');
$questions = loadJson($options['questions']);
$rankings = loadJson($options['rankings']);
$scored = array_intersect_key($questions, $rankings['words'] ?? []);
$scored !== [] || refuse('the rankings hold no question of the set');

$onDocuments = isset(reset($questions)['documents']);
if ($onDocuments) {
	$wrong = wrong($questions, loadJson($options['passages']));
	$wrong === [] || refuse(implode('; ', $wrong));
}
// Each column: how its questions' group starts, what is right for one of them, and how a ranking names that.
$columns = $onDocuments ? [
	'actas, document' => ['actas', fn ($question) => $question['documents'], documents(...)],
	'actas, passage' => ['actas', fn ($question) => array_keys($question['quotes']), fn ($ranking) => $ranking],
	'rest, document' => ['rest', fn ($question) => $question['documents'], documents(...)],
] : array_map(fn ($group) => [$group, fn ($question) => $question['answers'], fn ($ranking) => $ranking], ['staff' => 'staff', 'exact' => 'exact']);
$tops = $onDocuments ? [TOP, MOST] : [TOP];
$right = $onDocuments ? 'document/passage' : 'article';

$positions = function (callable $ranking) use ($scored, $columns): array {
	$found = array_fill_keys(array_keys($columns), []);
	foreach ($columns as $column => [$group, $answers, $named]) {
		foreach ($scored as $number => $question) {
			if (str_starts_with($question['group'], $group)) {
				$found[$column][$number] = position($named($ranking($number)), $answers($question));
			}
		}
	}
	return $found;
};
$row = fn (string $label, callable $ranking) => sprintf('%-30s', $label)
	. implode('   ', array_map(fn ($column, $found) => "$column " . cell($found, $tops), array_keys($columns), $positions($ranking))) . "\n";
$words = fn ($n) => $rankings['words'][$n];
$meaning = fn ($n) => $rankings['meaning'][$n];
$both = fn (float $w) => fn ($n) => fuse($rankings['words'][$n], $rankings['meaning'][$n], $w);

echo 'Questions scored: ' . count($scored) . ' of ' . count($questions) . '; passages with vectors: ' . ($rankings['vectors'] ?? 'unknown') . "\n";
echo "Right $right first" . implode('', array_map(fn ($top) => " / among the first $top", $tops)) . "\n";
$ia = isset($rankings['ia']);
$rows = ['words' => $words, 'meaning' => $meaning] + ($ia ? ['«IA»' => fn ($n) => $rankings['ia'][$n]] : ["both (meaning weighs $weight)" => $both($weight)]);
foreach ($rows as $label => $ranking) {
	echo $row($label, $ranking);
}
echo $ia ? '' : "\nThe meaning's weight, 0 = words alone, 1 = meaning alone\n";
for ($w = 0; !$ia && $w <= 10; $w++) {
	echo $row('weight ' . $w / 10, $both($w / 10));
}
if (isset($rankings['unanswered'])) {
	$groups = [];
	foreach (array_column(loadJson(__DIR__ . '/unanswered-questions.json'), 'group') as $number => $group) {
		$likeness = $rankings['unanswered']['likeness'][$number];
		$groups[$group]['each'][] = count(array_filter($likeness, fn ($one) => $one >= Search::LIKENESS));
		$groups[$group]['nearest'][] = count($rankings['unanswered']['meaning'][$number]);
		$groups[$group]['likeness'][] = max([0, ...$likeness]);
	}
	$some = fn ($found) => sprintf('%2d of %2d (%d passages)', count(array_filter($found)), count($found), array_sum($found));
	echo "\nQuestions that no made-up document answers and find something by meaning, the least likeness being " . Search::LIKENESS . "\n";
	foreach ($groups as $group => ['each' => $each, 'nearest' => $nearest, 'likeness' => $likeness]) {
		echo sprintf("%-15s asked of each passage %s   of the nearest alone, as «IA» %s   likeness of the nearest, at most %.3f\n", $group, $some($each), $some($nearest), max($likeness));
	}
}
echo "\nPosition of the right $right, per question (- when not in the ranking)\n";
$each = array_map($positions, array_values($rows));
$wide = max(6, ...array_map(strlen(...), array_column($scored, 'group')));
$narrow = $onDocuments ? 5 : 3;
foreach ($scored as $number => $question) {
	$cells = array_map(fn ($found) => implode('/', array_map(fn ($of) => $of[$number] ?? '-', array_filter($found, fn ($of) => array_key_exists($number, $of)))), $each);
	echo sprintf("%2d  %-{$wide}s words %-{$narrow}s meaning %-{$narrow}s " . ($ia ? '«IA»' : 'both') . " %-{$narrow}s", $number + 1, $question['group'], ...$cells) . "\n";
}
