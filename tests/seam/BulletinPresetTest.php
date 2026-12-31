<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Tests\Seam;

/**
 * `occ ia:bulletin:preset` (APS-Conecta/ia#152) creates «Resumen del establecimiento» once: weekly on
 * Monday, for «Todo el personal», read as the IA account. Whatever it lacks it names, making nothing.
 *
 * Of «Todo el personal» it reaches whoever uses «IA» (APS-Conecta/ia#311, ADR 0009), and no notice of «IA» reaches anyone else.
 */
final class BulletinPresetTest extends SeamTestCase {
	private const API = '/apps/ia/api/v1/bulletins';
	private const NAME = 'Resumen del establecimiento';
	private const SOURCES = ['Protocolos y normativa', 'Intranet/Avisos'];
	/** Seconds an Edition of empty folders or a short Review may take, behind other Runs. */
	private const WRITING = 900;

	private static string $editor;
	/** An Editor of the same group as $editor. */
	private static string $colleague;
	private static string $reader;
	private static string $editors;
	/** An Editor group the class declares itself, to see it stay one. */
	private static string $others;
	private static string $owner;
	/** The share of the first Source with «Todo el personal». */
	private static int $share;

	public static function setUpBeforeClass(): void {
		self::$editor = self::person();
		self::$reader = self::person();
		self::$colleague = self::person();
		self::$editors = self::group(self::$editor, self::$colleague);
		self::$others = self::group(self::$reader);
		self::editorGroups(self::$others);
		self::occ('group:add', self::STAFF);
		foreach ([self::IA_ACCOUNT, self::$editor, self::$colleague, self::$reader] as $member) {
			self::occ('group:adduser', self::STAFF, $member);
		}
		self::$owner = self::person();
		foreach ([self::SOURCES[0], 'Intranet', self::SOURCES[1]] as $folder) {
			self::folder(self::$owner, $folder);
		}
		self::$share = self::shareWithGroup(self::$owner, '/' . self::SOURCES[0], self::STAFF);
		self::shareWithGroup(self::$owner, '/Intranet', self::STAFF);
	}

	protected function tearDown(): void {
		self::occ('config:app:delete', 'ia', 'ia_groups');
		self::untilUses(self::$reader, true);
	}

	public static function tearDownAfterClass(): void {
		// What the class changed by hand goes back, so later classes meet the install's account.
		self::occ('group:delete', self::STAFF);
		parent::tearDownAfterClass();
	}

	public function testAMissingSourceFolderIsNamedAndNothingIsMade(): void {
		self::assertRefused('La cuenta «IA» no encuentra la carpeta «Carpeta ausente».', self::$editors, self::SOURCES[0], 'Carpeta ausente');
	}

	public function testAMissingEditorGroupIsNamedAndNothingIsMade(): void {
		self::assertRefused('No existe el grupo «grupo-ausente».', 'grupo-ausente', ...self::SOURCES);
	}

	public function testAnEditorWhoCannotOpenASourceIsNamedAndNothingIsMade(): void {
		$name = 'Rosa Fuentes ' . bin2hex(random_bytes(3));
		self::assertRefused('«' . self::SOURCES[0] . "» no la puede abrir: $name.", self::group(self::person($name)), ...self::SOURCES);
	}

	public function testAMissingIaAccountIsNamedAndNothingIsMade(): void {
		self::occ('user:delete', self::IA_ACCOUNT);
		try {
			self::assertRefused('Falta la cuenta «ia-lectura»', self::$editors, ...self::SOURCES);
		} finally {
			self::occ('maintenance:repair');
		}
	}

