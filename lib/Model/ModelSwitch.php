<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Model;

use OCA\Ia\AppInfo\Application;
use OCA\Ia\BackgroundJob\ModelSwitchJob;
use OCA\Ia\Refused;
use OCA\Ia\ResponseDefinitions;
use OCA\Ia\Settings\Settings;
use OCA\Ia\Unavailable;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\IAppConfig;
use OCP\ITempManager;

/**
 * The Model switch (APS-Conecta/ia#134): an admin's choice of another of the Models this server
 * offers. The request only writes it down; a job of its own downloads the new Model, has it answer,
 * points the connector at it and, once nothing can still ask the old one, deletes that. A failure
 * leaves the old Model in use, with its reason, and deletes the new one when this switch downloaded it.
 * After one that the nightly backup explains, the switch waits and goes on (Health::interrupted).
 *
 * Its state is in the app config, so that a restart loses nothing: each run engine tick asks for the
 * job again while there is work (schedule), and the job goes on from there, also after an error of
 * Nextcloud's own that ended it.
 *
 * @psalm-import-type IaModelSwitch from ResponseDefinitions
 */
class ModelSwitch {
	/** The switch under way, or the last one while it stays failed. */
	private const SWITCH = 'model_switch';
	/** Each Model to delete once it isn't in use, with the Unix time it was replaced at; 0 for one a switch downloads, never in use yet. */
	private const REPLACED = 'model_replaced';
	/**
	 * Seconds after which nothing can still ask a replaced Model: TaskProcessing's worker, which keeps the
	 * connector's settings from its start, lasts 5 minutes in the suite, and its last task at most the
	 * connector's request timeout.
	 */
	private const DRAIN = 5 * 60 + ModelGateway::REQUEST_TIMEOUT;

	public function __construct(
		private Settings $settings,
		private Engine $engine,
		private IAppConfig $config,
		private IJobList $jobs,
		private ITempManager $temp,
		private ITimeFactory $time,
		private Health $health,
	) {
	}

	/**
	 * What «Modelo» shows beside the Model in use.
	 *
	 * @param bool $allowed whether who looks may switch it
	 * @return IaModelSwitch
	 */
	public function view(bool $allowed): array {
		$offered = array_values($this->settings->offeredModels());
		return [
			'allowed' => $allowed,
			'offered' => array_map(static fn (array $model): array => array_diff_key($model, ['extraParams' => '']), $offered),
			'offList' => $this->settings->modelOffList(),
			'switch' => $this->state(),
			'replaced' => array_keys(array_filter($this->replaced())),
		];
	}

	/**
	 * Starts the switch to $model.
	 *
	 * @throws Refused when this server doesn't offer it, it is in use, or another switch is under way
	 */
	public function start(string $model): void {
		$lock = $this->lock();
		$offered = $this->settings->offeredModels()[$model] ?? null;
		if ($lock === null || $this->pending()) {
			throw new Refused('Ya hay un cambio de modelo en curso. Espera a que termine.');
		}
		if ($offered === null) {
			throw new Refused('Ese modelo no está en la lista de este servidor.');
		}
		if ($model === $this->settings->models()['model']) {
			throw new Refused('Ese modelo ya está en uso.');
		}
		$this->save($offered, 'waiting');
		$this->jobs->add(ModelSwitchJob::class);
	}

	/** Asks for the job again while there is something left to do: a restart loses the one that was running. */
	public function schedule(): void {
		if ($this->pending() || $this->replaced() !== []) {
			$this->jobs->add(ModelSwitchJob::class);
		}
	}

	/** The job: goes on with the switch under way, then deletes the replaced Models whose time has come. */
	public function run(): void {
		$lock = $this->lock();
		if ($lock === null) {
			return;
		}
		$this->config->clearCache();
		if ($this->pending() && !$this->health->paused(false)) {
			$this->go($this->state()['model']);
		}
		// A switch that waits out the backup keeps what it downloaded.
		if (!$this->pending()) {
			$this->clean();
		}
	}

