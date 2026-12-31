<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Listener;

use OCA\Files\Event\LoadAdditionalScriptsEvent;
use OCA\Ia\Access\Access;
use OCA\Ia\AppInfo\Application;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IUserSession;
use OCP\Util;

/**
 * Adds «Revisar con IA» to the Files of whoever uses «IA» (APS-Conecta/ia#5, ADR 0009): the script that registers the file action.
 *
 * @template-implements IEventListener<LoadAdditionalScriptsEvent>
 */
class FilesScriptListener implements IEventListener {
	public function __construct(
		private IUserSession $session,
		private Access $access,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		$user = $this->session->getUser();
		if (!$event instanceof LoadAdditionalScriptsEvent || $user === null || !$this->access->uses($user->getUID())) {
			return;
		}
		Util::addScript(Application::APP_ID, Application::APP_ID . '-files');
	}
}
