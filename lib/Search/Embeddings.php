<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Search;

use OCA\Ia\Settings\Settings;
use OCA\Ia\Unavailable;
use OCP\Http\Client\IClientService;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The vectors of a question and of the passages, from the embedding model on the suite's Engine, asked directly:
 * Nextcloud's AI layer has no task for it (ADR 0006). Neither a text nor what the Engine says of it is logged.
 */
class Embeddings {
	/** Seconds a question waits for its vector at most: with the model loaded and the server free it takes less than one. */
	private const QUESTION = 10;
	/** Seconds a passage may take, the model's load included. */
	private const PASSAGE = 120;
	/** The processor's threads for a vector. By default the Engine takes them all, and on a busy server they wait for each other: seconds instead of tenths. */
	private const THREADS = 2;
	/** A text that every embedding model takes. */
	private const WORD = 'hola';

	public function __construct(
		private IClientService $clients,
		private Settings $settings,
		private LoggerInterface $logger,
	) {
	}

	/** The tag of the embedding model that the methods here ask, or null on a server without one. */
	public function model(): ?string {
		return $this->settings->embeddings()['model'] ?? null;
	}

	/** @return ?list<float> $question's vector, or null when there is none in time or no embedding model */
	public function ofQuestion(#[\SensitiveParameter] string $question): ?array {
		try {
			return $this->model() === null ? null : $this->ask($question, self::QUESTION);
		} catch (Unavailable) {
			return null;
		}
	}

	/**
	 * The vector of $passage, made of $name too, its document's, which often says what the passage doesn't: whose meeting
	 * it was, or when. One failed ask says nothing of the two, since an Engine that is starting fails too: once it has made
	 * a vector of another text, it is asked for this one once more.
	 *
	 * @return ?list<float> the vector, or null when that second ask fails too
	 * @throws Unavailable when the Engine doesn't answer
	 */
	public function ofPassage(#[\SensitiveParameter] string $name, #[\SensitiveParameter] string $passage): ?array {
		$text = "$name\n$passage";
		try {
			return $this->ask($text, self::PASSAGE);
		} catch (Unavailable) {
			$this->load();
		}
		try {
			return $this->ask($text, self::PASSAGE);
		} catch (Unavailable) {
			return null;
		}
	}

	/**
	 * Has the Engine load the model, unless it has it loaded: a question doesn't wait for that.
	 *
	 * @throws Unavailable when the Engine doesn't answer
	 */
	public function load(): void {
		$this->ask(self::WORD, self::PASSAGE);
	}

	/**
	 * @return list<float>
	 * @throws Unavailable
	 */
	private function ask(#[\SensitiveParameter] string $text, int $timeout): array {
		['url' => $url, 'model' => $model] = $this->settings->embeddings() ?? ['url' => '', 'model' => ''];
		// The same for every text: the Engine loads the model again when its options change.
		$options = ['num_thread' => self::THREADS] + ($this->settings->embedsOnProcessor() ? ['num_gpu' => 0] : []);
		try {
			$answer = $this->clients->newClient()->request('POST', rtrim($url, '/') . '/api/embed', [
				// Loaded until the Engine stops: its own 5 minutes would leave most questions waiting for the load.
				'json' => ['model' => $model, 'input' => $text, 'keep_alive' => -1, 'options' => $options],
				'timeout' => $timeout,
				'http_errors' => false,
				'nextcloud' => ['allow_local_address' => true],
			]);
			$status = $answer->getStatusCode();
			$vector = json_decode((string)$answer->getBody(), true)['embeddings'][0] ?? null;
		} catch (Throwable $e) {
			$status = $e::class;
		}
		if (!isset($vector)) {
			$this->logger->warning('The embedding model did not answer: {status}', ['status' => $status]);
			throw new Unavailable('El motor no responde.');
		}
		return $vector;
	}
}
