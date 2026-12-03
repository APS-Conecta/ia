<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Controller;

use OCA\Ia\AppInfo\Application;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\ContentSecurityPolicy;
use OCP\AppFramework\Http\FeaturePolicy;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IRequest;
use OCP\Util;

class PageController extends Controller {
	public function __construct(IRequest $request) {
		parent::__construct(Application::APP_ID, $request);
	}

	// A top-level navigation carries no request token; without NoCSRFRequired NC 34's CSRF
	// middleware answers 412 (farmacia #1).
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/')]
	public function index(): TemplateResponse {
		Util::addScript(Application::APP_ID, Application::APP_ID . '-main');
		$response = new TemplateResponse(Application::APP_ID, 'index');
		// «Escriba Virtual» records the Meeting from this page: Nextcloud's own policy denies the microphone.
		$policy = new FeaturePolicy();
		$policy->addAllowedMicrophoneDomain('\'self\'');
		$response->setFeaturePolicy($policy);
		// A ready Acta's Transcript plays each Piece from the audio this page fetched, held as a blob:
		// Nextcloud's own policy lets media come from the server's address alone.
		$content = new ContentSecurityPolicy();
		$content->addAllowedMediaDomain('blob:');
		$response->setContentSecurityPolicy($content);
		return $response;
	}
}
