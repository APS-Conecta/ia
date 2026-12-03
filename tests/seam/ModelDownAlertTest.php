<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Tests\Seam;

use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\Group;

/**
 * The model-down alert (APS-Conecta/ia#8), with Ollama stopped (`make test-seam`'s model-down
 * group). Each tick, and TaskProcessing's worker after it, runs at a minute of a clock moved on
 * (libfaketime), as on the server's own clock: the Model is down from the first failed check, and
 * once it has been down half an hour the admins are told once and the setup check warns. The time
 * a server is stopped, as the nightly backup stops it, doesn't count. The speech-down group's moved
 * ticks run before this one and leave the Model's last answer later than this class's first ticks,
 * as a clock gone back would: a probe goes out all the same.
 */
#[Group('model-down')]
final class ModelDownAlertTest extends SeamTestCase {
	private const ALERT = 'El modelo de «IA» no responde';

	private static string $admin;

	public static function setUpBeforeClass(): void {
		self::$admin = self::admin();
	}

	public function testTheFirstFailedCheckMarksTheModelDownAndTellsNobody(): int {
		// Its last answer is later than now (SpeechDownAlertTest's moved ticks): a probe goes out, and fails.
		self::later(31);
		self::later(35);
		$model = self::health(self::$admin, 'model');
		self::assertSame('down', $model['state']);
		self::assertFalse($model['alerted']);
		self::assertSame([], self::notified(self::$admin, self::ALERT));
		self::assertSame('info', self::setupCheck());
		return $model['since'];
	}

	#[Depends('testTheFirstFailedCheckMarksTheModelDownAndTellsNobody')]
	public function testTheTimeAServerIsStoppedDoesNotCount(int $since): void {
		self::later(45);
		// 40 minutes without a tick, as during the nightly backup.
		self::later(85);
		$model = self::health(self::$admin, 'model');
		self::assertSame('down', $model['state']);
		self::assertEqualsWithDelta($since + 40 * 60, $model['since'], 30, 'the time it went down moved on by the stop');
		self::assertFalse($model['alerted'], '50 minutes since the first failed check, 10 of them with the server running');
		self::assertSame([], self::notified(self::$admin, self::ALERT));
	}

	#[Depends('testTheTimeAServerIsStoppedDoesNotCount')]
	public function testDownHalfAnHourTheAdminsAreToldOnceAndTheSetupCheckWarns(): void {
		self::later(95);
		self::assertFalse(self::health(self::$admin, 'model')['alerted'], '20 minutes counted');
		self::later(106);
		self::assertTrue(self::health(self::$admin, 'model')['alerted']);
		self::assertCount(1, self::notified(self::$admin, self::ALERT));
		self::assertSame('warning', self::setupCheck());
		self::later(111);
		self::assertCount(1, self::notified(self::$admin, self::ALERT), 'told once, however many ticks');
	}
}
