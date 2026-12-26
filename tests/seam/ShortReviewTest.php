<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Tests\Seam;

use OCA\Ia\Action\Actions;

/**
 * A manual Review of a short document (APS-Conecta/ia#2), as its requester and as someone else
 * see it. One Review, asked for once, carries the class: the Model's wording varies, so only
 * what doesn't depend on it is asserted.
 */
final class ShortReviewTest extends SeamTestCase {
	/** Seconds one Review of a short document may take on a CPU runner. */
	private const WAIT = 900;
	private const NAME = 'curacion-corto.txt';
	private const KINDS = ['error', 'missing', 'unclear'];

	private static string $owner;
	private static string $text;
	private static string $sentinel;
	/** @var array{fileId: int, etag: string} */
	private static array $before;
	/** @var array{status: int, data: mixed} */
	private static array $created;
	/** @var array<string, mixed> */
	private static array $review;

	public static function setUpBeforeClass(): void {
		self::$owner = self::person();
		self::$sentinel = 'IA-SENTINEL-' . bin2hex(random_bytes(6));
		self::$text = (string)file_get_contents(__DIR__ . '/fixtures/' . self::NAME) . "\nCódigo de control del documento: " . self::$sentinel . "\n";
		self::upload(self::$owner, self::NAME, self::$text);
		self::$before = self::file(self::$owner, self::NAME);
		self::$created = self::ocs(self::$owner, 'POST', '/apps/ia/api/v1/reviews', ['fileId' => self::$before['fileId']]);
		self::$review = self::$created['status'] === 201
			? self::waitFor(self::$owner, self::$created['data']['review']['id'], ['done', 'failed'], self::WAIT)
			: [];
	}

	public function testAShortDocumentIsReviewedNow(): void {
		self::assertSame(201, self::$created['status']);
		self::assertSame('now', self::$created['data']['start']);
		self::assertSame(self::$before['fileId'], self::$created['data']['review']['fileId']);
		self::assertSame(self::$before['etag'], self::$created['data']['review']['etag']);
		self::assertContains(self::$created['data']['review']['state'], ['working', 'done']);
	}

	public function testTheReportListsFindingsWhoseQuotesAreInTheDocument(): void {
		self::assertSame('done', self::$review['state'], 'the Review failed: ' . (self::$review['error'] ?? ''));
		// The pinned Model sometimes answers the contradiction fixture with findings whose CITA
		// values are its own words, which the report drops by its rule (#86): a done report may
		// hold no finding, so only what the app guarantees of the findings it keeps is asserted.
		foreach (self::$review['findings'] as $finding) {
			self::assertContains($finding['kind'], self::KINDS);
			self::assertNotSame('', trim($finding['where']));
			self::assertNotSame('', trim($finding['text']));
			self::assertNotSame('', trim($finding['fix']));
			if ($finding['kind'] !== 'missing') {
				self::assertIsString($finding['quote'], 'an Error or a Poco claro cites the document');
			}
			if ($finding['quote'] !== null) {
				self::assertStringContainsString($finding['quote'], self::$text, 'a finding quotes what the document does not say');
			}
		}
	}

	public function testTheDocumentIsNeverChanged(): void {
		self::assertSame(self::$before['etag'], self::file(self::$owner, self::NAME)['etag']);
	}

	public function testRevisionesListsTheReviewAsReady(): void {
		$listed = self::ocs(self::$owner, 'GET', '/apps/ia/api/v1/reviews');
		self::assertSame(200, $listed['status']);
		$mine = array_values(array_filter($listed['data']['reviews'], static fn (array $item): bool => $item['id'] === self::$review['id']));
		self::assertCount(1, $mine);
		self::assertSame(self::NAME, $mine[0]['name']);
		self::assertSame('done', $mine[0]['state']);
	}

	public function testTheRequesterIsToldTheReviewIsReady(): void {
		$answer = self::ocs(self::$owner, 'GET', '/apps/notifications/api/v2/notifications');
		self::assertSame(200, $answer['status']);
		$ready = array_filter($answer['data'], static fn (array $notification): bool => $notification['app'] === 'ia'
			&& $notification['object_id'] === (string)self::$review['id'] && str_starts_with($notification['subject'], 'Revisión lista'));
		self::assertCount(1, $ready);
	}

	public function testTaskProcessingKeepsNoTaskOfTheApp(): void {
		self::assertSame([], self::tasks());
	}

