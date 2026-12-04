<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Settings;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use OCA\Ia\AppInfo\Application;
use OCA\Ia\Refused;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IGroupManager;

/**
 * What the admin sets on the «IA» page (gestion-aio#162, Limits): the Editor groups, Off hours,
 * and whether «Escriba Virtual» is on and for which groups (spec ia#53), read from the app config
 * on every call, so a change counts at once.
 */
class Settings {
	/** Off hours until an admin changes them: 22:00 to 06:00, in the server's timezone. */
	private const OFF_HOURS = ['start' => '22:00', 'end' => '06:00'];

	private const GROUPS = 'editor_groups';
	/** The establishment's Cargo list: an array-typed key of the Cargo groups' ids, written by «IA local» (gestion-aio#167). */
	private const CARGOS = 'cargos';
	private const HOURS = 'off_hours';
	private const ESCRIBA_ENABLED = 'escriba_enabled';
	private const ESCRIBA_GROUPS = 'escriba_groups';
	private const HH_MM = '/^([01]\d|2[0-3]):[0-5]\d$/';

	public function __construct(
		private IAppConfig $appConfig,
		private IConfig $config,
		private IGroupManager $groups,
	) {
	}

	/** @return list<string> the Editor groups' ids, of groups that still exist */
	public function editorGroups(): array {
		return array_values(array_filter($this->appConfig->getValueArray(Application::APP_ID, self::GROUPS), $this->groups->groupExists(...)));
	}

	/** Whether «Escriba Virtual» is on: it is until an admin turns it off. */
	public function escribaEnabled(): bool {
		return $this->appConfig->getValueBool(Application::APP_ID, self::ESCRIBA_ENABLED, true);
	}

	/** @return list<string> the ids of the groups «Escriba Virtual» is limited to, as the admin saved them; none is all staff */
	public function escribaGroups(): array {
		return array_values($this->appConfig->getValueArray(Application::APP_ID, self::ESCRIBA_GROUPS));
	}

	/** @return array{start: string, end: string} */
	public function offHours(): array {
		return $this->appConfig->getValueArray(Application::APP_ID, self::HOURS) + self::OFF_HOURS;
	}

	/**
	 * Whether $now falls in Off hours, read in the server's timezone; a window may cross midnight.
	 * Read afresh: the TaskProcessing worker, which asks a Run's next step, keeps app config from
	 * its start.
	 */
	public function isOffHours(DateTimeInterface $now): bool {
		$this->appConfig->clearCache();
		['start' => $start, 'end' => $end] = $this->offHours();
		$time = DateTimeImmutable::createFromInterface($now)->setTimezone(new DateTimeZone($this->timezone()))->format('H:i');
		return $start < $end ? $start <= $time && $time < $end : $time >= $start || $time < $end;
	}

	/**
	 * When the last Off hours that ended at $now or before ended, as a Unix time, read in the
	 * server's timezone: today's end, or yesterday's while today's is still ahead.
	 */
	public function offHoursEnded(DateTimeInterface $now): int {
		[$hour, $minute] = array_map(intval(...), explode(':', $this->offHours()['end']));
		$local = DateTimeImmutable::createFromInterface($now)->setTimezone(new DateTimeZone($this->timezone()));
		$ended = $local->setTime($hour, $minute);
		return ($ended > $local ? $ended->modify('-1 day') : $ended)->getTimestamp();
	}

	/**
	 * The date (Y-m-d) on which the Off hours that hold $now, or come next, end: the date an
	 * Edition written in them is for.
	 */
	public function offHoursDate(DateTimeInterface $now): string {
		['start' => $start, 'end' => $end] = $this->offHours();
		$local = DateTimeImmutable::createFromInterface($now)->setTimezone(new DateTimeZone($this->timezone()));
		$time = $local->format('H:i');
		$crosses = $start > $end;
		if ($this->isOffHours($now)) {
			return ($crosses && $time >= $start ? $local->modify('+1 day') : $local)->format('Y-m-d');
		}
		// The next ones start today, or tomorrow once today's start has passed.
		$starts = $time < $start ? $local : $local->modify('+1 day');
		return ($crosses ? $starts->modify('+1 day') : $starts)->format('Y-m-d');
	}

	/**
	 * @return array<string, string> the establishment's Cargos, the only ones a Reading may name:
	 *                               each Cargo group's name by its id, of groups that exist; read afresh, as isOffHours
	 */
	public function cargos(): array {
		$this->appConfig->clearCache();
		$cargos = [];
		foreach ($this->appConfig->getValueArray(Application::APP_ID, self::CARGOS) as $id) {
			$group = is_string($id) ? $this->groups->get($id) : null;
			if ($group !== null) {
				$cargos[$id] = $group->getDisplayName();
			}
		}
		return $cargos;
	}

	/** The timezone Off hours are read in: the server's, which the suite sets to the centre's. */
	public function timezone(): string {
		return $this->config->getSystemValueString('default_timezone', 'UTC') ?: 'UTC';
	}

	/**
	 * Saves the page as the request sends it, checked here alone.
	 *
	 * @param array<mixed> $editorGroups
	 * @param array<mixed> $offHours
	 * @throws Refused when a group doesn't exist or an hour isn't one
	 */
	public function save(array $editorGroups, array $offHours): void {
		$this->existing($editorGroups);
		$start = $offHours['start'] ?? null;
		$end = $offHours['end'] ?? null;
		if (!is_string($start) || !is_string($end) || preg_match(self::HH_MM, $start) !== 1 || preg_match(self::HH_MM, $end) !== 1) {
			throw new Refused('Escribe las horas como HH:MM, de 00:00 a 23:59.');
		}
		if ($start === $end) {
			throw new Refused('El fuera de horario debe empezar y terminar a horas distintas.');
		}
		$this->appConfig->setValueArray(Application::APP_ID, self::GROUPS, array_values(array_unique($editorGroups)));
		$this->appConfig->setValueArray(Application::APP_ID, self::HOURS, ['start' => $start, 'end' => $end]);
	}

	/**
	 * Saves «Escriba Virtual»'s section: on or off, and the groups it is limited to (none: all staff).
	 *
	 * @param array<mixed> $groups
	 * @throws Refused when a group doesn't exist
	 */
	public function saveEscriba(bool $enabled, array $groups): void {
		$this->existing($groups);
		$this->appConfig->setValueBool(Application::APP_ID, self::ESCRIBA_ENABLED, $enabled);
		$this->appConfig->setValueArray(Application::APP_ID, self::ESCRIBA_GROUPS, array_values(array_unique($groups)));
	}

	/**
	 * @param array<mixed> $groups
	 * @throws Refused naming the first of $groups that isn't a group that exists
	 */
	private function existing(array $groups): void {
		foreach ($groups as $group) {
			if (!is_string($group) || !$this->groups->groupExists($group)) {
				throw new Refused('No existe el grupo «' . (is_string($group) ? $group : json_encode($group)) . '».');
			}
		}
	}
}
