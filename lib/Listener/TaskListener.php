<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Listener;

use OCA\Ia\Access\ProtectedFolders;
use OCA\Ia\AppInfo\Application;
use OCA\Ia\Db\RunMapper;
use OCA\Ia\Escriba\Meetings;
use OCA\Ia\Model\ModelGateway;
use OCA\Ia\Run\Kinds;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\TaskProcessing\Events\TaskFailedEvent;
use OCP\TaskProcessing\Events\TaskSuccessfulEvent;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Where TaskProcessing hands back «IA»'s tasks, success or failure: each to the Run or the Piece
 * its custom id names, and a task no Run claims is deleted. A failure reaches the person in
 * Spanish; its own error stays in Nextcloud's log. Nothing here fails the worker, and nothing it
 * logs carries a document's text, a Piece's audio or text, or the Model's answer: only the task's
 * custom id and the error's class.
 *
 * @template-implements IEventListener<Event>
 */
class TaskListener implements IEventListener {
	public function __construct(
		private RunMapper $runs,
		private Kinds $kinds,
		private ModelGateway $model,
		private Meetings $meetings,
		private ProtectedFolders $protected,
		private LoggerInterface $logger,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		if (!$event instanceof TaskSuccessfulEvent && !$event instanceof TaskFailedEvent) {
			return;
		}
		$task = $event->getTask();
		// Health takes its probes' outcomes on its own tick.
		if ($task->getAppId() !== Application::APP_ID || in_array($task->getCustomId(), [ModelGateway::PROBE, ModelGateway::SPEECH_PROBE], true)) {
			return;
		}
		// The worker keeps app config from its start, and a folder may have been protected since.
		$this->protected->refresh();
		try {
			$customId = (string)$task->getCustomId();
			if (str_starts_with($customId, ModelGateway::PIECE)) {
				$this->meetings->take((int)substr($customId, strlen(ModelGateway::PIECE)), $task, $event instanceof TaskFailedEvent);
				return;
			}
			$run = $this->runs->byId((int)$customId);
			if ($run === null) {
				$this->model->forget($task);
			} else {
				$this->kinds->of($run)->finish($run, $task, $event instanceof TaskFailedEvent ? 'El modelo no respondió.' : null);
			}
		} catch (Throwable $e) {
			$this->logger->error('Taking the result of the task {task} failed: {error}', ['task' => $task->getCustomId(), 'error' => $e::class]);
		}
	}
}
