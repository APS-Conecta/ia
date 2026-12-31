<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\AppInfo;

use OCA\Files\Event\LoadAdditionalScriptsEvent;
use OCA\Ia\Access\AccessMiddleware;
use OCA\Ia\Dashboard\BulletinsWidget;
use OCA\Ia\Listener\AccountListener;
use OCA\Ia\Listener\ActionListener;
use OCA\Ia\Listener\FileListener;
use OCA\Ia\Listener\FilesScriptListener;
use OCA\Ia\Listener\FlowListener;
use OCA\Ia\Listener\IndexListener;
use OCA\Ia\Listener\NavigationListener;
use OCA\Ia\Listener\RecordingsTrashListener;
use OCA\Ia\Listener\TaskListener;
use OCA\Ia\Notification\Notifier;
use OCA\Ia\SetupCheck\EscribaCheck;
use OCA\Ia\SetupCheck\ModelCheck;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\Files\Events\Node\BeforeNodeDeletedEvent;
use OCP\Files\Events\Node\NodeCopiedEvent;
use OCP\Files\Events\Node\NodeCreatedEvent;
use OCP\Files\Events\Node\NodeRenamedEvent;
use OCP\Files\Events\Node\NodeWrittenEvent;
use OCP\Navigation\Events\LoadAdditionalEntriesEvent;
use OCP\TaskProcessing\Events\TaskFailedEvent;
use OCP\TaskProcessing\Events\TaskSuccessfulEvent;
use OCP\User\Events\UserDeletedEvent;
use OCP\Util;
use OCP\WorkflowEngine\Events\LoadSettingsScriptsEvent;
use OCP\WorkflowEngine\Events\RegisterOperationsEvent;

class Application extends App implements IBootstrap {
	public const APP_ID = 'ia';

	public function __construct(array $urlParams = []) {
		parent::__construct(self::APP_ID, $urlParams);
	}

	public function register(IRegistrationContext $context): void {
		$context->registerMiddleware(AccessMiddleware::class);
		$context->registerEventListener(LoadAdditionalEntriesEvent::class, NavigationListener::class);
		$context->registerEventListener(TaskSuccessfulEvent::class, TaskListener::class);
		$context->registerEventListener(TaskFailedEvent::class, TaskListener::class);
		$context->registerEventListener(BeforeNodeDeletedEvent::class, FileListener::class);
		$context->registerEventListener(UserDeletedEvent::class, AccountListener::class);
		$context->registerEventListener(RecordingsTrashListener::EVENT, RecordingsTrashListener::class);
		$context->registerEventListener(LoadAdditionalScriptsEvent::class, FilesScriptListener::class);
		$context->registerEventListener(RegisterOperationsEvent::class, FlowListener::class);
		$context->registerEventListener(LoadSettingsScriptsEvent::class, FlowListener::class);
		foreach ([NodeCreatedEvent::class, NodeWrittenEvent::class, NodeRenamedEvent::class, NodeCopiedEvent::class] as $event) {
			$context->registerEventListener($event, ActionListener::class);
		}
		foreach (IndexListener::EVENTS as $event) {
			$context->registerEventListener($event, IndexListener::class);
		}
		// Here and not in boot(), which a WebDAV request doesn't run.
		Util::connectHook('\OCA\Files_Trashbin\Trashbin', 'post_restore', IndexListener::class, 'restored');
		$context->registerNotifierService(Notifier::class);
		$context->registerDashboardWidget(BulletinsWidget::class);
		$context->registerSetupCheck(ModelCheck::class);
		$context->registerSetupCheck(EscribaCheck::class);
	}

	public function boot(IBootContext $context): void {
	}
}
