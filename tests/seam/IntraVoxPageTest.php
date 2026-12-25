<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Tests\Seam;

/**
 * IntraVox pages (APS-Conecta/ia#148): a page's JSON is read as its title and its widgets' text,
 * in a Review and in a Bulletin's Sources.
 */
final class IntraVoxPageTest extends SeamTestCase {
	private const REVIEWS = '/apps/ia/api/v1/reviews';
	private const WAIT = 900;

	public function testTheTitleAndEveryTextWidgetOfAPageAreRead(): void {
		self::offHoursLater();
		$owner = self::person();
		// Ten places of 3200 characters are 11 pages of 3000; without any one of them, 10, which starts now.
		$words = str_repeat('a ', 1600);
		$heading = ['type' => 'heading', 'content' => $words];
		$text = ['type' => 'text', 'content' => "<p>$words</p>"];
		$page = self::page($words, [
			$heading,
			$text,
			['type' => 'links', 'title' => $words, 'items' => [['title' => $words, 'text' => $words, 'url' => '#']]],
			['type' => 'news', 'title' => $words, 'sourcePath' => 'Avisos'],
		], ['headerRow' => ['widgets' => [$heading]], 'sideColumns' => ['left' => ['widgets' => [$text]], 'right' => ['widgets' => [$text]]]]);

		$created = self::ocs($owner, 'POST', self::REVIEWS, ['fileId' => self::upload($owner, 'larga.json', $page)]);
		self::assertSame(201, $created['status'], json_encode($created['data']));
		self::assertSame('offHours', $created['data']['start']);
		self::remove($owner, 'larga.json');
	}

	public function testAPagesKeysMarkupAndAddressesAreNotItsText(): void {
		self::offHoursLater();
		$owner = self::person();
		$bulk = str_repeat('a', 12 * 3000);
		$page = self::page('Vacunación', [
			['type' => 'text', 'content' => "<p data-x=\"$bulk\">La campaña de vacunación comienza en abril.</p>"],
			['type' => 'image', 'src' => $bulk, 'alt' => $bulk],
			['type' => 'links', 'items' => [['text' => 'Calendario', 'url' => $bulk, 'icon' => $bulk]]],
		]);

		$created = self::ocs($owner, 'POST', self::REVIEWS, ['fileId' => self::upload($owner, 'corta.json', $page)]);
		self::assertSame(201, $created['status'], json_encode($created['data']));
		self::assertSame('now', $created['data']['start']);
		$review = self::waitFor($owner, $created['data']['review']['id'], ['done', 'failed'], self::WAIT);
		self::assertSame('done', $review['state'], 'the Review failed: ' . ($review['error'] ?? ''));
	}

	public function testAJsonFileThatIsNoPageAndAPageWithNoTextAreNotReviewed(): void {
		$owner = self::person();
		foreach (['{"items": []}' => 'DOCX', 'no es JSON' => 'DOCX', self::emptyPage() => 'no tiene texto'] as $content => $says) {
			$answer = self::ocs($owner, 'POST', self::REVIEWS, ['fileId' => self::upload($owner, 'otro.json', $content)]);
			self::assertSame(422, $answer['status']);
			self::assertStringContainsString($says, $answer['data']['message']);
		}
	}

	public function testABulletinReadsItsAvisosAndAPageWithNoTextGivesAnEmptyReading(): void {
		// Off hours all day: the Edition is written now.
		self::offHoursWindow('00:00', '23:59');
		$editor = self::person();
		$editors = self::group($editor);
		self::editorGroups($editors);
		$folder = self::folder($editor, 'Avisos');
		self::shareWithGroup($editor, '/Avisos', $editors);
		$expires = new \DateTimeImmutable('+12 days');
		self::upload($editor, 'Avisos/Avisos.json', self::emptyPage());
		self::upload($editor, 'Avisos/Aviso-influenza.json', self::page('Vacunación contra la influenza', [
			['type' => 'text', 'content' => '<p>La campaña comienza en el vacunatorio. Este aviso vence el <strong>' . self::spanishDate($expires) . '</strong>.</p>'],
		]));
		$bulletin = self::bulletin($editor, 'Boletín de avisos', $editors, self::group(self::person()), ['folder' => $folder]);
		self::published($editor, $bulletin, 1, self::WAIT);

		$aviso = self::watchedDocument($editor, 'Aviso-influenza.json');
		self::assertSame(['read', $expires->format('Y-m-d')], [$aviso['status'], $aviso['expires']]);
		self::assertNotSame('', trim((string)$aviso['summary']));
		$empty = self::watchedDocument($editor, 'Avisos.json');
		self::assertSame(['read', null, null], [$empty['status'], $empty['summary'], $empty['expires']]);
		self::assertIsInt($empty['readAt']);
	}

	public function testABulletinWithOnlyEmptyPagesHasNoResumen(): void {
		// Off hours all day: the Edition is written now.
		self::offHoursWindow('00:00', '23:59');
		$editor = self::person();
		$editors = self::group($editor);
		self::editorGroups($editors);
		$folder = self::folder($editor, 'Avisos');
		self::shareWithGroup($editor, '/Avisos', $editors);
		self::upload($editor, 'Avisos/Avisos.json', self::emptyPage());
		$bulletin = self::bulletin($editor, 'Boletín sin texto', $editors, self::group(self::person()), ['folder' => $folder]);

		$published = self::published($editor, $bulletin, 1, self::WAIT);
		self::assertSame('', self::edition($editor, $published[0]['id'])['resumen']);
	}

	public function testEveryCellQuoteAndPreformattedBlockEndsALine(): void {
		self::offHoursLater();
		$owner = self::person();
		// A line each, 16000 letters are 11 pages of 3000; with any one tag joined, 10, which starts now.
		$content = '<table><tr>' . str_repeat('<td>a</td>', 4000) . str_repeat('<th>a</th>', 4000) . '</tr></table>'
			. str_repeat('<blockquote>a</blockquote>', 4000) . str_repeat('<pre>a</pre>', 4000);
		$page = self::page('Turnos', [['type' => 'text', 'content' => $content]]);

		$created = self::ocs($owner, 'POST', self::REVIEWS, ['fileId' => self::upload($owner, 'tabla.json', $page)]);
		self::assertSame(201, $created['status'], json_encode($created['data']));
		self::assertSame('offHours', $created['data']['start']);
		self::remove($owner, 'tabla.json');
	}

	/** An Avisos folder's own page, as IntraVox writes it: a news widget, and no text of its own. */
	private static function emptyPage(): string {
		return self::page('Avisos', [['type' => 'news', 'title' => '', 'sourcePath' => 'Avisos', 'limit' => 20]]);
	}

	/**
	 * An IntraVox page's JSON: $title, $widgets in one row, and the layout's other $areas.
	 *
	 * @param list<array<string, mixed>> $widgets
	 * @param array<string, mixed> $areas
	 */
	private static function page(string $title, array $widgets, array $areas = []): string {
		foreach ($widgets as $i => $widget) {
			$widgets[$i] += ['column' => 1, 'order' => $i + 1];
		}
		return (string)json_encode([
			'uniqueId' => 'page-' . bin2hex(random_bytes(4)),
			'title' => $title,
			'layout' => ['rows' => [['columns' => 1, 'widgets' => $widgets]]] + $areas,
		], JSON_UNESCAPED_UNICODE);
	}
}
