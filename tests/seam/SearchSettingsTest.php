<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Tests\Seam;

use SplFileObject;

/**
 * «Buscar en documentos» in «Configuración» (APS-Conecta/ia#220): those who administer «IA» turn it off or limit it to
 * groups, see how many of its documents are ready and why the others are not, and have the Unread files read again.
 */
final class SearchSettingsTest extends IndexTestCase {
	private const SETTINGS = '/apps/ia/api/v1/admin/search';
	private const UNREAD = self::SETTINGS . '/unread';
	private const AGAIN = self::UNREAD . '/again';
	private const REFUSED = ['status' => 403, 'data' => ['message' => '«Buscar en documentos» no está disponible para ti. Pide a quien administra «IA» que te lo active.']];

	public static function tearDownAfterClass(): void {
		self::asNew();
		parent::tearDownAfterClass();
	}

	protected function setUp(): void {
		parent::setUp();
		self::offHoursLater();
		// What earlier tests left, in the index, in its line, with the Model and in the settings.
		self::emptied();
		self::sql('DELETE FROM *PREFIX*ia_index_files');
		self::sql("DELETE FROM *PREFIX*ia_runs WHERE kind = 'answer'");
		self::settle();
		self::asNew();
		// The web server keeps app config in APCu (AppConfig::LOCAL_CACHE_TTL), which occ can't clear: until it reads the
		// section on for all staff, as on a new server.
		$admin = self::admin();
		self::until(static function () use ($admin): bool {
			$settings = self::settings($admin);
			return [$settings['enabled'], $settings['groups']] === [true, []];
		}, 'the section on for all staff');
	}

	public function testLimitedToAGroupOrTurnedOffEveryRouteRefusesWhoeverIsOut(): void {
		$admin = self::admin();
		self::occ('group:adduser', self::$personal, $admin);
		self::indexed(self::$directora, 'Clínica/plazos.txt', 'La ficha clínica se conserva quince años.');
		$asked = [];
		foreach ([self::$directora, self::$medico, $admin] as $person) {
			$answer = self::answer($person, 'conserva');
			self::assertSame(200, $answer['status'], json_encode($answer['data']));
			$asked[$person] = $answer['data'];
		}
		// Only $in get in, by the menu and by each route (MetadataTest lists them from the code).
		$only = static function (string $when, string ...$in) use ($asked): void {
			foreach ($asked as $person => ['id' => $id, 'passages' => [$source]]) {
				$open = in_array($person, $in, true);
				self::assertSame($open, self::ocs($person, 'GET', '/apps/ia/api/v1/me')['data']['search'], "$when: the menu");
				foreach ([
					'search' => self::answer($person, 'conserva'),
					'question' => self::ocs($person, 'GET', self::QUESTIONS . $id),
					'passageText' => self::ocs($person, 'GET', "/apps/ia/api/v1/passages/{$source['fileId']}/{$source['position']}?etag={$source['etag']}"),
					'topics' => self::ocs($person, 'GET', self::TOPICS),
					'topic' => self::ocs($person, 'GET', self::TOPICS . "/$id"),
					'eraseTopic' => self::ocs($person, 'DELETE', self::TOPICS . "/$id"),
					'eraseTopics' => self::ocs($person, 'DELETE', self::TOPICS),
					// Last: the next turn of this loop finds it again.
					'restoreTopics' => self::ocs($person, 'POST', self::TOPICS . '/restore', ['topics' => [$id]]),
				] as $route => $answer) {
					self::assertSame($open ? 200 : self::REFUSED, $open ? $answer['status'] : $answer, "$when: $route");
				}
			}
		};
		$all = array_keys($asked);

		$settings = self::settings($admin);
		self::assertSame([true, []], [$settings['enabled'], $settings['groups']], 'on for all staff until someone changes it');
		$only('at first', ...$all);

		self::assertSame([self::$direccion], array_column(self::save($admin, true, self::$direccion)['groups'], 'id'));
		$only('limited to a group', self::$directora);
		self::occ('group:removeuser', self::$direccion, self::$directora);
		$only('nobody is in the group any more');

		self::assertFalse(self::save($admin, false)['enabled']);
		$only('off');
		self::assertFalse(self::settings($admin)['enabled'], 'whoever administers «IA» still sees its settings');

		self::save($admin, true);
		$only('on again', ...$all);
	}

