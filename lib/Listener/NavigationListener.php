<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Listener;

use OCA\Ia\Access\Access;
use OCA\Ia\AppInfo\Application;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\INavigationManager;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\Navigation\Events\LoadAdditionalEntriesEvent;

/**
 * «IA» in the menu of whoever uses it (ADR 0009). appinfo/info.xml would give everybody the entry.
 *
 * @template-implements IEventListener<LoadAdditionalEntriesEvent>
 */
class NavigationListener implements IEventListener {
	public function __construct(
		private IUserSession $session,
		private Access $access,
		private INavigationManager $navigation,
		private IURLGenerator $url,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		$user = $this->session->getUser();
		if (!$event instanceof LoadAdditionalEntriesEvent || $user === null || !$this->access->uses($user->getUID())) {
			return;
		}
		$this->navigation->add([
			'id' => Application::APP_ID,
			'app' => Application::APP_ID,
			// Where Nextcloud puts an app that names no place of its own.
			'order' => 100,
			'href' => $this->url->linkToRoute('ia.page.index'),
			'icon' => $this->url->imagePath(Application::APP_ID, 'app.svg'),
			'name' => 'IA',
		]);
	}
}
