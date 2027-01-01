<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Search;

use OCA\Ia\Settings\Settings;
use OCA\Ia\Unavailable;
use OCP\Http\Client\IClientService;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The passages of the suite's documents, in an index of «IA»'s own in the suite's Elasticsearch: a copy, which
 * Upkeep builds again (ADR 0008). It answers whatever matches: who may read it is Search's to check.
 *
 * What Elasticsearch says is never logged nor shown, since it can quote a passage or a question; only the call and its
 * status are. Nextcloud logs an exception's trace with its arguments: those that carry either are SensitiveParameter.
 *
 * @psalm-type Hit = array{file: int, position: int, etag: string, text: string, place: string, scanned: bool, date: string}
 */
class PassageIndex {
	private const NAME = 'ia-passages-';
	/** The shape of what is stored: an index of another number is deleted, and this one starts empty. */
	private const FORMAT = 4;
	/** Passages stored per request: a request much larger than this one could fill Elasticsearch's 512 MB. */
	private const BATCH = 500;
	/** Files named per request: Elasticsearch takes up to 65,536 ids in one. */
	public const IDS = 10_000;
	/** Seconds a call may take. */
	private const TIMEOUT = 30;
	/** Seconds a call that changes every passage of a folder may take. */
	private const LONG_TIMEOUT = 600;
	/** Files asked for at a time by held() and documents(). */
	private const PAGE = 1000;
	/** Puts params.above in place of what a passage has from params.id on. */
	private const RELOCATE = 'List above = ctx._source.above; int at = 0; while (((Number) above.get(at)).longValue() != ((Number) params.id).longValue()) { at++; } '
		. 'ctx._source.above = new ArrayList(above.subList(0, at)); ctx._source.above.addAll(params.above);';
	private const DOWN = 'La búsqueda de la suite no responde. Prueba de nuevo más tarde.';
	private const EMPTY = '«IA» todavía no ha leído los documentos. Prueba de nuevo más tarde.';

	/** Spanish words without their endings nor accents: «conservacion» and «conservación» are found as «conservar». */
	private const ANALYSIS = [
		'filter' => [
			'stop_es' => ['type' => 'stop', 'stopwords' => '_spanish_'],
			// The stemmer knows the ending «-ción» only with its accent.
			'cion' => ['type' => 'pattern_replace', 'pattern' => '([cs])ion$', 'replacement' => '$1ión'],
			'stem_es' => ['type' => 'stemmer', 'language' => 'spanish'],
		],
		'analyzer' => ['default' => ['tokenizer' => 'standard', 'filter' => ['lowercase', 'stop_es', 'cion', 'stem_es', 'asciifolding']]],
	];

	private const FIELDS = [
		'file' => ['type' => 'long'],
		'position' => ['type' => 'integer'],
		'etag' => ['type' => 'keyword', 'index' => false, 'doc_values' => false],
		'above' => ['type' => 'keyword'],
		'text' => ['type' => 'text'],
		'place' => ['type' => 'keyword', 'index' => false, 'doc_values' => false],
		'scanned' => ['type' => 'boolean', 'index' => false, 'doc_values' => false],
		'date' => ['type' => 'date'],
		'type' => ['type' => 'keyword', 'index' => false, 'doc_values' => false],
		'stored' => ['type' => 'long'],
		// The embedding model that was asked for its vector, which is in that model's own field (vectorField): not every model gives as many numbers.
		'embedded' => ['type' => 'keyword'],
		// The mark of the name its document's type was found by, for held() to tell a rename: never the name (ADR 0008).
		'named' => ['type' => 'keyword', 'index' => false, 'doc_values' => false],
	];
	/** Passages a search gives at most. */
	private const FOUND = 50;
	/** Candidates each shard compares for a search by meaning, as measured (APS-Conecta/ia#209). */
	private const CANDIDATES = 100;

