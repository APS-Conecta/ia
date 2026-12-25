<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Tests\Seam;

/**
 * The «IA» admin settings (APS-Conecta/ia#3): the Editor groups and Off hours, set by an admin or
 * a group the admin delegates the page to, and the caller's own Editor groups; and «Escriba
 * Virtual»'s section (APS-Conecta/ia#64): on or off, limited to groups, with the Letterhead
 * preview from theming.
 */
final class AdminSettingsTest extends SeamTestCase {
	private const SETTINGS = '/apps/ia/api/v1/admin/settings';
	private const ESCRIBA = '/apps/ia/api/v1/admin/escriba';
	private const MEETINGS = '/apps/ia/api/v1/meetings';
	private const ESCRIBA_CHECK = 'EscribaCheck';

	public function testOffHoursAreTenAtNightToSixInTheMorningUntilAnAdminChangesThem(): void {
		self::occ('config:app:delete', 'ia', 'off_hours');
		// The web server keeps app config in APCu for 3 s (AppConfig::LOCAL_CACHE_TTL), which occ can't clear.
		sleep(4);
		$answer = self::ocs(self::admin(), 'GET', self::SETTINGS);
		self::assertSame(200, $answer['status']);
		self::assertSame(['start' => '22:00', 'end' => '06:00'], $answer['data']['offHours']);
	}

	public function testAnAdminSetsTheEditorGroupsAndOffHours(): void {
		$admin = self::admin();
		$group = self::group();
		$answer = self::ocs($admin, 'PUT', self::SETTINGS, ['editorGroups' => [$group], 'offHours' => ['start' => '21:30', 'end' => '05:00']]);
		self::assertSame(200, $answer['status']);
		$read = self::ocs($admin, 'GET', self::SETTINGS)['data'];
		self::assertSame([$group], array_column($read['editorGroups'], 'id'));
		self::assertSame(['start' => '21:30', 'end' => '05:00'], $read['offHours']);
	}

	public function testADelegatedGroupChangesThePageAndAnyoneElseIsForbidden(): void {
		$head = self::person();
		$delegated = self::group($head);
		$groups = '/apps/ia/api/v1/admin/groups?search=' . $delegated;
		$other = self::group();
		$meeting = '/apps/ia/api/v1/admin/meetings/' . PHP_INT_MAX;
		$retry = '/apps/ia/api/v1/admin/runs/' . PHP_INT_MAX . '/retry';
		self::asDelegatedAdmin($delegated, static function () use ($head, $delegated, $groups, $other, $meeting, $retry): void {
			$read = self::ocs($head, 'GET', self::SETTINGS);
			self::assertSame(200, $read['status']);
			$administrators = array_column($read['data']['administrators'], 'id');
			self::assertContains('admin', $administrators);
			self::assertContains($delegated, $administrators);
			self::assertNotContains($other, $administrators);
			self::assertFalse($read['data']['escriba']['opensTheming'], '«Diseño» is not delegated with «IA»');
			// «Estado»'s actions are theirs too: past the authorization, there is no such Run or Meeting.
			self::assertSame(200, self::ocs($head, 'GET', '/apps/ia/api/v1/admin/estado')['status']);
			self::assertSame(404, self::ocs($head, 'POST', $retry)['status']);
			self::assertSame(404, self::ocs($head, 'POST', "$meeting/end")['status']);
			self::assertSame(404, self::ocs($head, 'DELETE', $meeting)['status']);
			self::assertContains($delegated, array_column(self::ocs($head, 'GET', $groups)['data']['groups'], 'id'));
			self::assertSame(200, self::ocs($head, 'PUT', self::SETTINGS, ['editorGroups' => [], 'offHours' => ['start' => '22:00', 'end' => '06:00']])['status']);
			self::assertSame(200, self::ocs($head, 'PUT', self::ESCRIBA, ['enabled' => true, 'groups' => []])['status']);
			$someone = self::person();
			self::assertSame(403, self::ocs($someone, 'GET', self::SETTINGS)['status']);
			self::assertSame(403, self::ocs($someone, 'PUT', self::SETTINGS, ['editorGroups' => [], 'offHours' => ['start' => '22:00', 'end' => '06:00']])['status']);
			self::assertSame(403, self::ocs($someone, 'GET', $groups)['status']);
			self::assertSame(403, self::ocs($someone, 'PUT', self::ESCRIBA, ['enabled' => false, 'groups' => []])['status']);
			self::assertSame(403, self::ocs($someone, 'GET', '/apps/ia/api/v1/admin/estado')['status']);
			self::assertSame(403, self::ocs($someone, 'POST', $retry)['status']);
			self::assertSame(403, self::ocs($someone, 'POST', "$meeting/end")['status']);
			self::assertSame(403, self::ocs($someone, 'DELETE', $meeting)['status']);
		});
	}

