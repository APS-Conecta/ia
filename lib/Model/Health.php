<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Model;

use OCA\Ia\Access\Access;
use OCA\Ia\AppInfo\Application;
use OCA\Ia\Escriba\Recordings;
use OCA\Ia\ResponseDefinitions;
use OCA\Ia\Settings\Settings;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\Notification\IManager;
use Throwable;

/**
 * Whether the Model and the Speech model answer (gestion-aio#162 and spec ia#53, «Estado» and the
 * model-down alert), found out through TaskProcessing like everything else «IA» asks (gestion-aio
 * ADR 0005), and whether the disk that holds the Recordings runs low.
 *
 * Each tick takes the outcome of each model's probe once it has one: that is a check. The Model's
 * probe is a one-word ask, the Speech model's a second of silence (Recordings::probeAudio). A probe
 * still waiting in TaskProcessing's queue, however long, has none yet (ModelGateway::outcome). A new
 * probe goes out when the model's last answer is older than EVERY or later than now (the clock went
 * back), on every tick while it is down, and when an Answer waits for the Model (ask). A model is
 * down from its first failed check. When it has been down ALERT, the admins get one notification, and
 * for the Model the setup check warns, until it answers again. A tick more than GAP after the previous one means the server itself was
 * stopped (the nightly backup stops it): that time doesn't count, so the time each model went down
 * moves on by it. While no provider takes the Speech model's tasks or «Escriba Virtual» is off, the
 * Speech model is not probed and is not down.
 *
 * It also says when the Runs pause for the nightly backup, which stops the Engine and Nextcloud
 * (paused): from PAUSE before the backup's time to PAUSE after it, and an Off-hours Run until the
 * Model has answered since, however long the backup takes. A new probe goes out on the first tick
 * after those PAUSE seconds.
 *
 * Each tick also reads the free space on the Recordings' disk: the admins get one notification when
 * it falls under LOW_FREE, and one more each time it falls under it again. The same goes for a Model
 * in use that left the suite's Model list.
 *
 * Its state is a few app config values, so that it survives a restart.
 *
 * @psalm-import-type IaModelHealth from ResponseDefinitions
 */
class Health {
	/** Seconds between probes while a model answers. */
	private const EVERY = 30 * 60;
	/** Seconds a model is down, from the first failed check, before the admins are told: the model-down alert. */
	public const ALERT = 30 * 60;
	/** Seconds between two ticks that mean the server was stopped in between. */
	private const GAP = 15 * 60;
	/**
	 * Seconds no Run starts before the nightly backup's time, so that a step under way ends in time, and
	 * after it, as the suite's nightly job may wait for its own containers before it stops the server.
	 * shortcut: an attempt asked after that and cut by a later stop of the same night is counted; if that
	 * shows, have the suite say when it stops.
	 */
	private const PAUSE = ModelGateway::STUCK;
	/** Bytes free on the Recordings' disk under which the admins are told. */
	public const LOW_FREE = 5 * 1024 ** 3;

	/** Each model Health checks, as «Estado» names it, with the prefix of its app config keys. */
	private const WATCHED = ['model' => 'health_', 'speech' => 'speech_'];

	private const TICKED_KEY = 'health_ticked';
	private const PROBE = 'probe';
	private const DOWN = 'down';
	private const ANSWERED = 'answered';
	private const ALERTED = 'alerted';
	private const DISK_LOW_KEY = 'disk_low';
	private const OFF_LIST_KEY = 'off_list';

	public function __construct(
		private ModelGateway $model,
		private Recordings $recordings,
		private IAppConfig $config,
		private Access $access,
		private Settings $settings,
		private IManager $notifications,
		private ITimeFactory $time,
	) {
	}

	/** One tick's check. */
	public function check(): void {
		$now = $this->time->getTime();
		$ticked = $this->int(self::TICKED_KEY);
		$this->config->setValueInt(Application::APP_ID, self::TICKED_KEY, $now, true);
		foreach (self::WATCHED as $watched => $prefix) {
			$this->checkOne($watched, $prefix, $now, $ticked);
		}
		$free = $this->recordings->space()['free'];
		$this->tellOnce(self::DISK_LOW_KEY, $free !== null && $free < self::LOW_FREE, 'disk', 'low');
		$this->tellOnce(self::OFF_LIST_KEY, $this->settings->modelOffList(), 'model', 'off_list');
	}

	/** The probes it waits for. @return list<int> */
	public function awaited(): array {
		return array_values(array_filter(array_map(fn (string $prefix): int => $this->int($prefix . self::PROBE), array_values(self::WATCHED))));
	}

	/**
	 * @param 'model'|'speech' $watched the Model or the Speech model
	 * @return IaModelHealth
	 */
	public function status(string $watched): array {
		$prefix = self::WATCHED[$watched];
		$down = $this->int($prefix . self::DOWN);
		$answered = $this->int($prefix . self::ANSWERED);
		return [
			'state' => $down !== 0 ? 'down' : ($answered !== 0 ? 'up' : 'unknown'),
			'since' => $down !== 0 ? $down : null,
			'answered' => $answered !== 0 ? $answered : null,
			'alerted' => $this->config->getValueBool(Application::APP_ID, $prefix . self::ALERTED, false, true),
			'provider' => $watched === 'model' ? $this->model->available() : $this->model->speechAvailable(),
		];
	}

