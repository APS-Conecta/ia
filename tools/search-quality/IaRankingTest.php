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
 * and fails nothing. Then the made-up documents (APS-Conecta/ia#316): the index's upkeep stores the passages of
 * documents.json as they are, which a stand-in for the reader gives it, and rank.php asks «IA»'s classes for more
 * passages than «IA» answers with. On both, rank.php also asks the questions that no made-up document answers (APS-Conecta/ia#317).
 */
final class IaRankingTest extends IndexTestCase {
	private const RANKINGS = '/tmp/ia-search-quality.json';
	private const DOCUMENTS_RANKINGS = '/tmp/ia-search-quality-documents.json';
	/** Under the questions an account may ask in a minute. */
	private const EACH = 25;
	/** Seconds that all the vectors may take, and that a question waits for its own at most. */
	private const VECTORS = 3600;
	private const LATE = 10;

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

		$rankings['vectors'] = self::vectors();
		['url' => $engine, 'model' => $model] = json_decode(self::$embeddings, true);
		$rankings['ia'] = self::answers($questions);
		foreach (\embed(rtrim($engine, '/'), $questions)[0] as $vector) {
			$rankings['meaning'][] = self::articles(array_column(self::elastic('POST', 'ia-passages-*/_search', [
				'size' => 50, '_source' => ['file', 'place'],
				'knn' => ['field' => self::vectorField($model), 'query_vector' => $vector, 'k' => 50, 'num_candidates' => 100],
			])['hits']['hits'], '_source'), 'file');
		}
		self::table($rankings + ['unanswered' => self::ranked('unanswered-questions.json')], self::RANKINGS, 'questions.json');
		self::assertCount(count($questions), $rankings['ia']);
	}

	public function testTheTableOfTheDocuments(): void {
		require_once __DIR__ . '/lib.php';
		$passages = \loadJson(__DIR__ . '/documents.json');
		self::assertSame([], \wrong(\loadJson(__DIR__ . '/documents-questions.json'), $passages));
		// Words weigh by how rare they are in the whole index, so the laws go first.
		foreach (self::$laws as $law) {
			self::remove(self::$directora, "Clínica/$law.txt");
		}
		self::emptied();
		$documents = [];
		foreach ($passages as $passage) {
			$documents[$passage['document']][] = $passage;
		}
		$ids = [];
		self::withReader(static function (callable $read) use ($documents, &$ids): void {
			foreach ($documents as $document => $passages) {
				$file = self::upload(self::$directora, "Clínica/$document.txt", implode("\n", array_column($passages, 'text')), strtotime($passages[0]['date'] . ' 12:00 UTC'));
				$said = $read($file, ['scanned' => false, 'passages' => array_map(static fn (array $passage): array => ['text' => $passage['text'], 'place' => $passage['place']], $passages)]);
				self::assertSame('Pasajes en el índice: ' . count($passages) . '.', trim($said), $document);
				foreach ($passages as $position => $passage) {
					$ids["$file-$position"] = $passage['id'];
				}
			}
		});
		$vectors = self::vectors();
		self::assertSame(count($passages) . '/' . count($passages), $vectors, 'the index holds the documents alone');

		$found = self::ranked('documents-questions.json');
		$named = static fn (array $ranking): array => array_map(static fn (array $found): array => array_map(static fn (string $id): string => $ids[$id], $found), $ranking);
		self::table([
			'words' => $named($found['words']),
			'meaning' => $named($found['meaning']),
			'vectors' => $vectors,
			'unanswered' => self::ranked('unanswered-questions.json'),
		], self::DOCUMENTS_RANKINGS, 'documents-questions.json');
	}

	/** @return array{words: list<list<string>>, meaning: list<list<string>>, likeness: list<list<float>>} what rank.php prints for $questions */
	private static function ranked(string $questions): array {
		exec(implode(' ', array_map(escapeshellarg(...), [PHP_BINARY, __DIR__ . '/rank.php', self::$directora, __DIR__ . "/$questions"])), $said, $code);
		self::assertSame(0, $code, 'rank.php');
		return json_decode(implode("\n", $said), true);
	}

	/** Turns the embedding model on and has the index's upkeep make every vector; how many of the passages have theirs. */
	private static function vectors(): string {
		self::embeddingsAt(self::$embeddings);
		$model = json_decode(self::$embeddings, true)['model'];
		$left = static fn (): int => self::elastic('POST', 'ia-passages-*/_search', ['size' => 0, 'query' => ['bool' => ['must_not' => [['term' => ['embedded' => $model]]]]]])['hits']['total']['value'];
		$all = $left();
		self::atNight(static fn () => self::until(static function () use ($left): bool {
			self::indexJob();
			return $left() === 0;
		}, 'every passage has its vector', self::VECTORS));
		return "$all/$all";
	}

	/** Writes $rankings to $file and prints score.php's table of them for the questions of $questions. */
	private static function table(array $rankings, string $file, string $questions): void {
		file_put_contents($file, json_encode($rankings));
		passthru(PHP_BINARY . ' ' . escapeshellarg(__DIR__ . '/score.php') . ' --questions ' . escapeshellarg(__DIR__ . "/$questions") . " --rankings $file", $code);
		self::assertSame(0, $code, "score.php printed no table for $questions");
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
