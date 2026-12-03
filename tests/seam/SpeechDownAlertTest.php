<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Tests\Seam;

use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\Group;

/**
 * The Speech model down (APS-Conecta/ia#65), with its container stopped (`make test-seam`'s
 * speech-down group), as ModelDownAlertTest stops Ollama. A Piece sent meanwhile fails. Each tick,
 * and TaskProcessing's worker after it, runs at a minute of a clock moved on (libfaketime): the
 * Speech model is down from the first failed check of Health's probe, and once it has been down
 * half an hour the admins are told once; the Model, which answers, is not marked down. With
 * «Escriba Virtual» turned off, the Speech model is neither probed nor shown down. That the time
 * a server is stopped doesn't count is ModelDownAlertTest's: both models share that code.
 */
#[Group('speech-down')]
final class SpeechDownAlertTest extends SeamTestCase {
	private const ALERT = 'El modelo de voz de «IA» no responde';
	private const MODEL_ALERT = 'El modelo de «IA» no responde';

	private static string $admin;

	public static function setUpBeforeClass(): void {
		self::$admin = self::admin();
	}

	public function testAPieceSentWhileTheSpeechModelIsDownFails(): void {
		$secretary = self::person();
		$started = self::startMeeting($secretary, ['title' => 'Reunión de sector', 'folder' => self::folder($secretary, 'Actas'), 'consent' => true]);
		self::assertSame(201, $started['status'], json_encode($started['data']));
		$meeting = $started['data']['meeting']['id'];
		self::assertSame(201, self::putPiece($secretary, $meeting, 0, 0, 7_080, (string)file_get_contents(__DIR__ . '/fixtures/pregunta-chilena.wav'))['status']);
		$piece = self::transcribed($secretary, $meeting, 0);
		self::assertSame('failed', $piece['state']);
		self::assertNull($piece['text']);
	}

	public function testTheFirstFailedCheckMarksTheSpeechModelDownAndTellsNobody(): void {
		// Over half an hour after its last answer: a probe goes out, and fails; the next tick takes that failed check.
		self::later(31);
		self::later(35);
		$speech = self::health(self::$admin, 'speech');
		self::assertSame('down', $speech['state']);
		self::assertTrue($speech['provider'], 'a provider still takes its tasks');
		self::assertFalse($speech['alerted']);
		self::assertSame([], self::notified(self::$admin, self::ALERT));
		self::assertSame('up', self::health(self::$admin, 'model')['state'], 'the Model answers');
	}

	#[Depends('testTheFirstFailedCheckMarksTheSpeechModelDownAndTellsNobody')]
	public function testDownHalfAnHourTheAdminsAreToldOnce(): void {
		// Ticks less than Health::GAP (15 minutes) apart, so that none reads as a stopped server.
		self::later(48);
		self::later(62);
		self::later(64);
		self::assertFalse(self::health(self::$admin, 'speech')['alerted'], '29 minutes since the first failed check');
		self::later(66);
		self::assertTrue(self::health(self::$admin, 'speech')['alerted'], '31 minutes since the first failed check');
		self::assertCount(1, self::notified(self::$admin, self::ALERT));
		self::later(70);
		self::assertCount(1, self::notified(self::$admin, self::ALERT), 'told once, however many ticks');
		self::assertSame([], self::notified(self::$admin, self::MODEL_ALERT), 'the Model\'s alert is its own');
	}

	#[Depends('testDownHalfAnHourTheAdminsAreToldOnce')]
	public function testWithEscribaVirtualTurnedOffTheSpeechModelIsNotProbed(): void {
		self::occ('config:app:set', 'ia', 'escriba_enabled', '--value=false', '--type=boolean');
		try {
			self::later(72);
			$speech = self::health(self::$admin, 'speech');
		} finally {
			self::occ('config:app:delete', 'ia', 'escriba_enabled');
		}
		self::assertNotSame('down', $speech['state']);
		self::assertFalse($speech['alerted']);
	}
}