	private function go(string $tag): void {
		$started = $this->time->getTime();
		try {
			$model = $this->offered($tag);
			// Written down before the download: a restart may cut it, and the Engine then holds the Model.
			if ($this->state()['step'] === 'waiting' && !$this->engine->holds($tag)) {
				$this->config->setValueArray(Application::APP_ID, self::REPLACED, $this->replaced() + [$tag => 0]);
			}
			$this->save($model, 'download');
			$shown = 0;
			$this->engine->pull($tag, function (int $bytes) use ($model, &$shown): void {
				$percent = min(100, (int)($bytes / $model['downloadGb'] / 10 ** 7));
				if ($percent !== $shown) {
					$this->save($model, 'download', $shown = $percent);
				}
			});
			$this->save($model, 'check', 100);
			$this->engine->tryOut($tag);
			// The download can take an hour: the suite may have changed its list, or somebody moved the connector, since.
			$this->replaceBy($this->offered($tag));
		} catch (Unavailable $e) {
			if (!$this->health->interrupted($started)) {
				$this->fail($e->getMessage());
			}
		}
	}

	/**
	 * @return array{model: string, name: string, downloadGb: float, extraParams: string}
	 * @throws Unavailable when this server doesn't offer $tag
	 */
	private function offered(string $tag): array {
		return $this->settings->offeredModels()[$tag] ?? throw new Unavailable('Ya no está en la lista de este servidor.');
	}

	/** @param array{model: string, extraParams: string} $model */
	private function replaceBy(array $model): void {
		// What this switch replaces is what the connector holds now, not at its start.
		$old = $this->settings->models()['model'];
		if ($old !== '') {
			$this->config->setValueArray(Application::APP_ID, self::REPLACED, [$old => $this->time->getTime()] + $this->replaced());
		}
		$this->settings->useModel($model['model'], $model['extraParams']);
		$this->config->deleteKey(Application::APP_ID, self::SWITCH);
	}

	/** Deletes each Model of REPLACED once nothing can still ask it, never the one in use; one the Engine can't delete now waits for the next run. */
	private function clean(): void {
		$replaced = $this->replaced();
		$inUse = $this->settings->models()['model'];
		foreach ($replaced as $model => $since) {
			if ($model !== $inUse) {
				if ($this->time->getTime() - $since < self::DRAIN) {
					continue;
				}
				try {
					// A download from which the suite has built its own is the suite's too: it stays.
					if ($since !== 0 || !$this->engine->holds($model . Settings::BUILT)) {
						// The two tags share the weights; the suite removes by itself one it built, should the second fail.
						$this->engine->delete($model);
						$this->engine->delete($model . Settings::BUILT);
					}
				} catch (Unavailable) {
					continue;
				}
			}
			unset($replaced[$model]);
		}
		$this->config->setValueArray(Application::APP_ID, self::REPLACED, $replaced);
	}

	/** Whether a switch is under way: one is written down, and it hasn't failed. */
	private function pending(): bool {
		$state = $this->state();
		return $state !== null && $state['error'] === null;
	}

	/** @return ?array{model: string, name: string, step: 'waiting'|'download'|'check', progress: int, error: ?string} */
	private function state(): ?array {
		return $this->config->getValueArray(Application::APP_ID, self::SWITCH) ?: null;
	}

	/** @return array<string, int> */
	private function replaced(): array {
		return $this->config->getValueArray(Application::APP_ID, self::REPLACED);
	}

	/**
	 * @param array{model: string, name: string} $model
	 * @param 'waiting'|'download'|'check' $step
	 * @param int $progress the percentage downloaded
	 */
	private function save(array $model, string $step, int $progress = 0): void {
		$this->config->setValueArray(Application::APP_ID, self::SWITCH, ['model' => $model['model'], 'name' => $model['name'], 'step' => $step, 'progress' => $progress, 'error' => null]);
	}

	private function fail(string $reason): void {
		$this->config->setValueArray(Application::APP_ID, self::SWITCH, ['error' => $reason] + $this->state());
	}

	/**
	 * The one hold on the switch, given back when the caller lets go of it, or null while another has it. A
	 * lock on a file, not one of Nextcloud's: the system gives it back when a restart kills its holder.
	 *
	 * @return ?resource
	 */
	private function lock() {
		$file = fopen($this->temp->getTempBaseDir() . '/ia-model-switch', 'c');
		return flock($file, LOCK_EX | LOCK_NB) ? $file : null;
	}
}
