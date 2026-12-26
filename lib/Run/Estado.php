<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Run;

use OCA\Ia\Db\Meeting;
use OCA\Ia\Db\MeetingMapper;
use OCA\Ia\Db\Piece;
use OCA\Ia\Db\PieceMapper;
use OCA\Ia\Db\Run;
use OCA\Ia\Db\RunMapper;
use OCA\Ia\Escriba\Meetings;
use OCA\Ia\Escriba\Recordings;
use OCA\Ia\Model\Health;
use OCA\Ia\Refused;
use OCA\Ia\ResponseDefinitions;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IUserManager;

/**
 * «Estado» (APS-Conecta/ia#8, #65): the health of «IA», a tab of «Configuración». It shows whether the Model
 * and the Speech model answer, the work in line by kind with the Pieces being transcribed, the last
 * Run that ended well, the failed ones with their last error, the space the Recordings take and
 * that is free on their disk, and the Interrumpida Meetings (#66). «Reintentar» puts a failed one
 * back in line; an Interrumpida Meeting is ended («Terminar y escribir el acta») or deleted
 * («Borrar grabación»). Nothing of a Meeting's content nor of a Question shows: an «acta» or «answer»
 * Run has no name, Pieces are only counted, and an Interrumpida Meeting shows its Secretario de actas, title and times.
 *
 * @psalm-import-type IaEstado from ResponseDefinitions
 * @psalm-import-type IaRunItem from ResponseDefinitions
 * @psalm-import-type IaInterruptedMeeting from ResponseDefinitions
 */
class Estado {
	public function __construct(
		private RunMapper $runs,
		private Kinds $kinds,
		private Health $health,
		private PieceMapper $pieces,
		private Recordings $recordings,
		private MeetingMapper $meetings,
		private Meetings $escriba,
		private IUserManager $users,
	) {
	}

	/** @return IaEstado */
	public function view(): array {
		$waiting = ['manual' => 0, 'action' => 0, 'flow' => 0, 'edition' => 0, 'reading' => 0, 'acta' => 0, 'answer' => 0];
		foreach ($this->runs->inState(Run::WAITING, Run::WORKING) as $run) {
			$waiting[$run->origin()]++;
		}
		$last = $this->runs->latest(Run::DONE);
		$failed = $this->runs->inState(Run::FAILED);
		usort($failed, static fn (Run $a, Run $b): int => [$b->getUpdatedAt(), $b->getId()] <=> [$a->getUpdatedAt(), $a->getId()]);
		return [
			'model' => $this->health->status('model'),
			'speech' => $this->health->status('speech'),
			'waiting' => $waiting + ['pieces' => count($this->pieces->transcribing())],
			'disk' => $this->recordings->space(),
			'lastDone' => $last === null ? null : $this->item($last),
			'failed' => array_map($this->item(...), $failed),
			'interrupted' => array_map($this->interrupted(...), $this->meetings->interrupted()),
		];
	}

	/**
	 * «Terminar y escribir el acta» on the Interrumpida Meeting $id.
	 *
	 * @return IaEstado
	 * @throws DoesNotExistException when there is no such Meeting
	 * @throws Refused when it is not Interrumpida
	 */
	public function endMeeting(int $id): array {
		$this->escriba->endInterrupted($id);
		return $this->view();
	}

	/**
	 * «Borrar grabación» on the Interrumpida Meeting $id.
	 *
	 * @return IaEstado
	 * @throws DoesNotExistException when there is no such Meeting
	 * @throws Refused when it is not Interrumpida
	 */
	public function eraseMeeting(int $id): array {
		$this->escriba->erase($id);
		return $this->view();
	}

	/**
	 * «Reintentar».
	 *
	 * @return IaEstado
	 * @throws DoesNotExistException when there is no such Run
	 * @throws Refused when it hasn't failed, or can't go back in line
	 */
	public function retry(int $id): array {
		$run = $this->runs->byId($id) ?? throw new DoesNotExistException('No such Run');
		if ($run->getState() !== Run::FAILED || !$this->kinds->of($run)->requeue($run)) {
			throw new Refused('Este trabajo ya no está fallado.');
		}
		return $this->view();
	}

	/**
	 * An Interrumpida Meeting without its content: its Secretario de actas' display name, its title,
	 * when it was cut, how long its Pieces reach in recording time (milliseconds), and when it ends
	 * by itself.
	 *
	 * @return IaInterruptedMeeting
	 */
	private function interrupted(Meeting $meeting): array {
		return [
			'id' => $meeting->getId(),
			'secretary' => $this->users->getDisplayName($meeting->getSecretary()) ?? $meeting->getSecretary(),
			'title' => $meeting->getTitle(),
			'cutAt' => (int)$meeting->getHeartbeatAt(),
			'recorded' => max([0, ...array_map(static fn (Piece $piece): int => $piece->getOffsetMs() + $piece->getDurationMs(), $this->pieces->after($meeting->getId(), -1))]),
			'endsBy' => Meetings::endsBy($meeting),
		];
	}

	/** @return IaRunItem */
	private function item(Run $run): array {
		return ['id' => $run->getId(), 'kind' => $run->origin()] + $this->kinds->of($run)->about($run)
			+ ['error' => $run->getState() === Run::FAILED ? (string)$run->getLastError() : null, 'at' => (int)$run->getUpdatedAt()];
	}
}
