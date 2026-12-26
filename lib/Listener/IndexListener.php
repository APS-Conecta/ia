<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Listener;

use OCA\Ia\Db\IndexFileMapper;
use OCA\Ia\Search\DocumentReader;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Files\Events\Node\AbstractNodeEvent;
use OCP\Files\Events\Node\AbstractNodesEvent;
use OCP\Files\Events\Node\NodeCopiedEvent;
use OCP\Files\Events\Node\NodeCreatedEvent;
use OCP\Files\Events\Node\NodeDeletedEvent;
use OCP\Files\Events\Node\NodeRenamedEvent;
use OCP\Files\Events\Node\NodeTouchedEvent;
use OCP\Files\Events\Node\NodeWrittenEvent;
use OCP\Files\File;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Notes each file or folder that changed, by its id, for the index's upkeep to look at (Upkeep). It runs inside the
 * request of whoever changed it, so it does nothing else: a folder is one note, whatever it holds.
 *
 * @template-implements IEventListener<Event>
 */
class IndexListener implements IEventListener {
	/** The trash bin's and the old versions' are named by their class, so that «IA» needs neither app. */
	public const EVENTS = [
		NodeCreatedEvent::class,
		NodeWrittenEvent::class,
		NodeTouchedEvent::class,
		NodeCopiedEvent::class,
		NodeRenamedEvent::class,
		NodeDeletedEvent::class,
		'OCA\Files_Trashbin\Events\NodeRestoredEvent',
		'OCA\Files_Versions\Events\VersionRestoredEvent',
	];

	public function __construct(
		private IndexFileMapper $files,
		private LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		try {
			$node = match (true) {
				$event instanceof AbstractNodeEvent => $event->getNode(),
				$event instanceof AbstractNodesEvent => $event->getTarget(),
				default => $event->getVersion()->getSourceFile(),
			};
			// A new name can take a file out of the formats the reader knows.
			if ($event instanceof NodeRenamedEvent || !$node instanceof File || DocumentReader::reads($node->getName())) {
				$this->files->note($node->getId());
			}
		} catch (Throwable $e) {
			// Never in the way of the change, which the night's comparison finds; by class only, as a message may name the file.
			$this->logger->error('«IA» could not note a changed file for the index: {error}', ['error' => $e::class]);
		}
	}
}
