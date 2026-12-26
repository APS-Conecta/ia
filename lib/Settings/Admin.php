<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Settings;

use OCA\Ia\AppInfo\Application;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IURLGenerator;
use OCP\Settings\IDelegatedSettings;

/**
 * The «IA» admin page: a link to «Configuración», inside «IA». An admin can delegate it to a group
 * (for example a head of unit) under Administration privileges: that group then administers «IA»,
 * as every administration route carries #[AuthorizedAdminSetting] for this class.
 */
class Admin implements IDelegatedSettings {
	public function __construct(
		private IURLGenerator $url,
	) {
	}

	public function getForm(): TemplateResponse {
		$page = $this->url->linkToRoute('ia.page.index') . '#configuracion';
		return new TemplateResponse(Application::APP_ID, 'admin', ['url' => $page], TemplateResponse::RENDER_AS_BLANK);
	}

	public function getSection(): string {
		return Application::APP_ID;
	}

	public function getPriority(): int {
		return 10;
	}

	public function getName(): ?string {
		return 'Estado, grupos editores, fuera de horario, «Buscar en documentos» y «Escriba Virtual»';
	}

	public function getAuthorizedAppConfig(): array {
		return [];
	}
}