	/** Whether no Run may start now, for the nightly backup; an Off-hours Run ($offHours) also waits for the Model's first answer after it. */
	public function paused(bool $offHours): bool {
		$over = $this->pauseOver();
		return $this->time->getTime() < $over || ($offHours && $this->int(self::WATCHED['model'] . self::ANSWERED) < $over);
	}

	/** Whether the nightly backup explains that a step asked at $asked failed now: its pause began since. */
	public function interrupted(int $asked): bool {
		return $asked < $this->pauseOver();
	}

	/** When the last pause that began is over, PAUSE after its backup; 0 on a server without a backup time. */
	private function pauseOver(): int {
		$backup = $this->settings->backupBy($this->time->getTime() + self::PAUSE);
		return $backup === null ? 0 : $backup + self::PAUSE;
	}

	private function checkOne(string $watched, string $prefix, int $now, int $ticked): void {
		if ($watched === 'speech' && (!$this->model->speechAvailable() || !$this->settings->escribaEnabled())) {
			$this->config->setValueInt(Application::APP_ID, $prefix . self::DOWN, 0, true);
			$this->config->setValueBool(Application::APP_ID, $prefix . self::ALERTED, false, true);
			return;
		}
		$down = $this->int($prefix . self::DOWN);
		if ($down !== 0 && $ticked !== 0 && ($now - $ticked > self::GAP || $now < $ticked)) {
			// The server was stopped since the last tick: that time doesn't count. A clock gone back starts the count again.
			$this->config->setValueInt(Application::APP_ID, $prefix . self::DOWN, $now < $ticked ? $now : $down + $now - $ticked, true);
		}
		$probe = $this->int($prefix . self::PROBE);
		if ($probe !== 0) {
			$task = $this->model->outcome($probe);
			if ($task === null) {
				return;
			}
			if ($task !== false) {
				$this->model->forget($task);
			}
			$this->config->setValueInt(Application::APP_ID, $prefix . self::PROBE, 0, true);
			// An answer counts from when it came: this tick may be the first one after the backup.
			$this->record($watched, $prefix, $task !== false, $task === false ? $now : min($now, $task->getEndedAt() ?? $now));
		}
		// An answer later than now means the clock went back, and one from before the last backup's pause
		// ended says nothing of now: no reason to wait.
		$answered = $this->int($prefix . self::ANSWERED);
		$over = $this->pauseOver();
		if ($this->int($prefix . self::DOWN) === 0 && $now >= $answered && $now - $answered < self::EVERY && ($answered >= $over || $now < $over)) {
			return;
		}
		$this->probe($watched, $prefix, $now);
	}

	/** Has the Model checked now, by a probe whose outcome the next tick takes, unless one is under way. */
	public function ask(): void {
		if ($this->int(self::WATCHED['model'] . self::PROBE) === 0) {
			$this->probe('model', self::WATCHED['model'], $this->time->getTime());
		}
	}

	private function probe(string $watched, string $prefix, int $now): void {
		try {
			$this->config->setValueInt(Application::APP_ID, $prefix . self::PROBE, $watched === 'model' ? $this->model->probe() : $this->model->probeSpeech($this->recordings->probeAudio()), true);
		} catch (Throwable) {
			// No provider takes the probe's task type, or TaskProcessing refused the probe: a failed check too.
			$this->record($watched, $prefix, false, $now);
		}
	}

	private function record(string $watched, string $prefix, bool $answered, int $now): void {
		if ($answered) {
			$this->config->setValueInt(Application::APP_ID, $prefix . self::ANSWERED, $now, true);
			$this->config->setValueInt(Application::APP_ID, $prefix . self::DOWN, 0, true);
			$this->config->setValueBool(Application::APP_ID, $prefix . self::ALERTED, false, true);
			return;
		}
		$down = $this->int($prefix . self::DOWN);
		if ($down === 0) {
			$this->config->setValueInt(Application::APP_ID, $prefix . self::DOWN, $now, true);
		} elseif ($now - $down >= self::ALERT && !$this->config->getValueBool(Application::APP_ID, $prefix . self::ALERTED, false, true)) {
			$this->config->setValueBool(Application::APP_ID, $prefix . self::ALERTED, true, true);
			$this->tell($watched, 'down');
		}
	}

	/** Tells the admins that $what happened to $object, once each time $holds turns true; $key keeps what it was. */
	private function tellOnce(string $key, bool $holds, string $object, string $what): void {
		if ($holds === $this->config->getValueBool(Application::APP_ID, $key, false, true)) {
			return;
		}
		$this->config->setValueBool(Application::APP_ID, $key, $holds, true);
		if ($holds) {
			$this->tell($object, $what);
		}
	}

	/** Notifies every admin of what happened to $object: the subject is "{$object}_{$what}". */
	private function tell(string $object, string $what): void {
		foreach ($this->access->members('admin') as $admin) {
			$this->notifications->notify($this->notifications->createNotification()
				->setApp(Application::APP_ID)
				->setUser($admin->getUID())
				->setDateTime($this->time->getDateTime())
				->setObject($object, $what)
				->setSubject("{$object}_{$what}"));
		}
	}

	private function int(string $key): int {
		return $this->config->getValueInt(Application::APP_ID, $key, 0, true);
	}
}
