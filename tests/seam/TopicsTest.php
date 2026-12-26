<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Tests\Seam;

/**
 * «Tus preguntas» (APS-Conecta/ia#216): a person's Topics, which they alone list, open, erase and bring back, and which
 * are deleted with their Runs a minute after they are erased, 90 days after their last Question, and with the account.
 * What the Model says comes from its stand-in (IndexTestCase).
 */
final class TopicsTest extends IndexTestCase {
	private const DAY = 24 * 60 * 60;
	private const ERASED = ['status' => 200, 'data' => ['erased' => []]];

	protected function setUp(): void {
		parent::setUp();
		self::says("Quince años [1].\nFIN");
	}

	public function testATopicGoes90DaysAfterItsLastQuestionWithItsRuns(): void {
		self::indexed(self::$medico, 'propia.txt', self::LAW);
		[$kept, $old, $renewed] = array_map(static fn (): int => self::done(self::$medico, self::QUESTION), range(1, 3));
		// Asked two days before: the clock of a request can't be moved.
		self::sql('UPDATE *PREFIX*ia_questions SET asked_at = asked_at - ' . 2 * self::DAY . " WHERE id IN ($old, $renewed)");
		$followUp = self::done(self::$medico, self::FOLLOW_UP, $renewed);
		self::assertSame([$renewed, $kept, $old], self::listed(self::$medico), 'the last asked first');
		self::assertSame([4, 4], self::held($kept, $old, $renewed, $followUp));

		self::retention(89);
		self::assertSame([$renewed, $kept], self::listed(self::$medico), 'the one of 91 days goes, and a new question starts them again');
		self::assertSame([0, 0], self::held($old));
		self::assertSame([[$renewed, 'done'], [$followUp, 'done']], self::states(self::$medico, $renewed), 'whole, its first question of 91 days too');

		self::retention(91);
		self::assertSame([], self::listed(self::$medico));
		self::assertSame([0, 0], self::held($kept, $renewed, $followUp));
	}

	public function testAnErasedTopicIsGoneAtOnceAndComesBackWhole(): void {
		self::indexed(self::$medico, 'propia.txt', self::LAW);
		$topic = self::done(self::$medico, self::QUESTION);
		$followUp = self::done(self::$medico, self::FOLLOW_UP, $topic);
		$other = self::asked(self::$medico, 'xilófono')['id'];
		$list = self::ocs(self::$medico, 'GET', self::TOPICS);
		self::assertSame(['id' => $topic, 'question' => self::QUESTION, 'followUps' => 1], array_diff_key($list['data']['topics'][1], ['askedAt' => 0]));
		self::assertEqualsWithDelta(time(), $list['data']['topics'][1]['askedAt'], self::SOON);
		self::assertSame(0, $list['data']['topics'][0]['followUps']);
		$whole = self::ocs(self::$medico, 'GET', self::TOPICS . "/$topic");
		self::assertSame([self::opened(self::$medico, $topic), self::opened(self::$medico, $followUp)], $whole['data']['questions']);

		self::assertSame(['status' => 200, 'data' => ['erased' => [$topic]]], self::ocs(self::$medico, 'DELETE', self::TOPICS . "/$topic"));
		self::assertSame([$other], self::listed(self::$medico));
		foreach (['the topic' => ['GET', self::TOPICS . "/$topic"], 'its first question' => ['GET', self::QUESTIONS . $topic], 'one that follows it' => ['GET', self::QUESTIONS . $followUp], 'erasing it again' => ['DELETE', self::TOPICS . "/$topic"]] as $what => [$method, $path]) {
			self::assertSame(self::NOT_FOUND, self::ocs(self::$medico, $method, $path), $what);
		}
		self::assertSame(self::NOT_FOUND, self::ocs(self::$medico, 'POST', self::SEARCH, ['question' => self::FOLLOW_UP, 'topic' => $topic]));

		// The engine's turn leaves it while it can still come back.
		self::tick();
		self::assertSame(200, self::restore(self::$medico, $topic)['status']);
		self::assertSame([$list, $whole], [self::ocs(self::$medico, 'GET', self::TOPICS), self::ocs(self::$medico, 'GET', self::TOPICS . "/$topic")]);
	}

