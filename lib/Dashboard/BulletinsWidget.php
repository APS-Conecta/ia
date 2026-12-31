<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Dashboard;

use DateTimeImmutable;
use DateTimeZone;
use IntlDateFormatter;
use OCA\Ia\Access\Access;
use OCA\Ia\AppInfo\Application;
use OCA\Ia\Bulletin\Editions;
use OCP\Dashboard\IAPIWidgetV2;
use OCP\Dashboard\IConditionalWidget;
use OCP\Dashboard\IIconWidget;
use OCP\Dashboard\Model\WidgetItem;
use OCP\Dashboard\Model\WidgetItems;
use OCP\IURLGenerator;
use OCP\IUserSession;

/**
 * The «Boletines» Dashboard widget (gestion-aio#162, Dashboard): the latest Editions the person can
 * see, «Edición atrasada» while a newer one of its Bulletin failed or is late. Only for whoever uses «IA» (ADR 0009).
 */
class BulletinsWidget implements IAPIWidgetV2, IConditionalWidget, IIconWidget {
	/** Where a Resumen with no sentence end inside is cut: its last whole word before this. */
	private const SENTENCE_LIMIT = 160;

	public function __construct(
		private Editions $editions,
		private IURLGenerator $url,
		private IUserSession $session,
		private Access $access,
	) {
	}

	public function isEnabled(): bool {
		$user = $this->session->getUser();
		return $user !== null && $this->access->uses($user->getUID());
	}

	public function getId(): string {
		return 'ia-boletines';
	}

	public function getTitle(): string {
		return 'Boletines';
	}

	public function getOrder(): int {
		return 20;
	}

	public function getIconClass(): string {
		return '';
	}

	public function getIconUrl(): string {
		return $this->url->getAbsoluteURL($this->url->imagePath(Application::APP_ID, 'app-dark.svg'));
	}

	public function getUrl(): ?string {
		return $this->url->linkToRouteAbsolute('ia.page.index') . '#boletines';
	}

	public function load(): void {
	}

	public function getItemsV2(string $userId, ?string $since = null, int $limit = 7): WidgetItems {
		// As the app writes a date: «viernes, 20 de noviembre» (bulletins.js longDate).
		$dates = new IntlDateFormatter('es_CL', IntlDateFormatter::FULL, IntlDateFormatter::NONE, 'UTC', null, "EEEE, d 'de' MMMM");
		$items = array_map(fn (array $edition): WidgetItem => new WidgetItem(
			$edition['bulletin']['name'],
			($this->editions->behind($edition['bulletin']['id']) ? 'Edición atrasada · ' : '') . 'Escrito por IA · ' . (self::firstSentence((string)$edition['resumen'])
				?? 'Edición del ' . $dates->format(new DateTimeImmutable($edition['date'] . ' 12:00', new DateTimeZone('UTC')))),
			$this->url->linkToRouteAbsolute('ia.page.index') . '#boletines/' . $edition['bulletin']['id'] . '/' . $edition['id'],
			$this->getIconUrl(),
			(string)$edition['id'],
		), array_slice($this->editions->latest($userId), 0, $limit));
		return new WidgetItems($items, 'Todavía no hay ediciones para ti.');
	}

	/**
	 * The Resumen's first sentence: its Markdown stripped, up to the first «.», «!» or «?» that a
	 * space or the end follows, or its last whole word before SENTENCE_LIMIT with «…»; null without
	 * text. Byte offsets, not character ones: those three enders are ASCII, never a UTF-8 byte.
	 */
	private static function firstSentence(string $resumen): ?string {
		$text = self::plain($resumen);
		if ($text === '') {
			return null;
		}
		if (preg_match('/[.!?](?:\s|$)/', $text, $end, PREG_OFFSET_CAPTURE)
			&& mb_strlen(substr($text, 0, $end[0][1] + 1)) <= self::SENTENCE_LIMIT) {
			return substr($text, 0, $end[0][1] + 1);
		}
		if (mb_strlen($text) <= self::SENTENCE_LIMIT) {
			return $text . '…';
		}
		$head = mb_substr($text, 0, self::SENTENCE_LIMIT);
		$word = mb_strrpos($head, ' ');
		return ($word === false ? $head : mb_substr($head, 0, $word)) . '…';
	}

	/** The Resumen as one line of text: its headings, list markers, links and emphasis stripped. */
	private static function plain(string $resumen): string {
		$text = preg_replace(
			['/^#{1,6}\s+/m', '/^[-*+]\s+/m', '/^\d+[.)]\s+/m', '/\[([^\]]*)\]\([^)]*\)/', '/[*_]+/'],
			['', '', '', '$1', ''],
			$resumen,
		) ?? $resumen;
		return trim((string)preg_replace('/\s+/u', ' ', $text));
	}
}
