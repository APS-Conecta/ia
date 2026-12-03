<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Listener;

use OCA\Ia\Escriba\Recordings;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/**
 * Keeps what «IA» deletes in the Recordings account's home out of its trash bin: a Recording or a
 * Transcript that is deleted is gone (ADR 0005), never kept there for the trash bin's own days.
 * It listens to the trash bin's MoveToTrashEvent, named by its class so that «IA» needs no
 * files_trashbin; without that app nothing is moved to a trash bin anyway.
 *
 * @template-implements IEventListener<Event>
 */
class RecordingsTrashListener implements IEventListener {
	/** The trash bin's event, which asks whether a node goes to the trash bin. */
	public const EVENT = 'OCA\Files_Trashbin\Events\MoveToTrashEvent';

	#[\Override]
	public function handle(Event $event): void {
		if (is_a($event, self::EVENT) && str_starts_with($event->getNode()->getPath(), '/' . Recordings::ACCOUNT . '/files/')) {
			$event->disableTrashBin();
		}
	}
}
