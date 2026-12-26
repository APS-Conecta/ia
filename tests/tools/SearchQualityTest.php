<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Tests\Tools;

/**
 * The search quality test's scoring (APS-Conecta/ia#209), through its command line, over a few
 * made-up passages and no Model: the table of words, meaning and both, the weight, the positions,
 * a run on part of the set, and the question set's own consistency with the corpus; and
 * capacity.php against a stand-in Elasticsearch, for the heap it reads and a search
 * answered with an error.
 */
final class SearchQualityTest extends ToolTestCase {
	protected const TOOL = __DIR__ . '/../../tools/search-quality';
	/** JVM stats of a node with 128 of its 512 MB of heap in use. */
	private const JVM_STATS = '{"nodes": {"n": {"jvm": {"mem": {"heap_used_in_bytes": 134217728, "heap_max_in_bytes": 536870912}}}}}';

	public function testEachWayOfRankingCountsTheRightArticleFirstAndInTheFirstSix(): void {
		// Question 1: words put the answer first, meaning sixth. Question 2: words seventh, meaning first.
		$filler = ['f1', 'f2', 'f3', 'f4', 'f5'];
		[$code, $out] = $this->score(
			[['a', 'staff', ['A']], ['b', 'staff', ['B']]],
			['words' => [['A', ...$filler], [...$filler, 'f6', 'B']], 'meaning' => [[...$filler, 'A'], ['B', ...$filler]]],
		);
		self::assertSame(0, $code, $out);
		self::assertMatchesRegularExpression('/^words\s+staff\s+1 \/  1 of  2/m', $out);
		self::assertMatchesRegularExpression('/^meaning\s+staff\s+1 \/  2 of  2/m', $out);
		self::assertStringContainsString(' 1  staff  words 1   meaning 6   ', $out);
		self::assertStringContainsString(' 2  staff  words 7   meaning 1   ', $out);
	}

	public function testTheWeightMovesBothFromWordsAloneToMeaningAlone(): void {
		// Words rank the answer first, meaning ranks a wrong passage first and the answer second.
		[$code, $out] = $this->score([['a', 'staff', ['A']]], ['words' => [['A', 'X']], 'meaning' => [['X', 'A']]]);
		self::assertSame(0, $code, $out);
		self::assertMatchesRegularExpression('/^weight 0\s+staff\s+1 \/  1 of  1/m', $out);
		self::assertMatchesRegularExpression('/^weight 1\s+staff\s+0 \/  1 of  1/m', $out);
		[, $heavy] = $this->score([['a', 'staff', ['A']]], ['words' => [['A', 'X']], 'meaning' => [['X', 'A']]], '0.9');
		self::assertStringContainsString('both (meaning weighs 0.9)', $heavy);
		self::assertStringContainsString('both 2', $heavy);
	}

	public function testTheAnswersOfIaItselfTakeThePlaceOfTheJoinedRankings(): void {
		[$code, $out] = $this->score([['a', 'staff', ['A']]], ['words' => [['X', 'A']], 'meaning' => [['X', 'Y', 'A']], 'ia' => [['A', 'X']]]);
		self::assertSame(0, $code, $out);
		self::assertMatchesRegularExpression('/^«IA»\s+staff\s+1 \/  1 of  1/m', $out);
		self::assertStringContainsString(' 1  staff  words 2   meaning 3   «IA» 1  ', $out);
		self::assertStringNotContainsString('both', $out);
		self::assertStringNotContainsString('weight', $out);
	}

	public function testAnyOfSeveralAnswersCountsAndAMissingOneIsADash(): void {
		[$code, $out] = $this->score(
			[['a', 'exact', ['A1', 'A2']], ['b', 'exact', ['B']]],
			['words' => [['X', 'A2', 'A1'], ['X', 'Y']], 'meaning' => [['A1'], ['B']]],
		);
		self::assertSame(0, $code, $out);
		self::assertStringContainsString(' 1  exact  words 2   meaning 1   ', $out);
		self::assertStringContainsString(' 2  exact  words -   meaning 1   ', $out);
	}

	public function testARunOnPartOfTheSetScoresOnlyTheQuestionsItHolds(): void {
		[$code, $out] = $this->score(
			[['a', 'staff', ['A']], ['b', 'staff', ['B']], ['c', 'exact', ['C']]],
			['words' => [1 => ['B']], 'meaning' => [1 => ['B']]],
		);
		self::assertSame(0, $code, $out);
		self::assertStringContainsString('Questions scored: 1 of 3; passages with vectors: 1/3', $out);
		self::assertMatchesRegularExpression('/^words\s+staff\s+1 \/  1 of  1\s+exact\s+0 \/  0 of  0/m', $out);
		self::assertStringContainsString(' 2  staff  words 1', $out);
		self::assertStringNotContainsString(' 1  staff', $out);
	}