	public function testAnAnswerInLineIsNotWrittenForWhoeverIsLeftOut(): void {
		$admin = self::admin();
		self::indexed(self::$directora, 'Clínica/plazos.txt', 'La ficha clínica se conserva quince años.');
		file_put_contents(self::$modelDir . '/answer', "Quince años [1].\nFIN");
		$asks = static function (string $person): int {
			$answer = self::ocs($person, 'POST', self::SEARCH, ['question' => 'conserva']);
			self::assertSame(200, $answer['status'], json_encode($answer['data']));
			return $answer['data']['id'];
		};
		$state = static fn (string $person, int $id): string => self::ocs($person, 'GET', self::QUESTIONS . $id)['data']['answer']['state'];

		$held = fopen(self::$modelDir . '/lock', 'c');
		flock($held, LOCK_EX);
		$in = $asks(self::$medico);
		$out = $asks(self::$directora);
		self::until(static fn (): bool => $state(self::$medico, $in) === 'working', 'the Model has the first');
		self::save($admin, true, self::group(self::$medico));
		self::assertCount(1, self::tasks(), 'the one of whoever is out is taken from the Model\'s line');
		self::assertSame(1, self::estado($admin)['waiting']['answer']);
		flock($held, LOCK_UN);
		self::until(static fn (): bool => $state(self::$medico, $in) === 'done', 'the other is written');

		// Off, with the Model at work on one.
		flock($held, LOCK_EX);
		$cut = $asks(self::$medico);
		self::until(static fn (): bool => $state(self::$medico, $cut) === 'working', 'the Model has it');
		self::save($admin, false);
		self::assertSame([], self::tasks());
		fclose($held);
		self::settle();
		self::save($admin, true);
		self::assertSame(['gone', 'gone', 'done'], [$state(self::$directora, $out), $state(self::$medico, $cut), $state(self::$medico, $in)]);
		self::assertSame([], self::rows('ia_questions', "id IN ($out, $cut) AND answer IS NOT NULL"));
	}

	public function testTheCountsAreThoseOfAKnownSetOfFilesAndOnlyANameOneCanOpenIsTold(): void {
		$locked = 'reservado-' . self::$tag . '.pdf';
		$broken = 'roto-' . self::$tag . '.pdf';
		self::upload(self::$directora, 'Clínica/uno.txt', 'Pauta de vacunación.');
		self::upload(self::$directora, 'Clínica/dos.txt', 'Pauta de curación.');
		self::upload(self::$directora, "Dirección/$locked", self::fixture('protegido.pdf'));
		$visible = self::upload(self::$directora, "Clínica/$broken", self::fixture('danado.pdf'));
		self::scans(self::$directora, 'largo.zip', 6);
		self::indexJob();
		self::whileAPieceIsTranscribed(static function (): void {
			self::upload(self::$directora, 'Clínica/tres.txt', 'Pauta de triage.');
			self::upload(self::$directora, 'Clínica/dos.txt', 'Pauta de curación, otra versión.');
			self::indexJob();
		});

		$jefatura = self::group(self::$medico);
		self::asDelegatedAdmin($jefatura, static function () use ($locked, $broken, $visible): void {
			$counts = ['ready' => 1, 'total' => 6, 'tonight' => 1, 'new' => 2, 'unread' => 2];
			self::assertSame($counts, self::settings(self::$medico)['documents']);
			$unread = self::ocs(self::$medico, 'GET', self::UNREAD);
			self::assertSame(['status' => 200, 'data' => [
				'files' => [['fileId' => $visible, 'name' => $broken, 'folder' => '/Clínica', 'reason' => 'archivo dañado']],
				'hidden' => 1,
			]], $unread);

			$again = self::ocs(self::$medico, 'POST', self::AGAIN);
			self::assertSame([200, array_merge($counts, ['new' => 4, 'unread' => 0])], [$again['status'], $again['data']['documents']]);
			self::assertSame(['files' => [], 'hidden' => 0], self::ocs(self::$medico, 'GET', self::UNREAD)['data']);
			// Read again in vain: they are back, and the new ones are ready.
			self::indexJob();
			self::assertSame(['ready' => 3, 'total' => 6, 'tonight' => 1, 'new' => 0, 'unread' => 2], self::settings(self::$medico)['documents']);

			$staff = self::person();
			foreach ([['GET', self::SETTINGS], ['PUT', self::SETTINGS, ['enabled' => false, 'groups' => []]], ['GET', self::UNREAD], ['POST', self::AGAIN]] as $call) {
				self::assertSame(403, self::ocs($staff, ...$call)['status'], "$call[0] $call[1]");
			}
			self::assertSame(2, self::settings(self::$medico)['documents']['unread'], 'what was refused did nothing');
		});
		// Whoever can open both sees both.
		self::asDelegatedAdmin(self::$direccion, static function () use ($locked, $broken): void {
			['files' => $files, 'hidden' => $hidden] = self::ocs(self::$directora, 'GET', self::UNREAD)['data'];
			self::assertSame(0, $hidden);
			self::assertEqualsCanonicalizing([[$locked, '/Dirección', 'pide contraseña'], [$broken, '/Clínica', 'archivo dañado']],
				array_map(static fn (array $file): array => [$file['name'], $file['folder'], $file['reason']], $files));
		});
		self::assertSame([], self::linesNaming(self::$tag), 'no log names a file');
	}