	public function testTheSettingsNameTheModelAndTheSpeechModelInUse(): void {
		$key = ['integration_openai', 'default_completion_model_id'];
		$pinned = trim(self::occ('config:app:get', ...$key));
		$tag = 'modelo-' . bin2hex(random_bytes(3)) . ':e2b';
		try {
			// The suite builds its Model with the server's CPUs under the pin's tag and «-aps» (APS-Conecta/ia#134).
			self::occ('config:app:set', '--value=' . $tag . '-aps', ...$key);
			// The web server keeps app config in APCu for 3 s (AppConfig::LOCAL_CACHE_TTL), which occ can't clear.
			$admin = self::admin();
			$until = time() + 30;
			do {
				$models = self::ocs($admin, 'GET', self::SETTINGS)['data']['models'];
				if ($models['model'] === $tag) {
					break;
				}
				sleep(1);
			} while (time() < $until);
			// The Speech model's id is the one the Makefile's SETTINGS give the connector.
			self::assertSame(['model' => $tag, 'speech' => 'parakeet'], $models);
		} finally {
			self::occ('config:app:set', '--value=' . $pinned, ...$key);
			// TaskProcessing's worker keeps app config from its start: one that read the other tag has ended by then.
			sleep(self::WORKER_RUN);
		}
	}

	public function testTheCallerKnowsTheirEditorGroupsAndARemovedGroupStopsCountingAtOnce(): void {
		$admin = self::admin();
		$editor = self::person();
		$editors = self::group($editor);
		$other = self::group($editor);
		self::ocs($admin, 'PUT', self::SETTINGS, ['editorGroups' => [$editors], 'offHours' => ['start' => '22:00', 'end' => '06:00']]);

		$me = self::ocs($editor, 'GET', '/apps/ia/api/v1/me');
		self::assertSame(200, $me['status']);
		self::assertSame([$editors], array_column($me['data']['editorGroups'], 'id'), 'only the groups that are Editor groups count');
		self::assertSame([], self::ocs(self::person(), 'GET', '/apps/ia/api/v1/me')['data']['editorGroups']);

		self::ocs($admin, 'PUT', self::SETTINGS, ['editorGroups' => [$other], 'offHours' => ['start' => '22:00', 'end' => '06:00']]);
		self::assertSame([$other], array_column(self::ocs($editor, 'GET', '/apps/ia/api/v1/me')['data']['editorGroups'], 'id'));
	}

	public function testEscribaVirtualShowsOnlyWhileAProviderTakesTheSpeechModelsTasksAndTheSetupCheckWarnsWithout(): void {
		$staff = self::person();
		self::assertTrue(self::ocs($staff, 'GET', '/apps/ia/api/v1/me')['data']['escriba']);
		self::assertSame('success', self::setupCheck(self::ESCRIBA_CHECK));
		self::withoutSpeech(static function () use ($staff): void {
			self::assertFalse(self::ocs($staff, 'GET', '/apps/ia/api/v1/me')['data']['escriba']);
			self::assertSame('warning', self::setupCheck(self::ESCRIBA_CHECK));
		});
		self::assertTrue(self::ocs($staff, 'GET', '/apps/ia/api/v1/me')['data']['escriba']);
		self::assertSame('success', self::setupCheck(self::ESCRIBA_CHECK));
	}

