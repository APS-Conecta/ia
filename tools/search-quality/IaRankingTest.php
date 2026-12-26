<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Tests\Seam;

/**
 * The search quality test on «IA»'s own ranking (APS-Conecta/ia#213), by hand and never in CI: make search-quality runs
 * it in the throwaway instance, with seam 1's helpers. The laws go through the suite's reader and the index's upkeep as
 * anybody's files, each question is asked of «IA» without the embedding model (words) and with it, and of Elasticsearch
 * by the question's vector alone (meaning). It writes the three rankings and prints score.php's table, which informs
 * and fails nothing.
 */
final class IaRankingTest extends IndexTestCase {
	private const RANKINGS = '/tmp/ia-search-quality.json';
	/** Under the questions an account may ask in a minute. */
	private const EACH = 25;
	/** Seconds that all the vectors may take, and that a question waits for its own at most. */
	private const VECTORS = 3600;
	private const LATE = 2;

	/** @var array<int, string> the law in each file */
	private static array $laws = [];

	public function testTheTable(): void {
		require_once __DIR__ . '/lib.php';
		$texts = [];
		foreach (\loadJson(__DIR__ . '/laws.json') as ['law' => $law, 'text' => $text]) {
			$texts[$law][] = $text;
		}
		foreach ($texts as $law => $articles) {
			$file = self::upload(self::$directora, "Clínica/$law.txt", implode("\n", $articles));
			self::occ('ia:index', (string)$file);
			self::$laws[$file] = $law;
		}
		$questions = array_column(\loadJson(__DIR__ . '/questions.json'), 'question');
		$rankings = ['words' => self::answers($questions)];

		['url' => $engine, 'model' => $model] = json_decode(self::$embeddings, true);
		self::embeddingsAt(self::$embeddings);
		$left = static fn (): int => self::elastic('POST', 'ia-passages-*/_search', ['size' => 0, 'query' => ['bool' => ['must_not' => [['term' => ['embedded' => $model]]]]]])['hits']['total']['value'];
		$all = $left();
		self::atNight(static fn () => self::until(static function () use ($left): bool {
			self::indexJob();
			return $left() === 0;
		}, 'every passage has its vector', self::VECTORS));
		$rankings['ia'] = self::answers($questions);
		foreach (\embed(rtrim($engine, '/'), $questions)[0] as $vector) {
			$rankings['meaning'][] = self::articles(array_column(self::elastic('POST', 'ia-passages-*/_search', [
				'size' => 50, '_source' => ['file', 'place'],
				'knn' => ['field' => 'vector_' . strtr($model, '.', '_'), 'query_vector' => $vector, 'k' => 50, 'num_candidates' => 100],
			])['hits']['hits'], '_source'), 'file');
		}
		file_put_contents(self::RANKINGS, json_encode($rankings + ['vectors' => "$all/$all"]));
		passthru(PHP_BINARY . ' ' . escapeshellarg(__DIR__ . '/score.php') . ' --rankings ' . self::RANKINGS);
		self::assertCount(count($questions), $rankings['ia']);
	}

	/** @return list<list<string>> the articles «IA» answers each of $questions with, the best first */
	private static function answers(array $questions): array {
		$answers = [];
		foreach ($questions as $number => $question) {
			if ($number % self::EACH === 0) {
				self::occ('group:adduser', self::$personal, $person = self::person());
			}
			// A question that waits for its vector in vain is answered by words alone.
			self::until(static function () use ($person, $question, &$found): bool {
				$asked = microtime(true);
				$found = self::ask($person, $question);
				return microtime(true) - $asked < self::LATE;
			}, 'the question has its vector in time');
			$answers[] = self::articles($found, 'fileId');
		}
		return $answers;
	}

	/** @return list<string> the articles of $passages as questions.json names them */
	private static function articles(array $passages, string $file): array {
		return array_map(static fn (array $passage): string => self::$laws[$passage[$file]] . ', ' . preg_replace('/\s*[°º]/u', '', $passage['place']), $passages);
	}
}