	public function testNoLogHoldsTheDocumentOrTheModelsAnswer(): void {
		self::assertSame([], self::logsHolding(self::$sentinel), 'the document text reached a log');
		foreach (self::$review['findings'] as $finding) {
			self::assertSame([], self::logsHolding($finding['text']), "the Model's answer reached a log");
		}
	}

	public function testSomeoneElseGetsNotFoundEvenOnceTheDocumentIsSharedWithThem(): void {
		$other = self::person();
		self::assertSame(404, self::ocs($other, 'POST', '/apps/ia/api/v1/reviews', ['fileId' => self::$before['fileId']])['status']);
		self::assertNotTheirs($other);

		// Shared read-only, the document opens for them, and the manual report stays its requester's alone.
		self::shareWithPerson(self::$owner, '/' . self::NAME, $other);
		self::assertSame(self::$before['fileId'], self::file($other, self::NAME)['fileId']);
		self::assertNotTheirs($other);
	}

	public function testAReviewReadAsItFinishesOrStartsOverNeverSaysDoneWithoutItsFindings(): void {
		$path = '/apps/ia/api/v1/reviews/' . self::$review['id'];
		$read = static fn (array $data): array => [$data['review']['state'], $data['review']['findings']];
		self::assertSame(['done', []], $read(self::readAsItFinishes(self::$owner, self::$review['id'], $path)));

		// «Revisar de nuevo» empties the report before it stores the Run.
		self::sql('UPDATE *PREFIX*ia_reports SET findings = NULL WHERE id = ' . (int)self::$review['id']);
		self::assertSame(['waiting', null], $read(self::ocs(self::$owner, 'GET', $path)['data']));
	}

	public function testReviewAgainReviewsTheCurrentVersion(): void {
		$text = str_replace('cada 3 a 5 días', 'cada 2 a 3 días', self::$text);
		self::upload(self::$owner, self::NAME, $text);
		$now = self::file(self::$owner, self::NAME);
		self::assertNotSame(self::$before['etag'], $now['etag']);

		$again = self::ocs(self::$owner, 'POST', '/apps/ia/api/v1/reviews/' . self::$review['id'] . '/again');
		self::assertSame(200, $again['status']);
		self::assertSame('now', $again['data']['start']);
		$review = self::waitFor(self::$owner, self::$review['id'], ['done', 'failed'], self::WAIT);

		self::assertSame('done', $review['state'], 'the Review failed: ' . ($review['error'] ?? ''));
		self::assertSame($now['etag'], $review['etag']);
		foreach ($review['findings'] as $finding) {
			if ($finding['quote'] !== null) {
				self::assertStringContainsString($finding['quote'], $text);
			}
		}
		self::assertSame([], self::tasks());
	}

	public function testInstructionsAreStoredPromptedAndKeptByReviewAgain(): void {
		$person = self::person();
		self::upload($person, self::NAME, self::$text);
		$fileId = self::file($person, self::NAME)['fileId'];

		$tooLong = self::ocs($person, 'POST', '/apps/ia/api/v1/reviews', ['fileId' => $fileId, 'instructions' => str_repeat('a', Actions::MAX_INSTRUCTIONS + 1)]);
		self::assertSame(422, $tooLong['status']);
		self::assertNotSame('', trim($tooLong['data']['message']));
		self::assertSame([], self::ocs($person, 'GET', '/apps/ia/api/v1/reviews')['data']['reviews'], 'a refused request leaves no Review');

		// Exactly the limit is accepted.
		$instructions = 'IA-INSTRUCCIONES-' . bin2hex(random_bytes(6));
		// Words, not one repeated letter: the Model answers a plain request, as a person writes it.
		$instructions .= substr(str_repeat(' vigencia', 120), 0, Actions::MAX_INSTRUCTIONS - strlen($instructions));
		$created = self::ocs($person, 'POST', '/apps/ia/api/v1/reviews', ['fileId' => $fileId, 'instructions' => $instructions]);
		self::assertSame(201, $created['status']);
		self::assertSame($instructions, $created['data']['review']['instructions']);
		$id = $created['data']['review']['id'];
		self::assertTrue(self::promptCarries($instructions), 'the first step asks the Model with the instructions');

		$review = self::waitFor($person, $id, ['done', 'failed'], self::WAIT);
		self::assertSame($instructions, $review['instructions']);
		$listed = array_values(array_filter(self::ocs($person, 'GET', '/apps/ia/api/v1/reviews')['data']['reviews'], static fn (array $item): bool => $item['id'] === $id));
		self::assertSame($instructions, $listed[0]['instructions']);

		self::assertSame(200, self::ocs($person, 'POST', '/apps/ia/api/v1/reviews/' . $id . '/again')['status']);
		self::assertTrue(self::promptCarries($instructions), 'Revisar de nuevo asks the Model with the same instructions');
		self::assertSame($instructions, self::waitFor($person, $id, ['done', 'failed'], self::WAIT)['instructions']);
		self::assertSame([], self::tasks());
	}