	public function testEscribaVirtualIsOnForAllStaffUntilAnAdminChangesItAndPreviewsTheThemingLetterhead(): void {
		self::occ('config:app:delete', 'ia', 'escriba_enabled');
		self::occ('config:app:delete', 'ia', 'escriba_groups');
		[$establishment, $logo] = self::letterhead();
		try {
			// The web server keeps app config in APCu for 3 s (AppConfig::LOCAL_CACHE_TTL), which occ can't clear.
			sleep(4);
			$admin = self::admin();
			$answer = self::ocs($admin, 'GET', self::SETTINGS);
			self::assertSame(200, $answer['status']);
			$escriba = $answer['data']['escriba'];
			self::assertTrue($escriba['enabled']);
			self::assertSame([], $escriba['groups']);
			self::assertSame($establishment, $escriba['letterhead']['name']);
			self::assertTrue($escriba['opensTheming'], 'an admin opens «Diseño»');
			[$status, $shown] = self::get($admin, $escriba['letterhead']['logo']);
			self::assertSame(200, $status, $escriba['letterhead']['logo']);
			self::assertSame($logo, $shown, 'the preview shows another logo than theming\'s');
		} finally {
			self::resetLetterhead();
		}
		self::assertTrue(self::ocs(self::person(), 'GET', '/apps/ia/api/v1/me')['data']['escriba']);
	}

	public function testTurnedOffEscribaVirtualLeavesTheNavigationAndItsApiRefusesUntilItIsOnAgain(): void {
		$admin = self::admin();
		$staff = self::person();
		$folder = self::folder($staff, 'Actas del equipo');
		$started = self::startMeeting($staff, ['title' => 'Reunión de sector', 'folder' => $folder, 'consent' => true]);
		self::assertSame(201, $started['status'], json_encode($started['data']));
		$meeting = $started['data']['meeting']['id'];

		$off = self::ocs($admin, 'PUT', self::ESCRIBA, ['enabled' => false, 'groups' => []]);
		try {
			self::assertSame(200, $off['status'], json_encode($off['data']));
			self::assertFalse($off['data']['escriba']['enabled']);
			self::assertFalse(self::ocs($admin, 'GET', self::SETTINGS)['data']['escriba']['enabled']);
			self::assertFalse(self::ocs($staff, 'GET', '/apps/ia/api/v1/me')['data']['escriba']);
			self::assertRefused($staff, $folder, $meeting);
			self::assertSame('info', self::setupCheck(self::ESCRIBA_CHECK));
		} finally {
			self::ocs($admin, 'PUT', self::ESCRIBA, ['enabled' => true, 'groups' => []]);
		}
		self::assertTrue(self::ocs($staff, 'GET', '/apps/ia/api/v1/me')['data']['escriba']);
		self::assertSame([$meeting], array_column(self::ocs($staff, 'GET', self::MEETINGS)['data']['meetings'], 'id'));
		self::assertSame('recording', self::meeting($staff, $meeting)['state']);
	}

	public function testEscribaVirtualLimitedToGroupsIsTheirMembersAlone(): void {
		$admin = self::admin();
		$member = self::person();
		$outsider = self::person();
		$secretaries = self::group($member);
		$other = self::group($member, $outsider);
		$limited = self::ocs($admin, 'PUT', self::ESCRIBA, ['enabled' => true, 'groups' => [$secretaries]]);
		try {
			self::assertSame(200, $limited['status'], json_encode($limited['data']));
			self::assertSame([$secretaries], array_column($limited['data']['escriba']['groups'], 'id'));
			self::assertSame([$secretaries], array_column(self::ocs($admin, 'GET', self::SETTINGS)['data']['escriba']['groups'], 'id'));

			self::assertTrue(self::ocs($member, 'GET', '/apps/ia/api/v1/me')['data']['escriba']);
			$folder = self::folder($member, 'Actas del equipo');
			$started = self::startMeeting($member, ['title' => 'Reunión de sector', 'folder' => $folder, 'consent' => true]);
			self::assertSame(201, $started['status'], json_encode($started['data']));

			self::assertFalse(self::ocs($outsider, 'GET', '/apps/ia/api/v1/me')['data']['escriba'], 'a group of theirs that is not one of the chosen counts');
			self::assertRefused($outsider, self::folder($outsider, 'Actas del equipo'), $started['data']['meeting']['id']);

			self::occ('group:removeuser', $secretaries, $member);
			self::assertFalse(self::ocs($member, 'GET', '/apps/ia/api/v1/me')['data']['escriba'], 'a member who left the group keeps «Escriba Virtual»');
			self::assertSame(403, self::endMeeting($member, $started['data']['meeting']['id'])['status']);
		} finally {
			self::ocs($admin, 'PUT', self::ESCRIBA, ['enabled' => true, 'groups' => []]);
		}
		self::assertTrue(self::ocs($outsider, 'GET', '/apps/ia/api/v1/me')['data']['escriba']);
	}