	public function __construct(
		private IClientService $clients,
		private Settings $settings,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Stores the passages of a file, in place of those it had.
	 *
	 * @param list<int> $above the file's id and those of every folder above it
	 * @param string $date the document's (DocumentDate), Y-m-d
	 * @param string $type the document's (DocumentType)
	 * @param string $named the mark of its name (Indexer::mark)
	 * @param int $stored when, as a Unix time
	 * @param list<array{text: string, place: string, scanned: bool}> $passages
	 * @throws Unavailable
	 */
	public function put(int $file, string $etag, array $above, string $date, string $type, string $named, int $stored, #[\SensitiveParameter] array $passages): void {
		$this->ready();
		$this->remove($file);
		// The first passage goes last: held() tells by it that the file has them all.
		foreach (array_reverse(array_chunk($passages, self::BATCH, true)) as $batch) {
			$lines = '';
			foreach ($batch as $position => ['text' => $text, 'place' => $place, 'scanned' => $scanned]) {
				$passage = compact('file', 'position', 'etag', 'above', 'text', 'place', 'scanned', 'date', 'type', 'named', 'stored');
				$lines .= json_encode(['index' => ['_id' => "$file-$position"]]) . "\n" . json_encode($passage, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) . "\n";
			}
			if (($this->ask('POST', self::name() . '/_bulk?refresh=true', $lines)['errors'] ?? true) !== false) {
				$this->logger->warning('Elasticsearch did not store every passage of the file {file}', ['file' => $file]);
				throw new Unavailable(self::DOWN);
			}
		}
	}

	/**
	 * What the index holds, by the file's id: its version when it was read, the ids above it and the mark of its name (put).
	 * Nothing when it is missing.
	 *
	 * @param ?int $at the file, or the folder it is under; null for all
	 * @return array<int, array{string, list<int>, string}>
	 * @throws Unavailable
	 */
	public function held(?int $at = null): array {
		return array_map(static fn (array $passage): array => [$passage['etag'], $passage['above'], $passage['named']],
			$this->each($at === null ? [] : [['term' => ['above' => $at]]], ['etag', 'above', 'named']) ?? []);
	}

	/**
	 * The type and the date of each file of $ids that it holds, by the file's id.
	 *
	 * @param list<int> $ids
	 * @return array<int, array{file: int, type: string, date: string}>
	 * @throws Unavailable also when it is missing: no document was read yet
	 */
	public function documents(array $ids): array {
		$documents = [];
		foreach (array_chunk($ids, self::IDS) as $some) {
			$documents += $this->each([['terms' => ['file' => $some]]], ['type', 'date']) ?? throw new Unavailable(self::EMPTY);
		}
		return $documents;
	}

	/**
	 * The $fields of each file that $among tells, by the file's id, or null when the index is missing.
	 *
	 * @param list<array<string, mixed>> $among clauses of a query
	 * @param list<string> $fields
	 * @return ?array<int, array<string, mixed>>
	 * @throws Unavailable
	 */
	private function each(array $among, array $fields): ?array {
		$query = [
			'size' => self::PAGE,
			'query' => ['bool' => ['filter' => [['term' => ['position' => 0]], ...$among]]],
			'sort' => [['file' => 'asc']],
			'_source' => ['file', ...$fields],
		];
		$files = [];
		do {
			$answer = $this->ask('POST', self::name() . '/_search', json_encode($query, JSON_THROW_ON_ERROR));
			if ($answer === null) {
				return null;
			}
			foreach ($answer['hits']['hits'] as ['_source' => $passage, 'sort' => $last]) {
				$files[$passage['file']] = $passage;
				$query['search_after'] = $last;
			}
		} while (count($answer['hits']['hits']) === self::PAGE);
		return $files;
	}

	/**
	 * How many files it holds, without those of $except.
	 *
	 * @param list<int> $except
	 * @throws Unavailable
	 */
	public function files(array $except): int {
		$count = fn (array ...$among): int => $this->ask('POST', self::name() . '/_count', json_encode(['query' => ['bool' => ['filter' => [['term' => ['position' => 0]], ...$among]]]], JSON_THROW_ON_ERROR))['count'] ?? 0;
		return $count() - array_sum(array_map(static fn (array $ids): int => $count(['terms' => ['file' => $ids]]), array_chunk($except, self::IDS)));
	}

	/**
	 * Writes that $id, a file or folder that moved, is now under $above, on every passage it holds.
	 *
	 * @param list<int> $above its id and those of every folder above it
	 * @throws Unavailable
	 */
	public function relocate(int $id, array $above): void {
		$this->change($id, ['source' => self::RELOCATE, 'params' => ['id' => $id, 'above' => $above]]);
	}

	/**
	 * Writes the type $type of the file $file, found by another name, whose mark is $named, and has its vectors made again.
	 * Those it has find it until then.
	 *
	 * @throws Unavailable
	 */
	public function rename(int $file, string $type, string $named): void {
		$this->change($file, ['source' => "ctx._source.type = params.type; ctx._source.named = params.named; ctx._source.remove('embedded')", 'params' => compact('type', 'named')]);
	}

	/** @param array<string, mixed> $script what to do to each passage of the file or folder $id */
	private function change(int $id, array $script): void {
		$this->ask('POST', self::name() . '/_update_by_query?refresh=true&conflicts=proceed', json_encode(['query' => ['term' => ['above' => $id]], 'script' => $script], JSON_THROW_ON_ERROR), self::LONG_TIMEOUT);
	}

	/**
	 * Erases the passages of each file or folder of $ids, with all it holds.
	 *
	 * @throws Unavailable
	 */
	public function remove(int ...$ids): void {
		$this->erase(['terms' => ['above' => $ids]]);
	}

	/**
	 * Erases the passages stored before $time, a Unix time.
	 *
	 * @throws Unavailable
	 */
	public function removeBefore(int $time): void {
		$this->erase(['range' => ['stored' => ['lt' => $time]]]);
	}

	/**
	 * The passages under $roots, but those of the files $except, that share a word with $question.
	 *
	 * @param list<int> $roots the ids of the folders and files to look in
	 * @param list<int> $except
	 * @return array<string, Hit> by the passage's id, the best first
	 * @throws Unavailable
	 */
	public function byWords(#[\SensitiveParameter] string $question, array $roots, array $except): array {
		return $this->found([
			'query' => ['bool' => ['must' => ['match' => ['text' => $question]]] + self::among($roots, $except)],
			'sort' => [['_score' => 'desc'], ['file' => 'asc'], ['position' => 'asc']],
		]);
	}

	/**
	 * The passages under $roots, but those of the files $except, whose vector is near $vector, that of a question by $model.
	 *
	 * @param list<float> $vector
	 * @param list<int> $roots
	 * @param list<int> $except
	 * @return array<string, Hit&array{likeness: float}> as byWords, each with its likeness to the question, a cosine
	 * @throws Unavailable
	 */
	public function byMeaning(#[\SensitiveParameter] array $vector, string $model, array $roots, array $except): array {
		return $this->found(['knn' => [
			'field' => self::vectorField($model),
			'query_vector' => $vector,
			'k' => self::FOUND,
			'num_candidates' => self::CANDIDATES,
			'filter' => ['bool' => self::among($roots, $except)],
		]]);
	}

	/**
	 * The passages $sources, those that are still there.
	 *
	 * @param list<array{fileId: int, position: int}> $sources at most FOUND
	 * @return array<string, Hit> as byWords, in no order
	 * @throws Unavailable
	 */
	public function at(array $sources): array {
		return $this->found(['query' => ['ids' => ['values' => array_map(static fn (array $source): string => "{$source['fileId']}-{$source['position']}", $sources)]]]);
	}

	/** @return array<string, list<mixed>> the clauses of a query for what is under $roots and not of the files $except */
	private static function among(array $roots, array $except): array {
		return ['filter' => [['terms' => ['above' => $roots]]], 'must_not' => [['terms' => ['file' => $except]]]];
	}

	/**
	 * @param array<string, mixed> $query
	 * @return array<string, Hit>
	 */
	private function found(#[\SensitiveParameter] array $query): array {
		$found = [];
		foreach ($this->hits($query + ['size' => self::FOUND, '_source' => ['file', 'position', 'etag', 'text', 'place', 'scanned', 'date']]) as ['_id' => $id, '_score' => $score, '_source' => $passage]) {
			// Elasticsearch's score of a vector is (1 + its cosine) / 2.
			$found[$id] = $passage + (isset($query['knn']) ? ['likeness' => 2 * $score - 1] : []);
		}
		return $found;
	}

	/**
	 * The next passage whose vector $model was not asked for, or null when there is none or, given $most, when more than those are left.
	 *
	 * @return ?array{_id: string, _source: array<string, mixed>, _seq_no: int, _primary_term: int}
	 * @throws Unavailable
	 */
	public function unembedded(string $model, ?int $most): ?array {
		$left = $this->ask('POST', self::name() . '/_search', json_encode([
			'size' => 1,
			'query' => ['bool' => self::lacking($model)],
			'sort' => [['file' => 'asc'], ['position' => 'asc']],
			'_source' => array_keys(self::FIELDS),
			'seq_no_primary_term' => true,
		], JSON_THROW_ON_ERROR))['hits'] ?? null;
		return $left === null || ($most !== null && $left['total']['value'] > $most) ? null : $left['hits'][0] ?? null;
	}

	/**
	 * How many passages there are whose vector $model was not asked for.
	 *
	 * @throws Unavailable
	 */
	public function countUnembedded(string $model): int {
		return $this->ask('POST', self::name() . '/_count', json_encode(['query' => ['bool' => self::lacking($model)]], JSON_THROW_ON_ERROR))['count'] ?? 0;
	}

	/**
	 * The files under $roots with any of those passages, each with its version when it was read; asked for as they are taken.
	 *
	 * @param list<int> $roots the ids of the folders and files to look in
	 * @return iterable<array{file: int, etag: string}>
	 * @throws Unavailable
	 */
	public function unembeddedFiles(string $model, array $roots): iterable {
		$query = [
			'size' => self::PAGE,
			'query' => ['bool' => ['filter' => [['terms' => ['above' => $roots]]]] + self::lacking($model)],
			'collapse' => ['field' => 'file'],
			'sort' => [['file' => 'asc']],
			'_source' => ['file', 'etag'],
		];
		do {
			$hits = $this->ask('POST', self::name() . '/_search', json_encode($query, JSON_THROW_ON_ERROR))['hits']['hits'] ?? [];
			foreach ($hits as ['_source' => $passage, 'sort' => $last]) {
				yield $passage;
				$query['search_after'] = $last;
			}
		} while (count($hits) === self::PAGE);
	}

	/** @return array<string, list<mixed>> the clauses of a query for the passages whose vector $model was not asked for */
	private static function lacking(string $model): array {
		return ['must_not' => [['term' => ['embedded' => $model]]]];
	}

	/**
	 * Keeps that $model was asked for the vector of $passage, as unembedded() gave it, and $vector, null when it makes none.
	 * The vectors of another model or name go.
	 *
	 * @param ?list<float> $vector
	 * @throws Unavailable also when the passage was erased or stored again meanwhile
	 */
	public function embed(#[\SensitiveParameter] array $passage, string $model, #[\SensitiveParameter] ?array $vector): void {
		$field = self::vectorField($model);
		if ($vector !== null) {
			// Nothing to do when the index has the field already.
			$this->ask('PUT', self::name() . '/_mapping', json_encode(['properties' => [$field => ['type' => 'dense_vector', 'dims' => count($vector), 'similarity' => 'cosine']]], JSON_THROW_ON_ERROR));
		}
		$this->ask('PUT', self::name() . "/_doc/{$passage['_id']}?refresh=true&if_seq_no={$passage['_seq_no']}&if_primary_term={$passage['_primary_term']}",
			json_encode(['embedded' => $model] + ($vector === null ? [] : [$field => $vector]) + $passage['_source'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
	}

	private static function vectorField(string $model): string {
		// A dot would make an object of it.
		return 'vector_' . strtr($model, '.', '_');
	}

	/**
	 * The passages of the file $file from $first to $last, in its order.
	 *
	 * @return list<Hit>
	 * @throws Unavailable
	 */
	public function between(int $file, int $first, int $last): array {
		return array_column($this->hits([
			'size' => $last - $first + 1,
			'query' => ['bool' => ['filter' => [['term' => ['file' => $file]], ['range' => ['position' => ['gte' => $first, 'lte' => $last]]]]]],
			'sort' => [['position' => 'asc']],
		]), '_source');
	}

	/**
	 * @param array<string, mixed> $query
	 * @return list<array{_id: string, _score: ?float, _source: Hit}>
	 * @throws Unavailable
	 */
	private function hits(#[\SensitiveParameter] array $query): array {
		return ($this->ask('POST', self::name() . '/_search', json_encode($query, JSON_THROW_ON_ERROR)) ?? throw new Unavailable(self::EMPTY))['hits']['hits'];
	}

	/**
	 * Makes the index when it is missing, and deletes those of another format.
	 *
	 * @throws Unavailable
	 */
	public function ready(): void {
		if ($this->ask('GET', self::name()) !== null) {
			return;
		}
		foreach (array_keys($this->ask('GET', self::NAME . '*') ?? []) as $old) {
			$this->ask('DELETE', $old);
		}
		$this->ask('PUT', self::name(), json_encode([
			'settings' => ['number_of_shards' => 1, 'number_of_replicas' => 0, 'analysis' => self::ANALYSIS],
			'mappings' => ['dynamic' => 'strict', 'properties' => self::FIELDS],
		], JSON_THROW_ON_ERROR));
	}

	/** @param array<string, mixed> $query */
	private function erase(array $query): void {
		// No index, nothing to erase.
		$this->ask('POST', self::name() . '/_delete_by_query?refresh=true&conflicts=proceed', json_encode(['query' => $query], JSON_THROW_ON_ERROR), self::LONG_TIMEOUT);
	}

	/** Its name, which carries the number of its format. */
	public static function name(): string {
		return self::NAME . self::FORMAT;
	}

	/**
	 * @return ?array<mixed> what Elasticsearch answers, or null when there is no such index
	 * @throws Unavailable when it answers anything else, or nothing
	 */
	private function ask(string $method, string $path, #[\SensitiveParameter] string $body = '', int $timeout = self::TIMEOUT): ?array {
		$address = parse_url($this->settings->elasticHost()) ?: [];
		try {
			// The password goes apart from the address, which an error could quote.
			$answer = $this->clients->newClient()->request($method, ($address['scheme'] ?? 'http') . '://' . ($address['host'] ?? '') . ':' . ($address['port'] ?? 9200) . "/$path", [
				'auth' => [rawurldecode($address['user'] ?? ''), rawurldecode($address['pass'] ?? '')],
				'headers' => ['Content-Type' => 'application/json'],
				'body' => $body,
				'timeout' => $timeout,
				'http_errors' => false,
				'nextcloud' => ['allow_local_address' => true],
			]);
			$status = $answer->getStatusCode();
			if ($status === 200) {
				return json_decode((string)$answer->getBody(), true, flags: JSON_THROW_ON_ERROR);
			}
		} catch (Throwable $e) {
			$status = $e::class;
		}
		if ($status === 404) {
			return null;
		}
		$this->logger->warning('Elasticsearch did not answer {method} {path}: {status}', ['method' => $method, 'path' => $path, 'status' => $status]);
		throw new Unavailable(self::DOWN);
	}
}
