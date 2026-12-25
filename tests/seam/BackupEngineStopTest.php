<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Tests\Seam;

use PHPUnit\Framework\Attributes\Group;

/**
 * A Run whose task fails because the nightly backup stopped the Engine (APS-Conecta/ia#135), with
 * Ollama stopped (`make test-seam`'s model-down group): that attempt is not counted, and the ones
 * before and after it are. The ticks and TaskProcessing's worker run on a moved clock (libfaketime).
 */
#[Group('model-down')]
final class BackupEngineStopTest extends SeamTestCase {
	public function testAnAttemptThatFailsAsTheBackupStopsTheEngineIsNotCounted(): void {
		self::offHoursLater();
		$start = intdiv(time(), 60) * 60;
		// Paused while it is asked for, so that its first attempt is a tick's.
		self::backupTime(gmdate('H:i', $start));
		$owner = self::person();
		$fileId = self::upload($owner, 'curacion.txt', (string)file_get_contents(__DIR__ . '/fixtures/curacion-corto.txt'));
		$id = self::ocs($owner, 'POST', '/apps/ia/api/v1/reviews', ['fileId' => $fileId])['data']['review']['id'];
		self::tickAt($start + 20 * 60);
		self::failTask($start + 20 * 60);
		self::tickAt($start + 25 * 60);
		self::failTask($start + 25 * 60);
		self::assertSame('waiting', self::state($owner, $id), 'two attempts failed');

		$backup = $start + 60 * 60;
		self::backupTime(gmdate('H:i', $backup));
		self::tickAt($backup - 21 * 60);
		self::failTask($backup);
		self::assertSame('waiting', self::state($owner, $id), 'a third one counted would fail it');

		self::tickAt($backup + 20 * 60);
		self::failTask($backup + 20 * 60);
		self::assertSame('failed', self::state($owner, $id), 'the first attempt after the backup counts');
		// The last probe ends here, not at its moved time.
		self::workAt($backup + 20 * 60);
	}

	/** TaskProcessing's worker at the Unix time $time until it has tried the Run's one task: a health probe may stand before it. */
	private static function failTask(int $time): void {
		self::assertCount(1, self::tasks(), 'the Run was asked');
		for ($run = 0; $run < 5 && self::tasks() !== []; $run++) {
			self::workAt($time);
		}
		self::assertSame([], self::tasks(), 'its task failed');
	}
}
