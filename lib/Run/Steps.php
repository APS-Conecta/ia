<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Run;

use OCA\Ia\Db\Run;
use OCA\Ia\Db\RunMapper;
use OCA\Ia\Db\StaleRun;
use OCA\Ia\Model\Health;
use OCA\Ia\Model\ModelGateway;
use OCP\AppFramework\Db\TTransactional;
use OCP\IDBConnection;
use OCP\TaskProcessing\Task;
use Throwable;

/** How every Kind asks the Model a Run's step, which one goes first, and what a failed ask costs (gestion-aio#162, Runs). */
class Steps {
	use TTransactional;

	public function __construct(
		private ModelGateway $model,
		private RunMapper $runs,
		private IDBConnection $db,
		private Health $health,
	) {
	}

	/** The asks $pieces take: one for a single piece; one each, and one more to merge them, for several. */
	public static function asks(int $pieces): int {
		return $pieces <= 1 ? $pieces : $pieces + 1;
	}

	/** The Run's turn to be asked, the lowest first: a Question; a Review asked for by hand or an Acta; an Edition or an automatic Review; a Reading. */
	public static function turn(Run $run): int {
		return match ($run->origin()) {
			'answer' => 0,
			'manual', 'acta' => 1,
			'reading' => 3,
			default => 2,
		};
	}

	/**
	 * Asks the Model the Run's current step. TaskProcessing takes the oldest task first, so the Runs of
	 * a later turn that are in its queue go back behind this one: all of them leave it before the first
	 * is asked again. One that the worker takes at that moment, or already has, keeps its task. If the
	 * server stops half-way, those left out wait for the next tick.
	 */
	public function ask(Run $run, string $prompt): void {
		if (!$this->hand($run, $prompt)) {
			return;
		}
		$back = [];
		foreach ($this->line() as [$later, $task]) {
			if (self::turn($later) > self::turn($run) && $this->takeBack($later, $task)) {
				$back[] = [$later, $task->getInput()['input']];
			}
		}
		// shortcut: whoever asks waits a second for each of them (hand), hand them over in a job if the line gets long.
		foreach ($back as [$later, $asked]) {
			$this->hand($later, $asked);
		}
	}

	/**
	 * Hands the Run's step over to TaskProcessing. The task and the Run that names it are saved in one
	 * transaction, so the worker never finishes a task before its Run expects it, and a Run another
	 * process saved first rolls the new task back. A failed ask is a failed attempt. During the
	 * nightly backup's pause (Health::paused) nothing is asked: the Run stays in line.
	 *
	 * @return bool whether it is in TaskProcessing's queue
	 */
	private function hand(Run $run, string $prompt): bool {
		if ($this->health->paused((bool)$run->getOffHours())) {
			$this->wait($run);
			return false;
		}
		try {
			foreach ($this->line() as [$first, $task]) {
				// TaskProcessing takes any of the tasks of one second first.
				if (self::turn($first) <= self::turn($run) && $task->getLastUpdated() >= time()) {
					sleep(1);
					break;
				}
			}
			$this->atomic(function () use ($run, $prompt): void {
				$run->setTaskId($this->model->ask($run->getId(), $prompt));
				$run->setState(Run::WORKING);
				if (!$this->runs->save($run)) {
					throw new StaleRun();
				}
			}, $this->db);
			return true;
		} catch (StaleRun) {
			return false;
		} catch (Throwable) {
			$run->retry('El modelo no está disponible.');
			$this->runs->save($run);
			return false;
		}
	}

	/** @return list<array{0: Run, 1: Task}> the Runs whose task waits in TaskProcessing's queue, by turn, the oldest first */
	private function line(): array {
		$tasks = $this->model->inLine();
		$line = [];
		foreach ($this->runs->inState(Run::WORKING) as $run) {
			if (isset($tasks[(int)$run->getTaskId()])) {
				$line[] = [$run, $tasks[(int)$run->getTaskId()]];
			}
		}
		usort($line, static fn (array $a, array $b): int => [self::turn($a[0]), $a[0]->getTaskId()] <=> [self::turn($b[0]), $b[0]->getTaskId()]);
		return $line;
	}

	/** Takes the Run's $task out of TaskProcessing's queue, the Run back in line; false, with nothing changed, when the worker or another process was first. */
	private function takeBack(Run $run, Task $task): bool {
		try {
			$this->atomic(function () use ($run, $task): void {
				$run->setTaskId(null);
				$run->setState(Run::WAITING);
				if (!$this->model->takeBack($task) || !$this->runs->save($run)) {
					throw new StaleRun();
				}
			}, $this->db);
			return true;
		} catch (StaleRun) {
			return false;
		}
	}

	/** The Run's task failed with $error: a failed attempt (Run::retry), or none when the nightly backup cut it (Health::interrupted). */
	public function failed(Run $run, string $error): void {
		if ($this->health->interrupted((int)$run->getUpdatedAt())) {
			$this->wait($run);
			return;
		}
		$run->retry($error);
		$this->runs->save($run);
	}

	private function wait(Run $run): void {
		$run->setTaskId(null);
		$run->setState(Run::WAITING);
		$this->runs->save($run);
	}
}