	public function testItIsMadeOnceAndASecondRunChangesNothing(): void {
		[$code, $out] = self::preset(self::$editors, ...self::SOURCES);
		self::assertSame(0, $code, $out);
		self::assertStringContainsString('Se creó el boletín «' . self::NAME . '»', $out);

		// The web server keeps app config, where the Editor groups are, in APCu for 3 s (AppConfig::LOCAL_CACHE_TTL), which occ can't clear.
		$until = time() + 30;
		while (array_column($bulletins = self::bulletins(self::$editor), 'role') !== ['editor'] && time() < $until) {
			sleep(1);
		}
		self::assertSame([[self::NAME, 'editor']], array_map(static fn (array $item): array => [$item['name'], $item['role']], $bulletins));
		$made = self::one($bulletins[0]['id']);
		self::assertSame(self::$editors, $made['editorGroup']['id']);
		self::assertSame(['Protocolos y normativa', 'Avisos'], array_column($made['sources'], 'name'));
		self::assertSame([self::STAFF], array_column($made['readers'], 'id'));
		self::assertTrue($made['readsAsIa'], 'it does not read as the IA account');
		// An Edition for Monday is written in the Off hours that end on it: from Sunday night.
		self::assertSame(['kind' => 'weekly', 'day' => 1], $made['schedule']);
		self::assertSame([[self::NAME, 'reader']], array_map(static fn (array $item): array => [$item['name'], $item['role']], self::bulletins(self::$reader)));
		self::assertSame([self::$others, self::$editors], self::storedEditorGroups());

		self::assertExists(self::NAME);
		self::assertSame($made, self::one($made['id']), 'the second run changed it');

		// Its Editors may rename it: it is still the preset.
		$renamed = 'Resumen semanal ' . bin2hex(random_bytes(3));
		$change = ['name' => $renamed, 'sources' => $made['sources'], 'readers' => [self::STAFF], 'schedule' => $made['schedule']];
		self::assertSame(200, self::ocs(self::$editor, 'PUT', self::API . '/' . $made['id'], $change)['status']);
		self::assertExists($renamed);
		self::assertSame(['name' => $renamed] + $made, ['name' => $renamed] + self::one($made['id']));
		self::assertSame([$renamed], array_column(self::bulletins(self::$editor), 'name'));

		// One its Editors deleted no longer exists, so a run makes it anew.
		self::assertSame(200, self::ocs(self::$editor, 'DELETE', self::API . '/' . $made['id'])['status']);
		[$code, $out] = self::preset(self::$editors, ...self::SOURCES);
		self::assertSame(0, $code, $out);
		$again = self::bulletins(self::$editor);
		self::assertSame([self::NAME], array_column($again, 'name'));
		self::assertSame(200, self::ocs(self::$editor, 'DELETE', self::API . '/' . $again[0]['id'])['status']);
	}

	public function testItReachesOnlyWhoeverUsesIaAndAllTheStaffOnceTheyDo(): void {
		self::timezone('Pacific/Pago_Pago');
		self::offHoursNow();
		$open = self::group(self::$editor);
		self::usedBy($open);
		self::untilUses(self::$reader, false);
		[$code, $out] = self::preset(self::$editors, ...self::SOURCES);
		self::assertSame(0, $code, $out);
		self::until(static fn (): bool => self::bulletins(self::$editor) !== [], 'its Editor sees it');
		$made = self::one(self::bulletins(self::$editor)[0]['id']);
		$url = self::API . '/' . $made['id'];
		// Its Editor has it written each day, so that two Editions come in one test.
		$daily = ['name' => self::NAME, 'sources' => $made['sources'], 'readers' => [self::STAFF], 'schedule' => ['kind' => 'daily']];
		self::assertSame(200, self::ocs(self::$editor, 'PUT', $url, $daily)['status']);
		$preview = static fn (): array => self::ocs(self::$editor, 'POST', self::API . '/preview', $daily)['data'];
		self::assertSame(['readers' => 1, 'leftOut' => []], $preview(), 'of the staff, only its Editor uses «IA»');

		// Its first Run fails, over a folder that the IA account can't open, and is asked for again.
		self::assertSame(200, self::ocs(self::$owner, 'DELETE', '/apps/files_sharing/api/v1/shares/' . self::$share)['status']);
		$failed = 'No se pudo escribir la edición de ' . self::NAME;
		self::until(static function () use ($failed): bool {
			self::tick();
			return self::notified(self::$editor, $failed) !== [];
		}, 'its Editor is told that it failed', self::WRITING);
		self::$share = self::shareWithGroup(self::$owner, '/' . self::SOURCES[0], self::STAFF);
		$admin = self::admin();
		$run = array_column(self::estado($admin)['failed'], 'id', 'name')[self::NAME];
		self::assertSame(200, self::ocs($admin, 'POST', "/apps/ia/api/v1/admin/runs/$run/retry")['status']);

		$first = self::published(self::$editor, $made['id'], 1, self::WRITING)[0]['id'];
		self::assertCount(1, self::notifiedOf(self::$editor, 'Nueva edición: ' . self::NAME, $first));
		self::assertSame(403, self::ocs(self::$reader, 'GET', "/apps/ia/api/v1/editions/$first")['status']);
		self::assertSame(403, self::ocs(self::$reader, 'GET', '/apps/ia/api/v1/para-ti')['status']);

		self::usedBy($open, self::STAFF);
		self::untilUses(self::$reader, true);
		self::assertSame(['readers' => 3, 'leftOut' => []], $preview());
		self::assertSame([$first], array_column(self::ocs(self::$reader, 'GET', '/apps/ia/api/v1/para-ti')['data']['editions'], 'id'));
		foreach ([self::$reader, self::$colleague] as $person) {
			self::assertSame([], self::notified($person, ''), 'told of what came while they did not use «IA»');
		}

		self::timezone('Pacific/Kiritimati');
		self::offHoursNow();
		$second = self::published(self::$reader, $made['id'], 2, self::WRITING)[0]['id'];
		foreach ([self::$editor, self::$reader, self::$colleague] as $person) {
			self::assertCount(1, self::notifiedOf($person, 'Nueva edición: ' . self::NAME, $second));
		}
		self::assertSame(200, self::ocs(self::$editor, 'DELETE', $url)['status']);
	}