	public function testLeerDeNuevoReadsAFileRepairedSince(): void {
		$admin = self::admin();
		$file = self::upload(self::$directora, 'roto.pdf', self::fixture('danado.pdf'));
		self::indexJob();
		self::assertSame(1, self::settings($admin)['documents']['unread']);
		// Repaired where it is kept, which no event tells.
		file_put_contents(self::home(self::$directora) . '/roto.pdf', self::fixture('protocolo.pdf'));
		self::occ('files:scan', self::$directora);
		self::indexJob();
		self::assertSame([], self::found(self::$directora, 'curaciones'));

		self::assertSame(200, self::ocs($admin, 'POST', self::AGAIN)['status']);
		self::indexJob();
		self::assertContains($file, self::found(self::$directora, 'curaciones'));
		self::assertSame(['ready' => 1, 'total' => 1, 'tonight' => 0, 'new' => 0, 'unread' => 0], self::settings($admin)['documents']);
	}

	public function testAnUnknownGroupIsRefusedAndWithoutElasticsearchTheRestIsThere(): void {
		$admin = self::admin();
		$unknown = 'no-such-group-' . bin2hex(random_bytes(4));
		$answer = self::ocs($admin, 'PUT', self::SETTINGS, ['enabled' => false, 'groups' => [$unknown]]);
		self::assertSame(422, $answer['status']);
		self::assertStringContainsString($unknown, $answer['data']['message']);
		self::assertSame([true, []], array_slice(array_values(self::settings($admin)), 0, 2), 'a refused save keeps nothing');

		self::elasticAt('http://' . self::NOWHERE);
		try {
			self::until(static fn (): bool => self::settings($admin) === ['enabled' => true, 'groups' => [], 'documents' => null], 'how the documents are is not known');
		} finally {
			self::elasticAt(self::$elastic);
		}
	}

	/**
	 * The log lines with $needle that «IA» answers for. Nextcloud writes the URL of the request into every line, and the
	 * test's own uploads have the file's name in theirs: that field, and what Nextcloud logs while it serves them, don't count.
	 *
	 * @return list<string>
	 */
	private static function linesNaming(string $needle): array {
		$lines = [];
		foreach (self::logsHolding($needle) as $log) {
			foreach (new SplFileObject($log) as $line) {
				$entry = json_decode($line, true) ?? ['message' => $line];
				$uploads = str_starts_with($entry['url'] ?? '', '/remote.php/dav/') && $entry['app'] !== 'ia';
				unset($entry['url']);
				$text = (string)json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
				if (!$uploads && str_contains($text, $needle)) {
					$lines[] = $text;
				}
			}
		}
		return $lines;
	}

	/** Who uses the section, as on a new server. */
	private static function asNew(): void {
		self::occ('config:app:delete', 'ia', 'search_enabled');
		self::occ('config:app:delete', 'ia', 'search_groups');
	}

	/** @return array{enabled: bool, groups: list<array{id: string, name: string}>, documents: ?array<string, int>} the settings as $admin reads them */
	private static function settings(string $admin): array {
		$answer = self::ocs($admin, 'GET', self::SETTINGS);
		self::assertSame(200, $answer['status'], json_encode($answer['data']));
		return $answer['data'];
	}

	/** @return array<string, mixed> the settings once $admin saved them */
	private static function save(string $admin, bool $enabled, string ...$groups): array {
		$answer = self::ocs($admin, 'PUT', self::SETTINGS, ['enabled' => $enabled, 'groups' => $groups]);
		self::assertSame(200, $answer['status'], json_encode($answer['data']));
		return $answer['data'];
	}
}
