<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Run;

use OCA\Ia\Bulletin\EditionRun;
use OCA\Ia\Db\Piece;
use OCA\Ia\Db\PieceMapper;
use OCA\Ia\Db\Run;
use OCA\Ia\Db\RunMapper;
use OCA\Ia\Escriba\Meetings;
use OCA\Ia\Model\Health;
use OCA\Ia\Model\ModelGateway;
use OCA\Ia\Search\Answers;
use OCA\Ia\Settings\Settings;
use OCP\AppFramework\Utility\ITimeFactory;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The run engine (gestion-aio#162, Runs): one tick per scheduler interval, all its state in the
 * database, so a restarted server goes on where it stopped. Each tick starts with Health's check
 * of the Model, the Speech model and the Recordings' disk, and deletes the Topics that their person
 * erased and can't bring back any more (Answers::forgetErased).
 *
 * 1. **Recover.** A working Run whose task is missing, failed or cancelled is put back in line, an
 *    attempt spent. A task running longer than ModelGateway::STUCK is cancelled and its Run put
 *    back in line; a task still waiting in TaskProcessing's queue is never touched. An answer
 *    whose event was lost is taken. A Piece being transcribed is triaged the same way, except
 *    that one failed attempt fails it, unless the nightly backup cut it (Meetings::recover).
 *    A Meeting whose recording page has been silent for 2 minutes becomes Interrumpida
 *    (Meetings::interruptSilent); an Interrumpida Meeting cut 7 days ago ends and has its Acta
 *    written (Meetings::endForgotten); the Secretario de actas of one cut before the last Off
 *    hours ended is reminded of it, once per cut (Meetings::remind).
 * 2. **Schedule.** Every waiting short Run is asked in the same tick; an Edition past its date is
 *    marked late (EditionRun::overdue). In Off hours, the Editions due open their Runs; when no
 *    Off-hours Run is working, the next waiting one is asked; at most one Off-hours task in flight.
 *    Short or Off-hours, they are asked by turn (Steps::turn), the oldest first, and whatever asks a
 *    Run, the Model takes them by turn (Steps::ask). None is asked during the nightly backup's pause
 *    (Steps::hand).
 * 3. **Fail.** The third failed attempt in a row fails a Run with its last error (Run::retry); one
 *    the nightly backup cut is not counted (Steps::failed). The next tick tells of a failed
 *    Edition (EditionRun::failed).
 *
 * A Run or a Piece that can't be moved is logged by its id and the error's class only (a message
 * may name a file), and the tick goes on with the others.
 */
class Runs {
	public function __construct(
		private RunMapper $runs,
		private PieceMapper $pieces,
		private Meetings $meetings,
		private ModelGateway $model,
		private Kinds $kinds,
		private Steps $steps,
		private EditionRun $editions,
		private Answers $answers,
		private Health $health,
		private Settings $settings,
		private ITimeFactory $time,
		private LoggerInterface $logger,
	) {
	}

	public function tick(): void {
		try {
			$this->health->check();
		} catch (Throwable $e) {
			$this->logger->error('The run engine could not check the models or the disk: {error}', ['error' => $e::class]);
		}
		try {
			$this->answers->forgetErased();
		} catch (Throwable $e) {
			$this->logger->error('The run engine could not delete the erased Topics: {error}', ['error' => $e::class]);
		}
		foreach ($this->runs->inState(Run::WORKING) as $run) {
			$this->move($run, $this->recover(...));
		}
		foreach ($this->pieces->transcribing() as $piece) {
			$this->move($piece, $this->meetings->recover(...));
		}
		try {
			$this->meetings->interruptSilent();
		} catch (Throwable $e) {
			$this->logger->error('The run engine could not mark the Interrumpida Meetings: {error}', ['error' => $e::class]);
		}
		try {
			$this->meetings->endForgotten();
		} catch (Throwable $e) {
			$this->logger->error('The run engine could not end the forgotten Interrumpida Meetings: {error}', ['error' => $e::class]);
		}
		try {
			$this->meetings->remind();
		} catch (Throwable $e) {
			$this->logger->error('The run engine could not remind the Secretarios of their Interrumpida Meetings: {error}', ['error' => $e::class]);
		}
		try {
			$this->editions->failed();
		} catch (Throwable $e) {
			$this->logger->error('The run engine could not tell of the failed Editions: {error}', ['error' => $e::class]);
		}
		try {
			$this->editions->overdue($this->time->getDateTime());
		} catch (Throwable $e) {
			$this->logger->error('The run engine could not mark the late Editions: {error}', ['error' => $e::class]);
		}
		foreach ($this->waiting() as $run) {
			if (!$run->getOffHours()) {
				$this->move($run, $this->resume(...));
			}
		}
		if (!$this->settings->isOffHours($this->time->getDateTime())) {
			return;
		}
		try {
			$this->editions->due($this->time->getDateTime());
		} catch (Throwable $e) {
			$this->logger->error('The run engine could not open the Editions due: {error}', ['error' => $e::class]);
		}
		if ($this->offHoursWorking()) {
			return;
		}
		foreach ($this->waiting() as $run) {
			// One that ended (failed, or published without the Model) leaves the turn to the next; one
			// put back in line keeps it, so the oldest still starts first.
			if ($run->getOffHours() && $this->move($run, $this->resume(...)) && !in_array($run->getState(), [Run::DONE, Run::FAILED], true)) {
				return;
			}
		}
	}

	/** Whether «IA» has other work now, under way or in line for this time of the day: the reading of documents goes behind it all. */
	public function busy(): bool {
		$offHours = $this->settings->isOffHours($this->time->getDateTime());
		// While the Model is down what waits for it needs nothing of the machine, and may wait for days.
		$down = $this->health->status('model')['state'] === 'down';
		foreach ($this->runs->inState(Run::WAITING, Run::WORKING) as $run) {
			if ($run->getState() === Run::WORKING || (!$down && (!$run->getOffHours() || $offHours))) {
				return true;
			}
		}
		return $this->pieces->transcribing() !== [];
	}

	/** @return list<int> the tasks something still waits for: the working Runs', the Pieces being transcribed, and Health's probes */
	public function awaited(): array {
		return array_values(array_filter([
			...array_map(static fn (Run $run): ?int => $run->getTaskId(), $this->runs->inState(Run::WORKING)),
			...array_map(static fn (Piece $piece): ?int => $piece->getTaskId(), $this->pieces->transcribing()),
			...$this->health->awaited(),
		]));
	}

	/** @return list<Run> the waiting Runs, by turn, the oldest first */
	private function waiting(): array {
		$waiting = $this->runs->inState(Run::WAITING);
		usort($waiting, static fn (Run $a, Run $b): int => [Steps::turn($a), $a->getId()] <=> [Steps::turn($b), $b->getId()]);
		return $waiting;
	}

	private function resume(Run $run): void {
		$this->kinds->of($run)->resume($run);
	}

	/**
	 * Moves one Run or Piece with $step, so that one that can't be moved stops neither the tick nor
	 * the others.
	 *
	 * @template T of Run|Piece
	 * @param T $item
	 * @param callable(T): void $step
	 * @return bool whether it moved
	 */
	private function move(Run|Piece $item, callable $step): bool {
		try {
			$step($item);
			return true;
		} catch (Throwable $e) {
			$this->logger->error('The run engine could not move the {kind} {id}: {error}', ['kind' => $item instanceof Run ? 'Run' : 'Piece', 'id' => $item->getId(), 'error' => $e::class]);
			return false;
		}
	}

	private function recover(Run $run): void {
		$task = $this->model->outcome($run->getTaskId());
		if ($task === null) {
			return;
		}
		if ($task !== false) {
			$this->kinds->of($run)->finish($run, $task, null);
			return;
		}
		$this->steps->failed($run, 'El modelo no respondió.');
	}

	private function offHoursWorking(): bool {
		foreach ($this->runs->inState(Run::WORKING) as $run) {
			if ($run->getOffHours()) {
				return true;
			}
		}
		return false;
	}
}