	public function testNoNoticeOfAnActaNorOfAReviewShowsWhileTheyDoNotUseIa(): void {
		// The Review is the one thing the Model is asked for: other classes' night work waits.
		self::offHoursLater();
		self::settle();
		$person = self::person();
		[$meeting] = self::actaOf($person, ['title' => 'Reunión de sector', 'folder' => self::folder($person, 'Actas'), 'consent' => true]);
		$acta = self::notifiedOf($person, 'El acta está lista: Reunión de sector', $meeting);
		self::assertCount(1, $acta);
		$document = self::upload($person, 'norma.txt', "Norma de higiene de manos: el lavado clínico dura 40 a 60 segundos.\n");
		$asked = self::ocs($person, 'POST', '/apps/ia/api/v1/reviews', ['fileId' => $document]);
		self::assertSame([201, 'now'], [$asked['status'], $asked['data']['start'] ?? null], json_encode($asked['data']));

		self::usedBy();
		self::untilUses($person, false);
		// The worker deletes the Review's task before its Run ends, so settle() could come back too early.
		$admin = self::admin();
		self::until(static function () use ($admin): bool {
			self::tick();
			return self::estado($admin)['waiting']['manual'] === 0;
		}, 'the Review ended', self::WRITING);
		self::assertSame([], self::notified($person, ''), 'neither the one sent before nor the one sent since shows');
		self::assertSame(404, self::ocs($person, 'GET', '/apps/notifications/api/v2/notifications/' . $acta[0]['notification_id'])['status']);

		self::usedBy(self::group($person));
		self::untilUses($person, true);
		$review = $asked['data']['review']['id'];
		self::assertSame('done', self::state($person, $review));
		self::assertCount(1, self::notifiedOf($person, 'Revisión lista: norma.txt', $review), 'the one sent meanwhile');
		self::assertSame($acta, self::notifiedOf($person, 'El acta está lista', $meeting), 'the one sent before');
	}

	/** Leaves «IA» to Nextcloud's admins and the members of $groups, as the installer does. */
	private static function usedBy(string ...$groups): void {
		self::occ('config:app:set', 'ia', 'ia_groups', '--type=array', '--value=' . json_encode($groups));
	}

	/** Waits until the web server, which keeps app config in APCu, lets $person in or not. */
	private static function untilUses(string $person, bool $uses): void {
		self::until(static fn (): bool => self::ocs($person, 'GET', '/apps/ia/api/v1/me')['status'] === ($uses ? 200 : 403), $uses ? '«IA» is open to them' : '«IA» is closed to them');
	}

	/** The command run with these arguments fails saying $says, and leaves neither a Bulletin nor an Editor group. */
	private static function assertRefused(string $says, string $editors, string ...$sources): void {
		[$code, $out] = self::preset($editors, ...$sources);
		self::assertSame(1, $code, $out);
		self::assertStringContainsString($says, $out);
		self::assertSame([], self::bulletins(self::$reader), 'a Bulletin was made');
		self::assertSame([self::$others], self::storedEditorGroups(), 'an Editor group was added');
	}

	/** @return list<string> the Editor groups' ids as occ reads them, past the web server's cache of app config */
	private static function storedEditorGroups(): array {
		return json_decode(self::occ('config:app:get', 'ia', 'editor_groups'), true, flags: JSON_THROW_ON_ERROR);
	}

	/** The command run anew says the Bulletin named $name exists. */
	private static function assertExists(string $name): void {
		[$code, $out] = self::preset(self::$editors, ...self::SOURCES);
		self::assertSame(0, $code, $out);
		self::assertStringContainsString("El boletín «{$name}» ya existe", $out);
	}

	/** @return array{int, string} the command's exit code and output */
	private static function preset(string $editors, string ...$sources): array {
		return self::occExit([], 'ia:bulletin:preset', $editors, ...$sources);
	}

	/** @return list<array<string, mixed>> the Bulletins $person edits or reads */
	private static function bulletins(string $person): array {
		return self::ocs($person, 'GET', self::API)['data']['bulletins'];
	}

	/** @return array<string, mixed> the Bulletin $id as its Editor sees it */
	private static function one(int $id): array {
		return self::ocs(self::$editor, 'GET', self::API . '/' . $id)['data']['bulletin'];
	}
}
