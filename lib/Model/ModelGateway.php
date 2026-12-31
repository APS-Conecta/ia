<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Model;

use OCA\Ia\AppInfo\Application;
use OCA\Ia\Escriba\Recordings;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\TaskProcessing\Exception\NotFoundException;
use OCP\TaskProcessing\IManager;
use OCP\TaskProcessing\Task;
use OCP\TaskProcessing\TaskTypes\AudioToText;
use OCP\TaskProcessing\TaskTypes\TextToText;

/**
 * The only caller of TaskProcessing (gestion-aio#162, ModelGateway; gestion-aio ADR 0005). Every
 * call is a scheduled task whose result comes back to TaskListener: a `core:text2text` task for the
 * Model, with no user and the Run's id as its custom id, as Estadística's nota asks; or a
 * `core:audio2text` task for the Speech model, which carries the Recordings account, as only the
 * task's own user may read its audio (ADR 0005), and names its Piece in its custom id. Never
 * `runTask` here: a web request must not wait on either model.
 */
class ModelGateway {
	/** The Model's context, as the suite's Ollama serves it (OLLAMA_CONTEXT_LENGTH). */
	public const CONTEXT_TOKENS = 8192;
	/** The answer's ceiling, as the suite sets the connector's `max_tokens`. */
	public const MAX_TOKENS = 1000;
	/** Characters per token, counted low for Spanish so that a chunk never overflows. */
	private const CHARS_PER_TOKEN = 3;
	/** The line a prompt asks the Model to end on; it leaves it out now and then (APS-Conecta/ia#284). */
	public const END = 'FIN';
	/** How every prompt asks for the END line. */
	public const CLOSE = 'Al terminar, escribe una última línea con la palabra ' . self::END . '.';
	/** The custom id of Health's probe of the Model, which no Run waits for. */
	public const PROBE = 'health';
	/** The custom id of Health's probe of the Speech model, which no Piece waits for. */
	public const SPEECH_PROBE = 'health:speech';
	/** What starts the custom id of a Piece's task, before the Piece's id. */
	public const PIECE = 'piece:';
	/** The language every Piece is in: the connector has no admin-wide one (spec ia#53). */
	private const LANGUAGE = 'es';
	/** The connector's request timeout in seconds, as the suite sets it (gestion-aio#167). */
	public const REQUEST_TIMEOUT = 900;
	/** Seconds a task may run: the connector's request timeout plus 5 minutes. */
	public const STUCK = self::REQUEST_TIMEOUT + 5 * 60;

	public function __construct(
		private IManager $taskProcessing,
		private ITimeFactory $time,
	) {
	}

	/**
	 * The task $taskId once it has an outcome, for whoever waits on it. Null while it is still
	 * being asked: waiting in TaskProcessing's queue, however long, or running for less than STUCK.
	 * The task once it succeeded. False when it failed, was cancelled, is gone, or got stuck (then
	 * it is cancelled); such a task is deleted.
	 */
	public function outcome(?int $taskId): Task|false|null {
		$task = $taskId === null ? null : $this->task($taskId);
		switch ($task?->getStatus()) {
			case Task::STATUS_SCHEDULED:
				return null;
			case Task::STATUS_SUCCESSFUL:
				return $task;
			case Task::STATUS_RUNNING:
				if ($task->getStartedAt() > $this->time->getTime() - self::STUCK) {
					return null;
				}
				$this->cancel($task);
				return false;
			case null:
				return false;
			default:
				$this->forget($task);
				return false;
		}
	}

	/** Asks the Model $prompt for the Run $runId; answers the task's id. */
	public function ask(int $runId, string $prompt): int {
		$task = new Task(TextToText::ID, ['input' => $prompt], Application::APP_ID, null, (string)$runId);
		$this->taskProcessing->scheduleTask($task);
		return (int)$task->getId();
	}

	/**
	 * Asks the Speech model for the text of the Piece $pieceId, whose audio is the file $fileId in
	 * the Recordings account's home; answers the task's id.
	 */
	public function transcribe(int $pieceId, int $fileId): int {
		return $this->listen($fileId, self::PIECE . $pieceId);
	}

