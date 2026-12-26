<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Listener;

use OCA\Ia\Search\Answers;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\User\Events\UserDeletedEvent;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Deleting an account deletes its Questions, with their Answers and Runs (APS-Conecta/ia#216).
 *
 * @template-implements IEventListener<UserDeletedEvent>
 */
class AccountListener implements IEventListener {
	public function __construct(
		private Answers $answers,
		private LoggerInterface $logger,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		if (!$event instanceof UserDeletedEvent) {
			return;
		}
		try {
			$this->answers->forgetPerson($event->getUser()->getUID());
		} catch (Throwable $e) {
			// Never in the way of a deletion: RetentionJob deletes what is left. By class only, as a message may hold a question.
			$this->logger->error('«IA» could not delete the Questions of a deleted account: {error}', ['error' => $e::class]);
		}
	}
}
