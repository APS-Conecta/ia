<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Tests\Seam;

/**
 * The team folders a person picks for a Question (APS-Conecta/ia#315, ADR 0008): it is searched in those alone and its
 * Topic keeps them, and each Question tells its person which of the folders they can open were left out.
 */
final class PickedFoldersTest extends IndexTestCase {
	private const FARMACIA = 'Unidades/Farmacia';
	private const SOME = 'Unidades/SOME';
	/** The one that the médico is taken out of. */
	private const BODEGA = 'Unidades/Bodega';
	private const CLINICA = 'Clínica';
	private const DIRECCION = 'Dirección';
	private const RECURSOS_HUMANOS = 'Unidades/Recursos Humanos';
	private const NO_FOLDER = ['status' => 404, 'data' => ['message' => 'No encontramos esa carpeta, o ya no puedes abrirla.']];

	private static string $bodega;

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		self::$bodega = self::group();
		self::teamFolder(self::FARMACIA, self::$personal);
		self::teamFolder(self::SOME, self::$personal);
		self::teamFolder(self::BODEGA, self::$bodega);
	}

	protected function setUp(): void {
		parent::setUp();
		foreach ([self::$directora, self::$medico] as $person) {
			self::occ('group:adduser', self::$bodega, $person);
		}
	}

	protected function tearDown(): void {
		self::occExit([], 'config:app:delete', 'ia', 'protected_folders');
	}

	public function testAPickedFolderIsSearchedAloneAndPickingGrantsNothing(): void {
		self::folder(self::$directora, self::CLINICA . '/Reservada');
		$farmacia = self::indexed(self::$directora, self::FARMACIA . '/lavado.txt', 'Pauta de lavado de manos en farmacia.');
		$some = self::indexed(self::$directora, self::SOME . '/lavado.txt', 'Pauta de lavado de manos en admisión.');
		$closed = self::indexed(self::$directora, self::CLINICA . '/Reservada/lavado.txt', 'Pauta de lavado de manos reservada.');
		$own = self::indexed(self::$medico, 'lavado.txt', 'Mi pauta de lavado de manos.');
		self::keptFromHim('Reservada');

		self::assertSame([[$farmacia], [self::FARMACIA]], self::foundIn(self::$medico, self::FARMACIA));
		self::assertSame([[$farmacia, $some], [self::FARMACIA, self::SOME]], self::foundIn(self::$medico, self::SOME, self::FARMACIA));
		self::assertSame([[$closed], [self::CLINICA]], self::foundIn(self::$directora, self::CLINICA));
		self::assertSame([[], [self::CLINICA]], self::foundIn(self::$medico, self::CLINICA), 'it holds one that he can\'t open');
		$every = array_column(self::pickable(self::$medico), 'path');
		self::assertSame([[$farmacia, $some], $every], self::foundIn(self::$medico, ...$every), 'every one of them has not what is his own');
		self::assertSame([[$farmacia, $some, $own], null], self::foundIn(self::$medico));
	}

	public function testAFolderThatIsNotAmongThoseTheyCanPickIsRefusedAsOneThatDoesNotExist(): void {
		self::protectedFolders(self::SOME);
		$shared = self::folder(self::$directora, self::DIRECCION . '/Comité');
		self::shareWithPerson(self::$directora, '/' . self::DIRECCION . '/Comité', self::$medico);
		$ids = [
			'no folder' => 2147483647,
			'one they can not open' => self::id(self::DIRECCION),
			'a protected one they can open' => self::id(self::SOME),
			'«Recursos Humanos»' => self::id(self::RECURSOS_HUMANOS),
			'a share of one' => $shared,
			'a folder inside one' => self::folder(self::$medico, self::FARMACIA . '/Recetas'),
			'a folder of their own' => self::folder(self::$medico, 'Mis cosas'),
		];
		foreach ($ids as $what => $id) {
			self::assertSame(self::NO_FOLDER, self::search(self::$medico, 'xilófono', [$id]), $what);
			self::assertSame(self::NO_FOLDER, self::search(self::$medico, 'xilófono', [self::id(self::FARMACIA), $id]), "$what, beside one of theirs");
		}
		self::assertSame(self::NO_FOLDER, self::search(self::$directora, 'xilófono', [self::id(self::RECURSOS_HUMANOS)]), 'whoever can open it');
		self::assertSame([], self::ocs(self::$medico, 'GET', self::TOPICS)['data']['topics'], 'a refusal keeps nothing');
	}

	public function testThoseToPickAreTheTeamFoldersThatTheyCanOpenAndThatIaUses(): void {
		self::protectedFolders(self::SOME);
		$of = static fn (string ...$paths): array => array_map(static fn (string $path): array => ['id' => self::id($path), 'path' => $path], $paths);
		self::assertSame($of(self::CLINICA, self::BODEGA, self::FARMACIA), self::pickable(self::$medico));
		self::assertSame($of(self::CLINICA, self::DIRECCION, self::BODEGA, self::FARMACIA), self::pickable(self::$directora));
		self::assertSame([], self::pickable(self::person()));
	}

	public function testAFollowUpIsSearchedInItsTopicsFoldersThatAreLeftAndNeverInMore(): void {
		$in = [];
		foreach ([self::FARMACIA, self::BODEGA, self::SOME] as $folder) {
			$in[$folder] = self::indexed(self::$directora, "$folder/ficha.txt", self::LAW);
		}
		$own = self::indexed(self::$medico, 'ficha.txt', self::LAW);
		$picked = self::searched(self::$medico, self::QUESTION, [self::id(self::BODEGA), self::id(self::FARMACIA)]);
		$all = self::searched(self::$medico, self::QUESTION);
		$follow = static function (array $topic, ?array $folders = null): array {
			$question = self::searched(self::$medico, self::FOLLOW_UP, $folders, $topic['id']);
			self::assertSame($question['folders'], self::opened(self::$medico, $topic['id'])['folders'], 'its topic says the same');
			$files = array_column($question['passages'], 'fileId');
			sort($files);
			return [$files, $question['folders']];
		};
		$both = [[$in[self::FARMACIA], $in[self::BODEGA]], [self::BODEGA, self::FARMACIA]];
		self::assertSame($both, $follow($picked));
		self::assertSame($both, $follow($picked, [self::id(self::SOME)]), 'others can\'t be picked there');
		self::assertSame([[...array_values($in), $own], null], $follow($all, [self::id(self::SOME)]));

		self::protectedFolders(self::FARMACIA);
		self::assertSame([[$in[self::BODEGA]], [self::BODEGA]], $follow($picked));
		self::occ('group:removeuser', self::$bodega, self::$medico);
		self::assertSame([[], []], $follow($picked), 'with none left it finds nothing');
		self::assertSame([[$in[self::SOME], $own], null], $follow($all));

		self::protectedFolders();
		self::assertSame([[$in[self::FARMACIA]], [self::FARMACIA]], $follow($picked), 'allowed again, it is back');
	}

	public function testAQuestionTellsTheProtectedFoldersThatItsPersonCanOpenWhateverItAsks(): void {
		self::indexed(self::$directora, self::SOME . '/clave.txt', 'La clave del carro de paro está en admisión.');
		self::indexed(self::$directora, self::FARMACIA . '/arsenal.txt', 'Arsenal de la farmacia.');
		self::folder(self::$directora, self::DIRECCION . '/Consejo');
		self::shareWithPerson(self::$directora, '/' . self::DIRECCION . '/Consejo', self::$medico);
		self::protectedFolders('/' . self::SOME . '/', self::DIRECCION, 'Unidades/Otra');
		$asked = [
			'one whose answer is in it' => self::searched(self::$medico, '¿Dónde está la clave del carro de paro?'),
			'one whose answer is nowhere' => self::searched(self::$medico, 'xilófono'),
			'one that finds something' => self::searched(self::$medico, 'arsenal'),
			'one with a folder picked' => self::searched(self::$medico, 'arsenal', [self::id(self::FARMACIA)]),
		];
		self::assertSame([0, 0, 1, 1], array_map(static fn (array $question): int => count($question['passages']), array_values($asked)));
		foreach ($asked as $what => $question) {
			self::assertSame([self::SOME], $question['leftOut'], $what);
			$opened = self::opened(self::$medico, $question['id']);
			self::assertSame([self::SOME], $opened['leftOut'], "$what, opened again");
			self::assertStringNotContainsString(self::DIRECCION, json_encode([$question, $opened], JSON_UNESCAPED_UNICODE), 'nothing of what he can\'t open');
		}
		self::assertSame([self::DIRECCION, self::RECURSOS_HUMANOS, self::SOME], self::searched(self::$directora, 'xilófono')['leftOut']);

		self::protectedFolders();
		self::assertSame([], self::opened(self::$medico, $asked['one whose answer is nowhere']['id'])['leftOut'], 'it is as things are when it is opened');
	}

	/** @return list<array{id: int, path: string}> the team folders that $person can pick */
	private static function pickable(string $person): array {
		$answer = self::ocs($person, 'GET', self::SEARCH_FOLDERS);
		self::assertSame(200, $answer['status'], json_encode($answer['data']));
		return $answer['data']['folders'];
	}

	/** The id of the team folder $path, as the directora, who opens them all, finds it. */
	private static function id(string $path): int {
		return self::file(self::$directora, $path)['fileId'];
	}

	/**
	 * @param ?list<int> $folders the ids of those picked, or null for all that is $person's
	 * @return array{status: int, data: mixed} what asking $question answers $person
	 */
	private static function search(string $person, string $question, ?array $folders = null, ?int $topic = null): array {
		return self::ocs($person, 'POST', self::SEARCH, compact('question', 'folders', 'topic'));
	}

	/** @return array<string, mixed> the same, when it is answered */
	private static function searched(string $person, string $question, ?array $folders = null, ?int $topic = null): array {
		$answer = self::search($person, $question, $folders, $topic);
		self::assertSame(200, $answer['status'], json_encode($answer['data']));
		return $answer['data'];
	}

	/** @return array{list<int>, ?list<string>} the files that «pauta de lavado de manos» finds $person with the team folders $paths picked, in the order made, and those that the question says */
	private static function foundIn(string $person, string ...$paths): array {
		$question = self::searched($person, 'pauta de lavado de manos', $paths === [] ? null : array_map(self::id(...), $paths));
		$files = array_column($question['passages'], 'fileId');
		sort($files);
		return [$files, $question['folders']];
	}
}
