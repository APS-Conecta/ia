<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Tests\Seam;

/** «IA» in the suite menu, for everyone who uses it (WhoUsesTest: for nobody else). */
class MenuTest extends SeamTestCase {
	public function testTheMenuOffersIaWithItsNameIconAndPlaceAndMarksItOnItsPage(): void {
		$staff = self::person();

		$entry = self::entry(self::ocs($staff, 'GET', '/core/navigation/apps')['data']);
		self::assertSame(['IA', 'ia', 'link', 100, false], [$entry['name'], $entry['app'], $entry['type'], $entry['order'], $entry['active']]);
		self::assertStringEndsWith('/ia/img/app.svg', $entry['icon']);
		self::assertStringEndsWith('/apps/ia/', $entry['href']);

		[$status, $page] = self::get($staff, $entry['href']);
		self::assertSame(200, $status);
		self::assertSame(1, preg_match('/id="initial-state-core-apps" value="([^"]+)"/', $page, $apps));
		self::assertTrue(self::entry(json_decode(base64_decode($apps[1]), true))['active']);
	}

	/**
	 * @param list<array<string, mixed>> $entries the menu's
	 * @return array<string, mixed> the one of «IA»
	 */
	private static function entry(array $entries): array {
		self::assertContains('ia', array_column($entries, 'id'));
		return array_column($entries, null, 'id')['ia'];
	}
}