	public function testItRefusesAWeightOutsideZeroToOneAndRankingsOfNoQuestion(): void {
		[$code, , $err] = $this->score([['a', 'staff', ['A']]], ['words' => [['A']], 'meaning' => [['A']]], '1.5');
		self::assertSame(2, $code);
		self::assertStringContainsString('the weight is between 0 and 1', $err);
		[$code, $out, $err] = $this->score([['a', 'staff', ['A']]], ['words' => [], 'meaning' => []]);
		self::assertSame(2, $code);
		self::assertSame('', $out);
		self::assertStringContainsString('the rankings hold no question of the set', $err);
	}

	public function testEveryAnswerOfTheQuestionSetIsAPassageOfTheCorpus(): void {
		$ids = array_column($this->json('laws.json'), 'id');
		$questions = $this->json('questions.json');
		$groups = array_count_values(array_column($questions, 'group'));
		self::assertSame(26, $groups['staff']);
		self::assertGreaterThanOrEqual(10, $groups['exact']);
		foreach ($questions as $question) {
			self::assertNotSame([], $question['answers']);
			self::assertSame([], array_diff($question['answers'], $ids), 'an answer of «' . $question['question'] . '» is no passage of laws.json');
		}
		self::assertSame(count($ids), count(array_unique($ids)));
	}

	public function testCapacityPrintsTheHeapAndRefusesAnAnswerWithoutIt(): void {
		[$code, $out, $err] = $this->capacity(self::JVM_STATS);
		self::assertSame(0, $code, $err);
		self::assertStringContainsString('500 passages: heap  25 % of 512 MB', $out);
		foreach (['no JSON' => 'gave no JSON', '{"nodes": {"n": {"jvm": {}}}}' => 'gave no heap'] as $stats => $why) {
			[$code, $out, $err] = $this->capacity($stats);
			self::assertSame(2, $code, $out);
			self::assertStringContainsString($why, $err);
			self::assertStringNotContainsString('heap', $out);
		}
	}

	public function testCapacityRefusesASearchAnsweredWithAnError(): void {
		[$code, $out, $err] = $this->capacity(self::JVM_STATS, 429, '{"error":{"type":"circuit_breaking_exception"},"status":429}');
		self::assertSame(2, $code, $out);
		self::assertStringContainsString('gave no answer to a search by words', $err);
		self::assertStringNotContainsString('heap', $out);
	}

	/** @return array{int, string, string} the exit code, stdout and stderr of capacity.php, one batch long, on a stand-in Elasticsearch whose JVM stats are $stats and which answers a search with $status and $search */
	private function capacity(string $stats, int $status = 200, string $search = '{"errors": false}'): array {
		file_put_contents($this->dir . '/stats', $stats);
		file_put_contents($this->dir . '/search', $search);
		file_put_contents($this->dir . '/elasticsearch.php', <<<PHP
			<?php
			if (str_ends_with(\$_SERVER['REQUEST_URI'], '/_search')) {
				http_response_code($status);
				readfile(__DIR__ . '/search');
			} else {
				echo str_ends_with(\$_SERVER['REQUEST_URI'], '/_nodes/stats/jvm') ? file_get_contents(__DIR__ . '/stats') : '{"errors": false}';
			}
			PHP);
		$server = proc_open([PHP_BINARY, '-S', '127.0.0.1:0', $this->dir . '/elasticsearch.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']], $pipes);
		self::assertIsResource($server);
		try {
			// The server's first line, which comes once it listens, names its port.
			self::assertSame(1, preg_match('#http://127\.0\.0\.1:[1-9]\d*#', (string)fgets($pipes[2]), $address));
			return self::script('capacity.php', '--docs', '500', '--step', '500', '--es', $address[0]);
		} finally {
			proc_terminate($server);
			proc_close($server);
		}
	}

	/** @return array<mixed> a JSON file of the tool, decoded */
	private function json(string $name): array {
		return json_decode((string)file_get_contents(self::TOOL . '/' . $name), true, 512, JSON_THROW_ON_ERROR);
	}

	/**
	 * @param list<array{string, string, list<string>}> $questions question, group, answers
	 * @param array<string, array<int, list<string>>> $rankings the words' and the meaning's ranking of each question number
	 * @return array{int, string, string} the exit code, stdout and stderr of score.php
	 */
	private function score(array $questions, array $rankings, string $weight = '0.5'): array {
		file_put_contents($this->dir . '/questions.json', json_encode(array_map(fn ($q) => ['question' => $q[0], 'group' => $q[1], 'answers' => $q[2]], $questions)));
		file_put_contents($this->dir . '/rankings.json', json_encode($rankings + ['vectors' => count($rankings['meaning']) . '/' . count($questions)]));
		return self::script('score.php', '--questions', $this->dir . '/questions.json', '--rankings', $this->dir . '/rankings.json', '--weight', $weight);
	}
}
