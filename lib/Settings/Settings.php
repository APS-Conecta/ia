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
 * What the admin sets in «Configuración» (gestion-aio#162, Limits): the Editor groups, Off hours,
 * the Model, and whether «Escriba Virtual» (spec ia#53) and «Buscar en documentos» (spec ia#208) are on and for
 * which groups, read from the app config on every call, so a change counts at once.
 */
class Settings {
	/** What the suite adds to the tag of the Model it builds with the server's CPUs. */
	public const BUILT = '-aps';
	private const CONNECTOR = 'integration_openai';
	/** Off hours until an admin changes them: 22:00 to 06:00, in the server's timezone. */
	private const OFF_HOURS = ['start' => '22:00', 'end' => '06:00'];

	private const GROUPS = 'editor_groups';
	/** The id of the preset Bulletin `occ ia:bulletin:preset` made last, whatever its Editors name it. */
	private const PRESET = 'preset_bulletin';
	/** The establishment's Cargo list: an array-typed key of the Cargo groups' ids, written by «IA local» (gestion-aio#167). */
	private const CARGOS = 'cargos';
	/** The teams the installer lists, each `{id, kind, name, folder, jefatura}` (spec ia#160). */
	private const ESCRIBA_TEAMS = 'escriba_teams';
	private const TEAM_FIELDS = ['id', 'kind', 'name', 'folder', 'jefatura'];
	/** What a team's `kind` is. */
	private const TEAM_KINDS = ['sector', 'programa', 'unidad', 'equipo'];
	/** The ids of the groups whose members manage every Destination and change who uses «IA», written by the installer. */
	private const ESCRIBA_MANAGERS = 'escriba_managers';
	/** The ids of the teams whose Destination «IA» has created once, so a removed one stays removed. */
	private const TEAMS_SEEN = 'escriba_teams_seen';
	/** The «IA» contract's keys «Modelo» reads (gestion-aio's CONTEXT.md), written by the installer at every run; a server may have none yet. */
	private const ENGINE_URL = 'engine_url';
	private const MODELS = 'models';
	private const OFF_LIST_MODEL = 'off_list_model';
	private const GPU_VENDOR = 'gpu_vendor';
	private const HOURS = 'off_hours';
	/** The «IA» contract's address of the suite's reader. */
	private const READER_URL = 'reader_url';
	/** The «IA» contract's embedding model: the Engine's `url` and the `model`'s tag, or nothing where the suite runs none. */
	private const EMBEDDINGS = 'embeddings';
	/** The «IA» contract's place for the embedding model: `cpu`, or empty where the Engine decides. */
	private const EMBEDDINGS_DEVICE = 'embeddings_device';
	/** The suite's full-text search app, which holds Elasticsearch's address. */
	private const FULL_TEXT = 'fulltextsearch_elasticsearch';
	/** The «IA» contract's time of the suite's nightly backup, HH:MM in UTC, written by the installer once the install is done. */
	private const BACKUP_TIME = 'backup_time';
	/** The ids of the groups that use «IA», which the installer writes once (CONTEXT.md) and saveIaGroups changes; a server may have none yet. */
	private const IA_GROUPS = 'ia_groups';
	private const ESCRIBA_ENABLED = 'escriba_enabled';
	private const ESCRIBA_GROUPS = 'escriba_groups';
	private const SEARCH_ENABLED = 'search_enabled';
	private const SEARCH_GROUPS = 'search_groups';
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

	/**
	 * Makes $group an Editor group too, beside those the admin chose.
	 *
	 * @throws Refused when it doesn't exist
	 */
	public function addEditorGroup(string $group): void {
		$this->existing([$group]);
		$groups = $this->appConfig->getValueArray(Application::APP_ID, self::GROUPS);
		$this->appConfig->setValueArray(Application::APP_ID, self::GROUPS, array_values(array_unique([...$groups, $group])));
	}

	/** The preset Bulletin's id, 0 when none was made; its Editors may have deleted it since. */
	public function preset(): int {
		return $this->appConfig->getValueInt(Application::APP_ID, self::PRESET);
	}

	public function setPreset(int $id): void {
		$this->appConfig->setValueInt(Application::APP_ID, self::PRESET, $id);
	}

	/** @return ?list<string> the ids of the groups that use «IA» beside Nextcloud's admins; null while nobody gave the list, which is not an empty one */
	public function iaGroups(): ?array {
		return $this->appConfig->hasKey(Application::APP_ID, self::IA_GROUPS) ? array_values($this->appConfig->getValueArray(Application::APP_ID, self::IA_GROUPS)) : null;
	}

	/** Whether «Escriba Virtual» is on: it is until an admin turns it off. */
	public function escribaEnabled(): bool {
		return $this->appConfig->getValueBool(Application::APP_ID, self::ESCRIBA_ENABLED, true);
	}

	/** @return list<string> the ids of the groups «Escriba Virtual» is limited to, as the admin saved them; none is everyone who uses «IA» */
	public function escribaGroups(): array {
		return array_values($this->appConfig->getValueArray(Application::APP_ID, self::ESCRIBA_GROUPS));
	}

	/** Whether «Buscar en documentos» is on: it is until an administrator turns it off. */
	public function searchEnabled(): bool {
		return $this->appConfig->getValueBool(Application::APP_ID, self::SEARCH_ENABLED, true);
	}

	/** @return list<string> the ids of the groups «Buscar en documentos» is limited to, as escribaGroups */
	public function searchGroups(): array {
		return array_values($this->appConfig->getValueArray(Application::APP_ID, self::SEARCH_GROUPS));
	}

	/**
	 * The names of the Model and the Speech model in use, as the connector is configured, read afresh
	 * and as it reads them; '' when unset. The Model's tag without the BUILT of the one the suite builds with
	 * the server's CPUs (APS-Conecta/ia#134).
	 *
	 * @return array{model: string, speech: string}
	 */
	public function models(): array {
		$this->appConfig->clearCache();
		return ['model' => (string)preg_replace('/' . self::BUILT . '$/', '', $this->connector('default_completion_model_id')), 'speech' => $this->connector('default_stt_model_id')];
	}

	/** Points the connector at the Model $model, with $extraParams, its own setting, or '' to clear the last one's. */
	public function useModel(string $model, string $extraParams): void {
		// The Model last: a failure before it leaves the old one in use.
		$this->appConfig->setValueString(self::CONNECTOR, 'llm_extra_params', $extraParams, lazy: true);
		$this->appConfig->setValueString(self::CONNECTOR, 'default_completion_model_id', $model, lazy: true);
	}

	/** The Engine's base address with its final slash, from the «IA» contract; '' on a server without one. */
	public function engineUrl(): string {
		return $this->appConfig->getValueString(Application::APP_ID, self::ENGINE_URL);
	}

	/** Whether the «IA» contract names a dedicated graphics card that the Engine is given. */
	public function hasGpu(): bool {
		return $this->appConfig->getValueString(Application::APP_ID, self::GPU_VENDOR) !== '';
	}

	/** The address of the suite's reader with its final slash, from the «IA» contract; '' on a server without one. */
	public function readerUrl(): string {
		return $this->appConfig->getValueString(Application::APP_ID, self::READER_URL);
	}

	/** @return ?array{url: string, model: string} the Engine that makes vectors and its embedding model, from the «IA» contract; null on a server without them */
	public function embeddings(): ?array {
		['url' => $url, 'model' => $model] = $this->appConfig->getValueArray(Application::APP_ID, self::EMBEDDINGS) + ['url' => '', 'model' => ''];
		return $url === '' || $model === '' ? null : ['url' => $url, 'model' => $model];
	}

	/** Whether the «IA» contract has the embedding model run on the processor, as where the graphics card has no room for it. */
	public function embedsOnProcessor(): bool {
		return $this->appConfig->getValueString(Application::APP_ID, self::EMBEDDINGS_DEVICE) === 'cpu';
	}

	/** Elasticsearch's address as the suite gave it to its full-text search, '' without one. It holds a password: never log, show or copy it. */
	public function elasticHost(): string {
		return $this->appConfig->getValueString(self::FULL_TEXT, 'elastic_host', lazy: true);
	}

	/**
	 * Whether the suite has its reader and Elasticsearch, as it says in the app config: neither is asked, and one that is
	 * down for a while still counts. AIO disables its search app where Elasticsearch is off, and leaves the address.
	 */
	public function searches(): bool {
		return $this->readerUrl() !== '' && $this->elasticHost() !== '' && $this->appConfig->getValueString(self::FULL_TEXT, 'enabled') !== 'no';
	}

	/**
	 * The Models this server offers, by tag, read afresh: the «IA» contract's, in its order. None
	 * without a contract, or while the connector points elsewhere than at the Engine, whose Models
	 * then answer nobody. An entry that lacks a field is left out.
	 *
	 * @return array<string, array{model: string, name: string, downloadGb: float, extraParams: string}>
	 */
	public function offeredModels(): array {
		$this->appConfig->clearCache();
		$engine = $this->engineUrl();
		if ($engine === '' || rtrim($this->connector('url'), '/') !== $engine . 'v1') {
			return [];
		}
		$models = [];
		foreach ($this->appConfig->getValueArray(Application::APP_ID, self::MODELS) as $entry) {
			['model' => $model, 'name' => $name, 'download_gb' => $gb, 'settings' => $settings] = (is_array($entry) ? $entry : []) + ['model' => null, 'name' => null, 'download_gb' => null, 'settings' => []];
			if (is_string($model) && is_string($name) && is_numeric($gb) && $gb > 0) {
				$models[$model] = ['model' => $model, 'name' => $name, 'downloadGb' => (float)$gb, 'extraParams' => (string)($settings['llm_extra_params'] ?? '')];
			}
		}
		return $models;
	}

	/** Whether the Model in use left the suite's Model list: the «IA» contract names it, and until its next run also after a switch away from it. */
	public function modelOffList(): bool {
		$model = $this->models()['model'];
		return $model !== '' && $model === $this->appConfig->getValueString(Application::APP_ID, self::OFF_LIST_MODEL);
	}

	private function connector(string $key): string {
		return $this->appConfig->getValueString(self::CONNECTOR, $key, lazy: true);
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
	 * When the suite's last nightly backup due at $time or before was due, both Unix times, read afresh as
	 * isOffHours; null on a server whose contract gives no time.
	 */
	public function backupBy(int $time): ?int {
		$this->appConfig->clearCache();
		$at = $this->appConfig->getValueString(Application::APP_ID, self::BACKUP_TIME);
		if (preg_match(self::HH_MM, $at) !== 1) {
			return null;
		}
		$backup = (new DateTimeImmutable("@$time"))->setTime(...array_map(intval(...), explode(':', $at)))->getTimestamp();
		// In UTC every day lasts the same.
		return $backup > $time ? $backup - 24 * 60 * 60 : $backup;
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

	/**
	 * The installer's teams by id, read afresh as cargos(), so a changed jefatura counts at once; an
	 * entry that lacks a field or has an unknown kind is left out.
	 *
	 * @return array<string, array{id: string, kind: string, name: string, folder: string, jefatura: string}>
	 */
	public function escribaTeams(): array {
		$this->appConfig->clearCache();
		$teams = [];
		foreach ($this->appConfig->getValueArray(Application::APP_ID, self::ESCRIBA_TEAMS) as $team) {
			$team = is_array($team) ? array_intersect_key($team, array_flip(self::TEAM_FIELDS)) : [];
			if (count(array_filter($team, is_string(...))) === count(self::TEAM_FIELDS) && in_array($team['kind'], self::TEAM_KINDS, true)) {
				$teams[$team['id']] = $team;
			}
		}
		return $teams;
	}

	/** @return list<string> the ids of the groups of Dirección and Subdirección, whose members manage every Destination and change who uses «IA», read afresh */
	public function escribaManagers(): array {
		$this->appConfig->clearCache();
		return array_values(array_filter($this->appConfig->getValueArray(Application::APP_ID, self::ESCRIBA_MANAGERS), is_string(...)));
	}

	/** Whether $userId is in one of those groups: Dirección or Subdirección. */
	public function isManager(string $userId): bool {
		return array_filter($this->escribaManagers(), fn (string $group): bool => $this->groups->isInGroup($userId, $group)) !== [];
	}

	/** @return list<string> the ids of the teams whose Destination «IA» has created */
	public function teamsSeen(): array {
		return array_values($this->appConfig->getValueArray(Application::APP_ID, self::TEAMS_SEEN));
	}

	/** Records that «IA» has created the Destination of the team $id. */
	public function seeTeam(string $id): void {
		$this->appConfig->setValueArray(Application::APP_ID, self::TEAMS_SEEN, [...$this->teamsSeen(), $id]);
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
	 * Saves the groups that use «IA» beside Nextcloud's admins, the first time too. One that was on the list and was deleted
	 * since may stay.
	 *
	 * @param array<mixed> $groups
	 * @throws Refused when a group it adds doesn't exist, or when it leaves someone of Dirección or Subdirección without access
	 */
	public function saveIaGroups(array $groups): void {
		$had = $this->iaGroups() ?? [];
		$this->existing(array_filter($groups, static fn (mixed $group): bool => !in_array($group, $had, true)));
		$out = $this->leftOut($groups);
		if ($out !== null) {
			throw new Refused("Con esta lista, alguien de «{$out}» se queda sin «IA». Incluye uno de sus grupos.");
		}
		$this->appConfig->setValueArray(Application::APP_ID, self::IA_GROUPS, array_values(array_unique($groups)));
	}

	/** Whether $group can't leave the list of the groups that use «IA»: without it, someone of Dirección or Subdirección would have no access. */
	public function isFixed(string $group): bool {
		return $this->leftOut(array_diff($this->iaGroups() ?? [], [$group])) !== null;
	}

	/**
	 * The name of the first group of managers with someone who can sign in and whom «IA» is closed to with the list $groups
	 * (Access::uses), or null.
	 *
	 * @param array<string> $groups
	 */
	private function leftOut(array $groups): ?string {
		foreach ($this->escribaManagers() as $id) {
			$managers = $this->groups->get($id);
			foreach ($managers?->getUsers() ?? [] as $user) {
				if ($user->isEnabled() && array_intersect(['admin', ...$groups], $this->groups->getUserGroupIds($user)) === []) {
					return $managers->getDisplayName();
				}
			}
		}
		return null;
	}

	/**
	 * Saves «Escriba Virtual»'s section: on or off, and the groups it is limited to (none: everyone who uses «IA»).
	 *
	 * @param array<mixed> $groups
	 * @throws Refused when a group doesn't exist
	 */
	public function saveEscriba(bool $enabled, array $groups): void {
		$this->saveUsers(self::ESCRIBA_ENABLED, $enabled, self::ESCRIBA_GROUPS, $groups);
	}

	/**
	 * Saves who uses «Buscar en documentos», as saveEscriba.
	 *
	 * @param array<mixed> $groups
	 * @throws Refused when a group doesn't exist
	 */
	public function saveSearch(bool $enabled, array $groups): void {
		$this->saveUsers(self::SEARCH_ENABLED, $enabled, self::SEARCH_GROUPS, $groups);
	}

	/**
	 * @param array<mixed> $groups
	 * @throws Refused when a group doesn't exist
	 */
	private function saveUsers(string $enabledKey, bool $enabled, string $groupsKey, array $groups): void {
		$this->existing($groups);
		$this->appConfig->setValueBool(Application::APP_ID, $enabledKey, $enabled);
		$this->appConfig->setValueArray(Application::APP_ID, $groupsKey, array_values(array_unique($groups)));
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
