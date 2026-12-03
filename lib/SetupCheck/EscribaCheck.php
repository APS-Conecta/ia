<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\SetupCheck;

use OCA\Ia\Model\ModelGateway;
use OCA\Ia\Settings\Settings;
use OCP\SetupCheck\ISetupCheck;
use OCP\SetupCheck\SetupResult;

/**
 * «Escriba Virtual»'s line of Nextcloud's setup checks (spec ia#53): it warns while «Escriba
 * Virtual» is on and no provider takes the Speech model's `core:audio2text` tasks, which leaves it
 * out of «IA»'s navigation, and says so when an admin turned it off.
 */
class EscribaCheck implements ISetupCheck {
	public function __construct(
		private Settings $settings,
		private ModelGateway $model,
	) {
	}

	public function getCategory(): string {
		return 'ai';
	}

	public function getName(): string {
		return '«Escriba Virtual» de «IA»';
	}

	public function run(): SetupResult {
		if (!$this->settings->escribaEnabled()) {
			return SetupResult::info('«Escriba Virtual» está apagado en la página de administración de «IA».');
		}
		if (!$this->model->speechAvailable()) {
			return SetupResult::warning('«Escriba Virtual» está encendido, pero ningún proveedor responde core:audio2text, así que no aparece en «IA». Revisa el conector y su dirección de voz en Administración › Inteligencia artificial.');
		}
		return SetupResult::success('Un proveedor responde core:audio2text: «Escriba Virtual» puede grabar reuniones.');
	}
}
