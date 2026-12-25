<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Tests\Seam;

/**
 * `occ ia:bulletin:preset` (APS-Conecta/ia#152) creates «Resumen del establecimiento» once: weekly on
 * Monday, for «Todo el personal», read as the IA account. Whatever it lacks it names, making nothing.
 */
final class BulletinPresetTest extends SeamTestCase {
	private const API = '/apps/ia/api/v1/bulletins';
	private const NAME = 'Resumen del establecimiento';
	private const SOURCES = ['Protocolos y normativa', 'Intranet/Avisos'];

	private static string $editor;
	private static string $reader;
	private static string $editors;
	/** An Editor group the class declares itself, to see it stay one. */
	private static string $others;

	public static function setUpBeforeClass(): void {
		self::$editor = self::person();
		self::$reader = self::person();
		self::$editors = self::group(self::$editor);
		self::$others = self::group(self::$reader);
		self::editorGroups(self::$others);
		self::occ('group:add', self::STAFF);
		foreach ([self::IA_ACCOUNT, self::$editor, self::$reader] as $member) {
			self::occ('group:adduser', self::STAFF, $member);
		}
		$owner = self::person();
		self::folder($owner, self::SOURCES[0]);
		self::folder($owner, 'Intranet');
		self::folder($owner, self::SOURCES[1]);
		foreach (['/' . self::SOURCES[0], '/Intranet'] as $path) {
			self::shareWithGroup($owner, $path, self::STAFF);
		}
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