	public function testAMinuteAfterItIsErasedNothingIsLeftOfATopic(): void {
		self::indexed(self::$medico, 'propia.txt', self::LAW);
		$secret = 'reservada' . bin2hex(random_bytes(4));
		$topic = self::done(self::$medico, self::QUESTION . " $secret");
		$other = self::done(self::$medico, self::QUESTION);
		$held = self::modelHeld();
		$followUp = self::asked(self::$medico, self::FOLLOW_UP, $topic)['id'];
		self::until(static fn (): bool => self::opened(self::$medico, $followUp)['answer']['state'] === 'working', 'the Model writes one');
		self::assertEqualsCanonicalizing(['ia_questions', 'taskprocessing_tasks'], self::tablesHolding($secret));

		self::ocs(self::$medico, 'DELETE', self::TOPICS . "/$topic");
		self::sql("UPDATE *PREFIX*ia_questions SET erased_at = erased_at - 61 WHERE id = $topic");
		self::assertSame(self::NOT_FOUND, self::restore(self::$medico, $topic), 'the moment to bring it back is over');
		self::tick();
		self::assertSame([0, 0], self::held($topic, $followUp));
		self::assertSame([[], []], [self::tablesHolding($secret), self::tasks()], 'nor the task that carried it to the Model');
		fclose($held);
		self::assertSame([$other], self::listed(self::$medico));
		self::assertSame([1, 1], self::held($other));
	}

	public function testBorrarTodasErasesThemAllAndBringsBackOnlyThose(): void {
		[$first, $second, $third] = array_map(static fn (string $question): int => self::asked(self::$medico, $question)['id'], ['xilófono', 'marimba', 'celesta']);
		self::ocs(self::$medico, 'DELETE', self::TOPICS . "/$second");
		$erased = self::ocs(self::$medico, 'DELETE', self::TOPICS);
		self::assertSame([200, [$third, $first]], [$erased['status'], $erased['data']['erased']]);
		self::assertSame([], self::listed(self::$medico));
		self::assertSame(self::ERASED, self::ocs(self::$medico, 'DELETE', self::TOPICS), 'there are none left');
		self::assertSame(200, self::restore(self::$medico, ...$erased['data']['erased'])['status']);
		self::assertSame([$third, $first], self::listed(self::$medico), 'the one erased before stays erased');
	}

	public function testNobodyElseListsOpensErasesOrBringsBackATopic(): void {
		[$topic, $erased] = [self::asked(self::$medico, 'xilófono')['id'], self::asked(self::$medico, 'marimba')['id']];
		$followUp = self::asked(self::$medico, 'celesta', $topic)['id'];
		self::ocs(self::$medico, 'DELETE', self::TOPICS . "/$erased");
		foreach (['a colleague' => self::$directora, 'an administrator' => self::admin()] as $who => $person) {
			self::assertSame([], self::listed($person), $who);
			self::assertSame(self::NOT_FOUND, self::ocs($person, 'GET', self::TOPICS . "/$topic"), $who);
			self::assertSame(self::NOT_FOUND, self::ocs($person, 'DELETE', self::TOPICS . "/$topic"), $who);
			self::assertSame(self::ERASED, self::ocs($person, 'DELETE', self::TOPICS), $who);
			self::assertSame(self::NOT_FOUND, self::restore($person, $erased), $who);
		}
		foreach (['GET', 'DELETE'] as $method) {
			self::assertSame(self::NOT_FOUND, self::ocs(self::$medico, $method, self::TOPICS . "/$followUp"), 'one that follows another opens no topic');
			self::assertSame(401, self::ocs(null, $method, self::TOPICS)['status']);
		}
		self::assertSame([$topic], self::listed(self::$medico), 'as its person left them');
		self::assertSame([[$topic, 'none'], [$followUp, 'none']], self::states(self::$medico, $topic));
	}