	public function testAnUnknownGroupOrAMalformedHourIsRefused(): void {
		$admin = self::admin();
		foreach ([
			['editorGroups' => ['no-such-group-' . bin2hex(random_bytes(4))], 'offHours' => ['start' => '22:00', 'end' => '06:00']],
			['editorGroups' => [], 'offHours' => ['start' => '25:00', 'end' => '06:00']],
			['editorGroups' => [], 'offHours' => ['start' => '22:00', 'end' => '22:00']],
		] as $settings) {
			$answer = self::ocs($admin, 'PUT', self::SETTINGS, $settings);
			self::assertSame(422, $answer['status'], json_encode($settings));
			self::assertNotSame('', trim($answer['data']['message']));
		}
		$unknown = 'no-such-group-' . bin2hex(random_bytes(4));
		$answer = self::ocs($admin, 'PUT', self::ESCRIBA, ['enabled' => true, 'groups' => [self::group(), $unknown]]);
		self::assertSame(422, $answer['status']);
		self::assertStringContainsString($unknown, $answer['data']['message']);
		self::assertSame([], self::ocs($admin, 'GET', self::SETTINGS)['data']['escriba']['groups'], 'a refused save keeps nothing');
	}

	/**
	 * Every «Escriba Virtual» route $person calls answers 403 with a reason: listing, starting, reading,
	 * pausing, resuming, the heartbeat, «Continuar grabación» and ending a Meeting, uploading a Piece and hearing it,
	 * «Rehacer acta» and «Finalizar».
	 */
	private static function assertRefused(string $person, int $folder, int $meeting): void {
		$audio = (string)file_get_contents(__DIR__ . '/fixtures/pregunta-chilena.wav');
		$listened = self::pieceAudio($person, $meeting, 0);
		foreach ([
			'list' => self::ocs($person, 'GET', self::MEETINGS),
			'start' => self::startMeeting($person, ['title' => 'Reunión de sector', 'folder' => $folder, 'consent' => true]),
			'read' => self::ocs($person, 'GET', self::MEETINGS . "/$meeting"),
			'pause' => self::pauseMeeting($person, $meeting),
			'resume' => self::resumeMeeting($person, $meeting),
			'heartbeat' => self::heartbeat($person, $meeting),
			'continue' => self::continueMeeting($person, $meeting),
			'end' => self::endMeeting($person, $meeting),
			'piece' => self::putPiece($person, $meeting, 0, 0, 7_080, $audio),
			'listen' => ['status' => $listened[0], 'data' => json_decode($listened[1], true)['ocs']['data'] ?? null],
			'redo' => self::redo($person, $meeting),
			'finalize' => self::finalize($person, $meeting),
		] as $route => $answer) {
			self::assertSame(403, $answer['status'], "$route: " . json_encode($answer['data']));
			self::assertNotSame('', trim($answer['data']['message']), $route);
		}
	}

	public function testTestsSetOffHoursToCoverTheRun(): void {
		$hours = self::offHoursNow();
		self::assertSame($hours, self::ocs(self::admin(), 'GET', self::SETTINGS)['data']['offHours']);
	}
}
