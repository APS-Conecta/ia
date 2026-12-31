<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Access;

use Exception;
use OCA\Ia\AppInfo\Application;
use OCA\Ia\Forbidden;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Middleware;
use OCP\AppFramework\OCSController;
use OCP\IRequest;

/**
 * The one door of «IA» (ADR 0009): Nextcloud runs it before every route of every controller of the app, the page's
 * included, so none can be added without it. Whoever does not use «IA» gets 403 with the reason, on the page as a text.
 */
class AccessMiddleware extends Middleware {
	private const CLOSED = '«IA» no está abierta para ti por ahora. Pueden abrirla Dirección, Subdirección o un administrador.';

	public function __construct(
		private IRequest $request,
		private Access $access,
		private ?string $userId,
	) {
	}

	#[\Override]
	public function beforeController(Controller $controller, string $methodName): void {
		if (!$this->access->uses((string)$this->userId)) {
			throw new Forbidden(self::CLOSED);
		}
	}

	#[\Override]
	public function afterException(Controller $controller, string $methodName, Exception $exception): Response {
		if (!$exception instanceof Forbidden) {
			throw $exception;
		}
		if (!$controller instanceof OCSController) {
			return new TemplateResponse(Application::APP_ID, 'closed', ['reason' => $exception->getMessage()], status: Http::STATUS_FORBIDDEN);
		}
		// As Nextcloud formats what a route answers (Dispatcher).
		$format = (string)$this->request->getFormat();
		return $controller->buildResponse(new DataResponse(['message' => $exception->getMessage()], Http::STATUS_FORBIDDEN), $controller->isResponderRegistered($format) ? $format : 'xml');
	}
}
