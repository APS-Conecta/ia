<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Model;

use OCA\Ia\Settings\Settings;
use OCA\Ia\Unavailable;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The Engine that serves the Model, Ollama, which only «Modelo» calls (ADR 0006): it looks up, downloads,
 * tries and deletes Models, and sees whether the one in use is on the graphics card. No document's text goes here: what the Model writes is asked
 * through ModelGateway. Every failure is an Unavailable with its reason in Spanish.
 */
class Engine {
	/** Seconds the Engine may say nothing during a download: it checks a whole Model's digest in silence. */
	private const SILENCE = 10 * 60;
	/** Seconds a new Model may take to answer: it waits its turn behind the work under way (ModelGateway::STUCK), then loads. */
	private const ANSWER = ModelGateway::STUCK;

	public function __construct(
		private IClientService $clients,
		private Settings $settings,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Whether the Engine holds the tag $model; only its «not found» says it doesn't.
	 *
	 * @throws Unavailable
	 */
	public function holds(string $model): bool {
		return $this->ask('POST', 'show', ['model' => $model])->getStatusCode() !== 404;
	}

	/**
	 * Downloads $model; the Engine goes on from what an interrupted download left.
	 *
	 * @param callable(int): void $progress hears the bytes it holds so far
	 * @throws Unavailable
	 */
	public function pull(string $model, callable $progress): void {
		// PHP's own HTTP stream, so that its progress comes as it goes: Nextcloud's client only hands over a whole answer.
		$answer = @fopen($this->url('pull'), 'r', false, stream_context_create(['http' => [
			'method' => 'POST', 'header' => 'Content-Type: application/json', 'content' => json_encode(['model' => $model]),
			'ignore_errors' => true, 'timeout' => self::SILENCE,
		]]));
		if ($answer === false) {
			throw $this->silent('pull', (string)(error_get_last()['message'] ?? ''));
		}
		$held = [];
		while (($line = fgets($answer)) !== false) {
			$said = (array)json_decode($line, true);
			if (isset($said['error'])) {
				$this->logger->warning('The Engine could not download a Model: {error}', ['error' => $said['error']]);
				throw new Unavailable(str_contains((string)$said['error'], 'no space left')
					// Its API deletes no partial download; its start does, an hour after the last write.
					? 'No hay espacio en el disco del servidor para descargarlo. Lo que alcanzó a bajar se borra cuando el motor se reinicie, si ya pasó una hora.'
					: 'El motor no pudo descargarlo. Revisa que el servidor tenga conexión a internet.');
			}
			if (($said['status'] ?? null) === 'success') {
				return;
			}
			if (isset($said['digest'])) {
				$held[$said['digest']] = (int)($said['completed'] ?? 0);
				$progress(array_sum($held));
			}
		}
		throw new Unavailable('El motor se detuvo a mitad de la descarga.');
	}

	/**
	 * Has $model answer one word, which loads it.
	 *
	 * @throws Unavailable when it doesn't
	 */
	public function tryOut(string $model): void {
		$answer = $this->ask('POST', 'generate', ['model' => $model, 'prompt' => 'Hola', 'stream' => false, 'options' => ['num_predict' => 1]], ['timeout' => self::ANSWER]);
		if ($answer->getStatusCode() !== 200) {
			throw new Unavailable('Se descargó, pero no respondió a la prueba.');
		}
	}

	/** Whether the server has a graphics card and the Model in use, loaded, has nothing on it; without an answer, it doesn't say so. */
	public function gpuUnused(): bool {
		$model = $this->settings->models()['model'];
		try {
			$answer = $this->settings->hasGpu() ? json_decode((string)$this->ask('GET', 'ps', [])->getBody(), true) : null;
		} catch (Unavailable) {
			return false;
		}
		$onCard = array_column($answer['models'] ?? [], 'size_vram', 'name');
		return ($onCard[$model . Settings::BUILT] ?? $onCard[$model] ?? null) === 0;
	}

	/**
	 * Has the Engine let go of the tag $model, which deleting alone leaves loaded, and deletes it; one it doesn't hold
	 * is deleted already.
	 *
	 * @throws Unavailable when it isn't deleted
	 */
	public function delete(string $model): void {
		try {
			// With no prompt, `keep_alive` 0 unloads the Model and has it write nothing.
			$this->ask('POST', 'generate', ['model' => $model, 'keep_alive' => 0]);
		} catch (Unavailable) {
			// The Engine may still delete it.
		}
		if (!in_array($this->ask('DELETE', 'delete', ['model' => $model])->getStatusCode(), [200, 404], true)) {
			throw new Unavailable('El motor no pudo borrarlo.');
		}
	}

	/** @throws Unavailable when the Engine doesn't answer at all */
	private function ask(string $method, string $path, array $body, array $options = []): IResponse {
		try {
			return $this->clients->newClient()->request($method, $this->url($path), $options
				+ ['json' => $body, 'http_errors' => false, 'nextcloud' => ['allow_local_address' => true]]);
		} catch (Throwable $e) {
			throw $this->silent($path, $e::class);
		}
	}

	private function url(string $path): string {
		return $this->settings->engineUrl() . "api/$path";
	}

	private function silent(string $path, string $error): Unavailable {
		$this->logger->warning('The Engine did not answer {path}: {error}', ['path' => $path, 'error' => $error]);
		return new Unavailable('El motor no responde.');
	}
}