	public function testANewRequestWithOtherInstructionsRestartsTheReview(): void {
		$person = self::person();
		self::upload($person, self::NAME, self::$text);
		$fileId = self::file($person, self::NAME)['fileId'];
		$tag = 'IA-INSTRUCCIONES-' . bin2hex(random_bytes(6));
		$ask = static fn (string $instructions): array => self::ocs($person, 'POST', '/apps/ia/api/v1/reviews', ['fileId' => $fileId, 'instructions' => $instructions]);

		$first = $ask($tag . '-A');
		self::assertSame(201, $first['status']);
		$id = $first['data']['review']['id'];
		self::assertSame('done', self::waitFor($person, $id, ['done', 'failed'], self::WAIT)['state']);

		// The same instructions return the same Review, finished.
		$same = $ask($tag . '-A');
		self::assertSame($id, $same['data']['review']['id']);
		self::assertSame('done', $same['data']['review']['state']);

		// Other instructions restart it on the new ones.
		$other = $ask($tag . '-B');
		self::assertSame($id, $other['data']['review']['id']);
		self::assertNotSame('done', $other['data']['review']['state']);
		self::assertSame($tag . '-B', $other['data']['review']['instructions']);
		self::assertTrue(self::promptCarries($tag . '-B'), 'the restarted Review asks the Model with the new instructions');

		// Marks in them are kept as typed, and out of the prompt.
		self::assertSame(self::MARKED, $ask(self::MARKED)['data']['review']['instructions']);
		self::assertQuotesMarked(self::lastPrompt());

		// Still under way, other instructions again: one Review, on the last ones; of marks alone, they ask nothing.
		$last = $ask('<<<');
		self::assertSame($id, $last['data']['review']['id']);
		self::assertStringNotContainsString('Además, se pide', self::lastPrompt());
		$review = self::waitFor($person, $id, ['done', 'failed'], self::WAIT);
		self::assertSame('<<<', $review['instructions']);
		self::assertCount(1, self::ocs($person, 'GET', '/apps/ia/api/v1/reviews')['data']['reviews']);
	}

	public function testTheReportIsGoneOnceTheRequesterCannotOpenTheDocument(): void {
		self::remove(self::$owner, self::NAME);
		self::assertSame(404, self::ocs(self::$owner, 'GET', '/apps/ia/api/v1/reviews/' . self::$review['id'])['status']);
		self::assertSame([], self::ocs(self::$owner, 'GET', '/apps/ia/api/v1/reviews')['data']['reviews']);
	}

	/** Whether a task of the app holds $instructions in its input: the prompt the Model is asked, put there when the step starts. */
	private static function promptCarries(string $instructions): bool {
		return str_contains((string)json_encode(self::tasks(), JSON_UNESCAPED_UNICODE), $instructions);
	}

	/** The prompt of the newest task of the app. */
	private static function lastPrompt(): string {
		$inputs = array_column(self::tasks(), 'input', 'id');
		self::assertNotSame([], $inputs, 'the step\'s task waits for the Model');
		return $inputs[max(array_keys($inputs))]['input'];
	}

	/** $person gets 404 on the manual report and on «Revisar de nuevo», and does not find it in «Revisiones». */
	private static function assertNotTheirs(string $person): void {
		self::assertSame(404, self::ocs($person, 'GET', '/apps/ia/api/v1/reviews/' . self::$review['id'])['status']);
		self::assertSame(404, self::ocs($person, 'POST', '/apps/ia/api/v1/reviews/' . self::$review['id'] . '/again')['status']);
		self::assertSame([], self::ocs($person, 'GET', '/apps/ia/api/v1/reviews')['data']['reviews']);
	}
}
