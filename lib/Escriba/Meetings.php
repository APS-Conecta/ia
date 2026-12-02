<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Escriba;

use OCA\Ia\Access\Access;
use OCA\Ia\Action\Actions;
use OCA\Ia\Db\Meeting;
use OCA\Ia\Db\MeetingMapper;
use OCA\Ia\Db\Piece;
use OCA\Ia\Db\PieceMapper;
use OCA\Ia\Model\ModelGateway;
use OCA\Ia\Refused;
use OCA\Ia\ResponseDefinitions;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\TaskProcessing\Task;

/**
 * «Escriba Virtual»'s Meetings and their Pieces (spec ia#53): a Secretario de actas starts a
 * Meeting and uploads its Pieces, each transcribed by the Speech model through ModelGateway; the
 * Piece's text comes back through TaskListener. A Meeting is its Secretario's alone: to anyone else
 * it does not exist.
 *
 * @psalm-import-type IaEscribaMeeting from ResponseDefinitions
 * @psalm-import-type IaPiece from ResponseDefinitions
 */
class Meetings {
	/** The longest Piece, in milliseconds: the browser cuts one on a pause, at 30 s at the latest. */
	public const MAX_DURATION = 30_000;
	/** The largest Piece, in bytes: 30 s of 16 kHz mono 16-bit WAV is under 1 MB. */
	public const MAX_BYTES = 2 * 1024 * 1024;

	public function __construct(
		private MeetingMapper $meetings,
		private PieceMapper $pieces,
		private Recordings $recordings,
		private ModelGateway $model,
		private Access $access,
		private ITimeFactory $time,
	) {
	}

	/**
	 * Starts recording a Meeting of $userId's, titled $title, whose Acta goes to the folder $folder.
	 *
	 * @return IaEscribaMeeting
	 * @throws Refused without consent, a title or a folder they can open, or a folder in the «Recursos Humanos» folder
	 */
	public function start(string $userId, string $title, int $folder, bool $consent): array {
		if (!$consent) {
			throw new Refused('Confirma que avisaste a los presentes que la reunión se graba.');
		}
		$title = Actions::name($title, 'la reunión');
		if ($this->access->chosen($userId, $folder, 'folder') === null) {
			throw new Refused(Actions::NO_FOLDER);
		}
		$meeting = new Meeting();
		$meeting->setSecretary($userId);
		$meeting->setTitle($title);
		$meeting->setFolder($folder);
		$meeting->setState(Meeting::RECORDING);
		$meeting->setStartedAt($this->time->getTime());
		$this->meetings->insert($meeting);
		return $this->view($meeting, -1);
	}

	/**
	 * $userId's Meeting $id, with its Pieces after the sequence number $since.
	 *
	 * @return IaEscribaMeeting
	 * @throws DoesNotExistException when it is not theirs
	 */
	public function one(string $userId, int $id, int $since): array {
		return $this->view($this->meetings->ofSecretary($userId, $id), $since);
	}

	/**
	 * Takes the Piece $sequence of $userId's Meeting $id: its WAV $audio, where it starts in recording
	 * time and how long it lasts, in milliseconds. The same sequence number again is the Piece
	 * already taken, unchanged.
	 *
	 * @return array{piece: IaPiece, created: bool}
	 * @throws DoesNotExistException when the Meeting is not theirs
	 * @throws Refused when a number is out of bounds or the audio is no WAV or too large
	 */
	public function upload(string $userId, int $id, int $sequence, int $offset, int $duration, string $audio): array {
		$meeting = $this->meetings->ofSecretary($userId, $id);
		if ($sequence < 0 || $offset < 0) {
			throw new Refused('El número y el inicio de la pieza no pueden ser negativos.');
		}
		if ($duration <= 0 || $duration > self::MAX_DURATION) {
			throw new Refused('La pieza debe durar más de 0 y hasta 30 segundos.');
		}
		if (strlen($audio) > self::MAX_BYTES) {
			throw new Refused('La pieza no puede pesar más de 2 MB.');
		}
		if (!str_starts_with($audio, 'RIFF') || substr($audio, 8, 4) !== 'WAVE') {
			throw new Refused('La pieza debe ser un archivo WAV.');
		}
		$piece = $this->pieces->bySequence($meeting->getId(), $sequence);
		if ($piece !== null) {
			return ['piece' => $this->pieceView($piece), 'created' => false];
		}
		$piece = new Piece();
		$piece->setMeetingId($meeting->getId());
		$piece->setSequence($sequence);
		$piece->setOffsetMs($offset);
		$piece->setDurationMs($duration);
		$piece->setState(Piece::TRANSCRIBING);
		$this->pieces->insert($piece);
		$file = $this->recordings->putAudio($meeting->getId(), $sequence, $audio);
		$piece->setTaskId($this->model->transcribe($piece->getId(), $file));
		$this->pieces->update($piece);
		return ['piece' => $this->pieceView($piece), 'created' => true];
	}

	/**
	 * Takes the outcome of the Piece $pieceId's task: its text, stored in the Recordings account's
	 * home, or its failure. The task is deleted either way, once the text is stored.
	 */
	public function take(int $pieceId, Task $task, bool $failed): void {
		$piece = $this->pieces->byId($pieceId);
		if ($piece !== null) {
			if (!$failed) {
				$this->recordings->putText($piece->getMeetingId(), $piece->getSequence(), (string)($task->getOutput()['output'] ?? ''));
			}
			$piece->setState($failed ? Piece::FAILED : Piece::DONE);
			$piece->setTaskId(null);
			$this->pieces->update($piece);
		}
		$this->model->forget($task);
	}

	/** @return IaEscribaMeeting */
	private function view(Meeting $meeting, int $since): array {
		return [
			'id' => $meeting->getId(),
			'title' => $meeting->getTitle(),
			'folder' => $meeting->getFolder(),
			'state' => $meeting->getState(),
			'startedAt' => $meeting->getStartedAt(),
			'pieces' => array_map($this->pieceView(...), $this->pieces->after($meeting->getId(), $since)),
		];
	}

	/** @return IaPiece */
	private function pieceView(Piece $piece): array {
		return [
			'sequence' => $piece->getSequence(),
			'offset' => $piece->getOffsetMs(),
			'duration' => $piece->getDurationMs(),
			'state' => $piece->getState(),
			'text' => $piece->getState() === Piece::DONE ? $this->recordings->text($piece->getMeetingId(), $piece->getSequence()) : null,
		];
	}
}