	public function testADeletedAccountLeavesNoQuestion(): void {
		self::indexed(self::$medico, 'propia.txt', self::LAW);
		self::indexed(self::$directora, 'propia.txt', self::LAW);
		$secret = 'reservada' . bin2hex(random_bytes(4));
		$hers = self::done(self::$directora, self::QUESTION);
		$topic = self::done(self::$medico, self::QUESTION . " $secret");
		$erased = self::done(self::$medico, self::QUESTION . " $secret");
		self::ocs(self::$medico, 'DELETE', self::TOPICS . "/$erased");
		$held = self::modelHeld();
		$followUp = self::asked(self::$medico, self::FOLLOW_UP, $topic)['id'];
		self::assertSame([3, 3], self::held($topic, $erased, $followUp));

		self::deleteAccount(self::$medico);
		self::assertSame([0, 0], self::held($topic, $erased, $followUp));
		self::assertSame([], self::rows('ia_questions', "user_id = '" . self::$medico . "'"));
		self::assertSame([[], []], [self::tablesHolding($secret), self::tasks()]);
		fclose($held);
		self::assertSame([[$hers, 'done']], self::states(self::$directora, $hers), "another person's stays");
	}

	public function testAFollowUpOfATopicErasedWhileItIsSearchedIsNotKept(): void {
		$topic = self::asked(self::$medico, 'xilófono')['id'];
		$answer = self::changedMeanwhile('ia_questions', 'SHARE ROW EXCLUSIVE', ["DELETE FROM *PREFIX*ia_questions WHERE id = $topic"],
			self::$medico, 'POST', self::SEARCH, ['question' => 'marimba', 'topic' => $topic]);
		self::assertSame(self::NOT_FOUND, $answer);
		self::assertSame([], self::rows('ia_questions', "user_id = '" . self::$medico . "'"));
	}

	/** Keeps the Model's answers back until what it gives is closed. @return resource */
	private static function modelHeld() {
		$held = fopen(self::$modelDir . '/lock', 'c');
		flock($held, LOCK_EX);
		return $held;
	}

	/** The id of $person's Question $question, asked as asked() does, once its Answer is written. */
	private static function done(string $person, string $question, ?int $topic = null): int {
		$id = self::asked($person, $question, $topic)['id'];
		self::assertSame('done', self::answered($person, $id)['answer']['state']);
		return $id;
	}

	/** @return list<int> $person's Topics, in the list's order */
	private static function listed(string $person): array {
		$list = self::ocs($person, 'GET', self::TOPICS);
		self::assertSame(200, $list['status'], json_encode($list['data']));
		return array_column($list['data']['topics'], 'id');
	}

	/** @return list<array{int, string}> the Questions of $person's Topic $topic as opening it answers them, each with its Answer's state */
	private static function states(string $person, int $topic): array {
		$opened = self::ocs($person, 'GET', self::TOPICS . "/$topic");
		self::assertSame(200, $opened['status'], json_encode($opened['data']));
		return array_map(static fn (array $question): array => [$question['id'], $question['answer']['state']], $opened['data']['questions']);
	}

	/** @return array{status: int, data: mixed} */
	private static function restore(string $person, int ...$topics): array {
		return self::ocs($person, 'POST', self::TOPICS . '/restore', ['topics' => $topics]);
	}

	/** @return array{int, int} how many of the Questions $ids the database holds, and how many of their Runs */
	private static function held(int ...$ids): array {
		return [count(self::rows('ia_questions', 'id IN (' . implode(', ', $ids) . ')')), count(self::rows('ia_runs', "kind = 'answer' AND target IN ('" . implode("', '", $ids) . "')"))];
	}
}