	/** Asks the Model Health's probe, a one-word answer; answers the task's id. */
	public function probe(): int {
		$task = new Task(TextToText::ID, ['input' => 'Responde solo con la palabra OK.'], Application::APP_ID, null, self::PROBE);
		$this->taskProcessing->scheduleTask($task);
		return (int)$task->getId();
	}

	/**
	 * Asks the Speech model Health's probe: the text of the audio file $fileId in the Recordings
	 * account's home (Recordings::probeAudio); answers the task's id.
	 */
	public function probeSpeech(int $fileId): int {
		return $this->listen($fileId, self::SPEECH_PROBE);
	}

	/** Asks the Speech model for the text of the audio file $fileId in the Recordings account's home, as $customId; answers the task's id. */
	private function listen(int $fileId, string $customId): int {
		$task = new Task(AudioToText::ID, ['input' => $fileId, 'language' => self::LANGUAGE], Application::APP_ID, Recordings::ACCOUNT, $customId);
		$this->taskProcessing->scheduleTask($task);
		return (int)$task->getId();
	}

	/**
	 * Deletes «IA»'s tasks that ended before $endedBefore and nothing waits for: left over.
	 *
	 * @param list<int> $awaited the tasks something still waits for (Runs::awaited)
	 */
	public function sweep(int $endedBefore, array $awaited): void {
		// '' is no user filter: a Run's task has no user, a Piece's carries the Recordings account.
		foreach ($this->taskProcessing->getTasks('', null, Application::APP_ID, null, null, null, $endedBefore) as $task) {
			if (!in_array($task->getId(), $awaited, true)) {
				$this->forget($task);
			}
		}
	}

	/** Whether a provider takes `core:text2text`: a connector update can drop it. */
	public function available(): bool {
		return array_key_exists(TextToText::ID, $this->taskProcessing->getAvailableTaskTypes());
	}

	/** Whether a provider takes `core:audio2text`, the Speech model's tasks. */
	public function speechAvailable(): bool {
		return array_key_exists(AudioToText::ID, $this->taskProcessing->getAvailableTaskTypes());
	}

	/** Deletes a task once its result is stored, or once it no longer matters. */
	public function forget(Task $task): void {
		$this->taskProcessing->deleteTask($task);
	}

	/** The task $taskId as TaskProcessing holds it now, or null when it holds none. */
	public function task(int $taskId): ?Task {
		try {
			return $this->taskProcessing->getTask($taskId);
		} catch (NotFoundException) {
			return null;
		}
	}

	/** @return array<int, Task> «IA»'s tasks for the Model that wait for their turn, by their ids */
	public function inLine(): array {
		$line = [];
		foreach ($this->taskProcessing->getTasks('', TextToText::ID, Application::APP_ID, null, Task::STATUS_SCHEDULED) as $task) {
			$line[(int)$task->getId()] = $task;
		}
		return $line;
	}

	/**
	 * Deletes a task that waits for its turn; false when the worker has it. TaskProcessing gives a task to one taker only,
	 * the worker or this.
	 */
	public function takeBack(Task $task): bool {
		if (!$this->taskProcessing->lockTask($task)) {
			return false;
		}
		$this->forget($task);
		return true;
	}

	/** How many of the Model's tasks, any app's, go before $taskId, which waits for its turn; null once it has it. They are taken oldest first. */
	public function ahead(int $taskId): ?int {
		if ($this->task($taskId)?->getStatus() !== Task::STATUS_SCHEDULED) {
			return null;
		}
		$before = static fn (Task $task): bool => $task->getId() < $taskId;
		return count(array_filter([
			...$this->taskProcessing->getTasks('', TextToText::ID, null, null, Task::STATUS_SCHEDULED),
			...$this->taskProcessing->getTasks('', TextToText::ID, null, null, Task::STATUS_RUNNING),
		], $before));
	}

	/** Cancels a task and deletes it: a late answer to it is never taken. */
	public function cancel(Task $task): void {
		$this->taskProcessing->cancelTask((int)$task->getId());
		$this->forget($task);
	}

	/** The characters that fit the context beside $instruction and the answer. */
	public static function room(string $instruction): int {
		return (self::CONTEXT_TOKENS - self::MAX_TOKENS) * self::CHARS_PER_TOKEN - mb_strlen($instruction);
	}

