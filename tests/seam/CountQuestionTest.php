<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Tests\Seam;

/**
 * A Count question (APS-Conecta/ia#325, ADR 0008): it is counted in its person's Document list each time it is opened, and
 * neither searched nor written. That its number is the list's, for each person, is DocumentListTest's; the ways to ask it,
 * tests/unit/CountQuestionTest's.
 */
final class CountQuestionTest extends IndexTestCase {
	private const FARMACIA = 'Unidades/Farmacia';
	private const ACTAS = '¿Cuántas actas hay de 2026?';
	private const OF_FARMACIA = '¿Cuántas actas hay de Farmacia?';
	/** What the team folders hold in each test, and the text of each. */
	private const DOCUMENTS = [
		'Clínica/Acta de marzo.txt' => 'Fecha: 12-03-2026',
		'Clínica/Acta de mayo.txt' => 'Fecha: 08-05-2026',
		'Clínica/Protocolo de caídas.txt' => 'Fecha: 03-06-2026',
		self::FARMACIA . '/Acta de bodega.txt' => 'Fecha: 09-02-2026',
		self::FARMACIA . '/Acta de 2025.txt' => 'Fecha: 12-11-2025',
		'Dirección/Acta reservada.txt' => 'Fecha: 01-12-2026',
	];
	/** One that a test adds. */
	private const ANOTHER = self::FARMACIA . '/Acta de julio.txt';
	/** Seconds in which the web server's app config shows a change. */
	private const SHOWS = 20;

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		self::teamFolder(self::FARMACIA, self::$personal);
	}

	protected function setUp(): void {
		parent::setUp();
		foreach (self::DOCUMENTS as $path => $text) {
			self::indexed(self::$directora, $path, "$text\n");
		}
	}

	protected function tearDown(): void {
		self::occExit([], 'config:app:delete', 'ia', 'protected_folders');
		foreach (array_keys(self::DOCUMENTS) as $path) {
			self::remove(self::$directora, $path);
		}
	}

	public function testItIsCountedForItsPersonAndOnlyWhatItAsksForIsKept(): void {
		[$clinica, $farmacia, $direccion] = array_map(self::id(...), ['Clínica', self::FARMACIA, 'Dirección']);
		$teams = [['id' => $clinica, 'name' => 'Clínica', 'count' => 2], ['id' => $farmacia, 'name' => 'Farmacia', 'count' => 1]];
		$count = ['type' => 'acta', 'team' => null, 'year' => 2026, 'folders' => null];
		$his = self::asked(self::$medico, self::ACTAS);
		$id = $his['id'];
		unset($his['id']);
		$answer = ['question' => self::ACTAS, 'searched' => self::ACTAS, 'passages' => [], 'answer' => ['state' => 'none', 'ahead' => null, 'statements' => [], 'note' => null],
			'count' => $count + ['total' => 3, 'teams' => $teams], 'folders' => null, 'leftOut' => []];
		self::assertSame($answer + ['wordsOnly' => false], $his);
		self::assertSame(['id' => $id] + $answer, self::opened(self::$medico, $id));
		// The most first, and then by name.
		array_splice($teams, 1, 0, [['id' => $direccion, 'name' => 'Dirección', 'count' => 1]]);
		self::assertSame($count + ['total' => 4, 'teams' => $teams], self::asked(self::$directora, self::ACTAS)['count']);
		self::assertSame(self::NOT_FOUND, self::ocs(self::$directora, 'GET', self::QUESTIONS . $id));

		$team = self::asked(self::$medico, self::OF_FARMACIA)['id'];
		// An upgrade over them keeps them.
		self::migrate('000400Date20270101020000');
		$kept = array_column(self::rows('ia_questions', "id IN ($id, $team)"), null, 'id');
		self::assertSame(['{"type":"acta","team":null,"year":2026}', '[]', null], [$kept[$id]['counted'], $kept[$id]['sources'], $kept[$id]['answer']]);
		self::assertSame("{\"type\":\"acta\",\"team\":$farmacia,\"year\":null}", $kept[$team]['counted']);
	}

	public function testThisYearIsTheOneInWhichItIsAsked(): void {
		$year = (int)self::now()->format('Y');
		self::assertSame($year, self::asked(self::$medico, '¿Cuántas actas hay de este año?')['count']['year']);
		self::assertSame($year - 1, self::asked(self::$medico, '¿Cuántas actas hay del año pasado?')['count']['year']);
	}

	public function testNeitherTheModelNorTheEngineGetsIt(): void {
		// The stand-in for the Model is an embedding model too, and logs each call.
		self::embeddingsAt(json_encode(['url' => 'http://' . self::MODEL_STAND_IN . '/', 'model' => 'cualquiera']));
		try {
			$asked = static fn (): int => count(preg_grep('#^/api/embed #', @file(self::$modelDir . '/calls') ?: []));
			self::until(static function () use ($asked): bool {
				$before = $asked();
				self::assertNull(self::asked(self::$medico, 'bodega')['count']);
				return $asked() > $before;
			}, 'a question that is searched gets its vector', self::SHOWS);
			[$before, $tasks] = [$asked(), array_column(self::tasks(), 'id')];
			$id = self::asked(self::$medico, self::ACTAS)['id'];
			self::opened(self::$medico, $id);
			self::assertSame($before, $asked());
			self::assertSame([], self::rows('ia_runs', "kind = 'answer' AND target = '$id'"));
			self::assertSame([], array_diff(array_column(self::tasks(), 'id'), $tasks));
		} finally {
			self::embeddingsAt('[]');
		}
	}

	public function testItIsCountedAgainEachTimeItIsOpenedAndATeamThatIsGoneIsNotNamed(): void {
		$id = self::asked(self::$medico, self::OF_FARMACIA)['id'];
		$all = self::asked(self::$medico, self::ACTAS)['id'];
		$farmacia = ['id' => self::id(self::FARMACIA), 'name' => 'Farmacia'];
		$count = static fn (int $id): array => self::opened(self::$medico, $id)['count'];
		self::assertSame([$farmacia, 2, [$farmacia + ['count' => 2]]], [$count($id)['team'], $count($id)['total'], $count($id)['teams']]);

		self::indexed(self::$directora, self::ANOTHER, "Fecha: 07-07-2026\n");
		self::assertSame([3, 4], [$count($id)['total'], $count($all)['total']]);
		self::remove(self::$directora, self::ANOTHER);
		self::assertSame([2, 3], [$count($id)['total'], $count($all)['total']]);

		$gone = ['type' => 'acta', 'team' => ['name' => null] + $farmacia, 'year' => null, 'folders' => null, 'total' => 0, 'teams' => []];
		ksort($gone['team']);
		self::protectedFolders(self::FARMACIA);
		self::until(static fn (): bool => $count($id) === $gone, 'the folder is protected', self::SHOWS);
		self::assertSame(2, $count($all)['total']);
		self::assertSame([self::FARMACIA], self::opened(self::$medico, $id)['leftOut']);
		self::protectedFolders();
		self::until(static fn (): bool => $count($id)['total'] === 2, 'it is allowed again', self::SHOWS);
		self::occ('group:removeuser', self::$personal, self::$medico);
		self::assertSame($gone, $count($id), 'the same when he can\'t open it');
		self::assertStringNotContainsString('Farmacia', json_encode(['question' => '', 'searched' => ''] + self::opened(self::$medico, $id)));
	}

	public function testAFollowUpIsCountedInItsTopicsFoldersThatAreLeftAndAnyOtherIsSearchedThere(): void {
		[$clinica, $farmacia] = [self::id('Clínica'), self::id(self::FARMACIA)];
		$topic = self::asked(self::$medico, 'bodega', folders: [$farmacia, $clinica])['id'];
		$followUp = static fn (string $question, ?array $folders = null): array => self::asked(self::$medico, $question, $topic, $folders);
		$counted = $followUp(self::ACTAS, [self::id('Dirección')]);
		self::assertSame([3, [$clinica, $farmacia], ['Clínica', self::FARMACIA]], [$counted['count']['total'], $counted['count']['folders'], $counted['folders']]);
		self::assertSame(self::ACTAS, $counted['searched'], 'the first question\'s words are not searched');
		self::assertSame(['¿Y de 2025? bodega', null], array_values(array_intersect_key($followUp('¿Y de 2025?'), ['searched' => 0, 'count' => 0])));

		self::protectedFolders('Clínica');
		self::until(static fn (): bool => self::opened(self::$medico, $counted['id'])['count']['folders'] === [$farmacia], 'the folder is protected', self::SHOWS);
		$questions = self::ocs(self::$medico, 'GET', self::TOPICS . "/$topic")['data']['questions'];
		self::assertSame([null, 1, null], array_map(static fn (array $question): ?int => $question['count']['total'] ?? null, $questions));
		self::protectedFolders('Clínica', self::FARMACIA);
		self::until(static fn (): bool => self::opened(self::$medico, $counted['id'])['count']['folders'] === [], 'and the other', self::SHOWS);
		self::assertSame(0, self::opened(self::$medico, $counted['id'])['count']['total'], 'never in more');
	}

	public function testATeamThatIsNotTheirsIsSearchedAsOneThatDoesNotExist(): void {
		$answers = array_map(static function (string $team): array {
			$question = "¿Cuántas actas hay de $team?";
			$answer = self::asked(self::$medico, $question);
			unset($answer['id']);
			self::assertSame([null, $question, $question], [$answer['count'], $answer['question'], $answer['searched']]);
			return ['question' => '', 'searched' => ''] + $answer;
		}, ['Dirección', 'Xilófonos']);
		self::assertSame($answers[1], $answers[0]);
		self::assertSame(1, self::asked(self::$directora, '¿Cuántas actas hay de Dirección?')['count']['total']);
	}

	/** Last: it leaves no index. */
	public function testWhatCannotBeCountedIsRefusedAndNotKept(): void {
		self::emptied();
		self::assertSame(503, self::ocs(self::$medico, 'POST', self::SEARCH, ['question' => self::ACTAS])['status']);
		self::assertSame([], self::ocs(self::$medico, 'GET', self::TOPICS)['data']['topics']);
	}
}