	/**
	 * $text in chunks that each fit the context beside $instruction and the answer: whole lines
	 * while they fit, a line longer than a chunk cut at its last space.
	 *
	 * @return list<string>
	 */
	public static function chunks(string $text, string $instruction): array {
		$room = self::room($instruction);
		$pieces = [];
		foreach (explode("\n", $text) as $line) {
			while (mb_strlen($line) > $room) {
				$cut = mb_strrpos(mb_substr($line, 0, $room), ' ') ?: $room;
				$pieces[] = mb_substr($line, 0, $cut);
				$line = ltrim(mb_substr($line, $cut));
			}
			$pieces[] = $line;
		}
		$chunks = [];
		$chunk = null;
		foreach ($pieces as $piece) {
			if ($chunk !== null && mb_strlen($chunk) + 1 + mb_strlen($piece) > $room) {
				$chunks[] = $chunk;
				$chunk = null;
			}
			$chunk = $chunk === null ? $piece : "$chunk\n$piece";
		}
		$chunks[] = $chunk ?? '';
		return $chunks;
	}

	/**
	 * What a person typed, as every prompt quotes it: its lines and words, without the marks that
	 * divide a prompt. A run of < or > becomes a space, « and » become ", blank lines go, and the
	 * END word on a line of its own joins the line above.
	 */
	public static function quoted(string $typed): string {
		$end = '[\h*.#]*' . self::END . '[\h*.#]*$';
		return trim((string)preg_replace(['/<{2,}|>{2,}/', '/(?:\h*\R)+/u', "/\n(?=$end)/imu"], [' ', "\n", ' '], strtr($typed, ['«' => '"', '»' => '"'])));
	}

	/** quoted() in one line: a name, or what a prompt lists line by line. */
	public static function quotedLine(string $typed): string {
		return trim((string)preg_replace('/[\p{Z}\p{Cc}]+/u', ' ', self::quoted($typed)));
	}

	/**
	 * The Model's line-formatted answer, read leniently: one map per line of `KEY: value` fields
	 * split by `|`, keys upper-cased without accents, list marks dropped. What follows the END
	 * line is ignored; an answer without it loses its last line, unless that ends a sentence: the
	 * Model leaves out the END line now and then (APS-Conecta/ia#284), and what is cut stops half-way.
	 *
	 * @return list<array<string, string>>
	 */
	public static function lines(string $answer): array {
		$lines = array_values(array_filter(array_map('trim', explode("\n", str_replace("\r", '', $answer))), static fn (string $line): bool => $line !== ''));
		if (preg_match('/[.!?…]["\'»”’)\]*]*$/u', (string)end($lines)) === 1) {
			$lines[] = self::END;
		}
		$maps = [];
		foreach (self::upToEnd($lines) as $line) {
			$fields = [];
			foreach (explode('|', (string)preg_replace('/^(?:[-*•]|\d+[.)])\s*/u', '', $line)) as $part) {
				if (preg_match('/^\s*\**\s*([\p{L} ]+?)\s*\**\s*:\s*(.*)$/u', $part, $field) === 1) {
					$fields[self::fold($field[1])] = trim($field[2], " \t*");
				}
			}
			if ($fields !== []) {
				$maps[] = $fields;
			}
		}
		return $maps;
	}

	/**
	 * The Model's prose answer: its text up to the END line; an answer without it loses its last
	 * line, which may be cut.
	 */
	public static function prose(string $answer): string {
		return trim(implode("\n", self::upToEnd(explode("\n", trim(str_replace("\r", '', $answer))))));
	}

	/**
	 * @param list<string> $lines an answer's lines
	 * @return list<string> those before the END line; all but the last when there is none, as that one may be cut
	 */
	private static function upToEnd(array $lines): array {
		$end = array_search(self::END, array_map(static fn (string $line): string => strtoupper(trim($line, ' *.#')), $lines), true);
		return $end === false ? array_slice($lines, 0, -1) : array_slice($lines, 0, $end);
	}

	/** $value upper-cased, without accents or surrounding marks, its spaces collapsed: how a key or a kind is matched. */
	public static function fold(string $value): string {
		return (string)preg_replace('/\s+/u', ' ', strtr(mb_strtoupper(trim($value, " \t.*")), ['Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U']));
	}
}
