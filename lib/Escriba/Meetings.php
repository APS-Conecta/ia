<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Escriba;

use OCA\Ia\Access\Access;
use OCA\Ia\Action\Actions;
use OCA\Ia\AppInfo\Application;
use OCA\Ia\Db\Meeting;
use OCA\Ia\Db\MeetingMapper;
use OCA\Ia\Db\Piece;
use OCA\Ia\Db\PieceMapper;
use OCA\Ia\Forbidden;
use OCA\Ia\Model\Health;
use OCA\Ia\Model\ModelGateway;
use OCA\Ia\Reading\TextReader;
use OCA\Ia\Refused;
use OCA\Ia\ResponseDefinitions;
use OCA\Ia\Settings\Settings;
use OCA\Ia\Unavailable;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;
use OCP\Notification\IManager as INotificationManager;
use OCP\TaskProcessing\Task;
use Throwable;

/**
 * «Escriba Virtual»'s Meetings and their Pieces (spec ia#53): a Secretario de actas starts a
 * Meeting, one at a time, may pause and resume it, and uploads its Pieces, each transcribed by the Speech model through ModelGateway; the
 * Piece's text comes back through TaskListener. The recording page sends a heartbeat; a Meeting
 * whose page falls silent, or whose Secretario no longer uses «IA» while it is recording or paused,
 * becomes Interrumpida at the run engine's tick, and its Secretario may
 * continue it («Continuar grabación») or end it; they are reminded of it once Off hours have ended
 * since the cut, an admin may end it or delete it from «Estado», and FORGOTTEN after the cut it
 * ends by itself. Once the Meeting has ended and every Piece is
 * settled, its Acta is written (ActaRun). On a ready Acta its Secretario hears any Piece, has the
 * Acta written again («Rehacer acta») and finalizes it («Finalizar»); the retention job finalizes
 * it a day after it was saved (KEEP). A Meeting is its Secretario's alone: to anyone else it
 * does not exist. Every action of a person is refused while «Escriba Virtual» is off for them
 * (Access::escriba).
 *
 * @psalm-import-type IaEscribaMeeting from ResponseDefinitions
 * @psalm-import-type IaEscribaMeetingItem from ResponseDefinitions
 * @psalm-import-type IaPiece from ResponseDefinitions
 * @psalm-import-type IaActaFile from ResponseDefinitions
 * @psalm-import-type IaCarryOver from ResponseDefinitions
 */
class Meetings {
	/** The longest Piece, in milliseconds: the browser cuts one on a pause, at 30 s at the latest. */
	public const MAX_DURATION = 30_000;
	/** The largest Piece, in bytes: 30 s of 16 kHz mono 16-bit WAV is under 1 MB. */
	public const MAX_BYTES = 2 * 1024 * 1024;
	/** The longest Recording, in milliseconds of recording time (paused time left out): 3 hours. The browser ends the Meeting there; a Piece past it is refused. */
	public const MAX_RECORDING = 3 * 3600 * 1000;
	private const OFF = '«Escriba Virtual» no está disponible para ti. Pide a quien administra «IA» que te lo active.';
	private const NOT_RECORDING = 'Esta reunión no se está grabando.';
	/** The most characters a typed Lugar or Preside takes. */
	public const MAX_LINE = 200;
	/** The most characters typed Asistentes, «Se excusan» or a Tabla take, their line breaks included. */
	public const MAX_LIST = 4000;
	/** Seconds without a heartbeat after which a recording or paused Meeting is Interrumpida: 2 minutes. */
	public const SILENT = 120;
	/** Seconds after its cut at which an Interrumpida Meeting nobody continued or ended ends by itself: 7 days. */
	public const FORGOTTEN = 7 * 24 * 60 * 60;
	/** Seconds a ready Acta's Recording and Transcript are kept, unless its Secretario finalizes it first: a day. */
	public const KEEP = 24 * 60 * 60;
	/** Bytes free on the Recordings' disk under which a Meeting can't start. */
	public const MIN_FREE = 1024 ** 3;
	private const NOT_READY = 'Esta acta todavía no está lista o ya se finalizó.';
	private const NOT_INTERRUPTED = 'Esta reunión no está interrumpida.';
	private const NO_ACTA = 'Esa reunión ya no tiene su acta: elige otra acta anterior.';

	public function __construct(
		private MeetingMapper $meetings,
		private PieceMapper $pieces,
		private Recordings $recordings,
		private ModelGateway $model,
		private ActaRun $actas,
		private Access $access,
		private Destinations $destinations,
		private Settings $settings,
		private INotificationManager $notifications,
		private TextReader $reader,
		private ITimeFactory $time,
		private Health $health,
	) {
	}

	/**
	 * Whether «Escriba Virtual» shows to $userId: it is on for them (Access::escriba) and a provider
	 * takes the Speech model's `core:audio2text` tasks.
	 */
	public function offered(string $userId): bool {
		return $this->access->escriba($userId) && $this->model->speechAvailable();
	}

	/**
	 * $userId's Meetings, newest first.
	 *
	 * @return list<IaEscribaMeetingItem>
	 * @throws Forbidden while «Escriba Virtual» is off for them
	 */
	public function mine(string $userId): array {
		$this->allowed($userId);
		return array_map($this->item(...), $this->meetings->bySecretary($userId));
	}

	/**
	 * Starts recording a Meeting of $userId's, titled $title, whose Acta goes to the Destination $folder,
	 * with the rest of the header they typed: the place, who presides, the Asistentes, those who
	 * sent apologies («Se excusan») and the Tabla, each optional, a list one item per line. Each
	 * field is kept as typed, its lines trimmed and the blank ones left out.
	 *
	 * @return IaEscribaMeeting
	 * @throws Forbidden while «Escriba Virtual» is off for them
	 * @throws Refused without consent, a title or a folder that is no Destination they can create files in, with a folder in the «Recursos Humanos» folder, with a typed field over its limit, or under MIN_FREE free on the Recordings' disk
	 * @throws StillRecording while they are recording another Meeting or have it paused
	 */
	public function start(string $userId, string $title, int $folder, bool $consent, string $place, string $presides, string $attendees, string $excused, string $tabla): array {
		$this->allowed($userId);
		if (!$consent) {
			throw new Refused('Confirma que avisaste a los presentes que la reunión se graba.');
		}
		$title = Actions::name($title, 'la reunión');
		$place = self::typed($place, self::MAX_LINE, 'Lugar');
		$presides = self::typed($presides, self::MAX_LINE, 'Preside');
		$attendees = self::typed($attendees, self::MAX_LIST, 'Asistentes');
		$excused = self::typed($excused, self::MAX_LIST, 'Se excusan');
		$tabla = self::typed($tabla, self::MAX_LIST, 'Tabla');
		$this->destinations->writable($userId, $folder);
		$free = $this->recordings->space()['free'];
		if ($free !== null && $free < self::MIN_FREE) {
			throw new Refused('No hay espacio para grabar: quedan menos de ' . intdiv(self::MIN_FREE, 1024 ** 3) . ' GB libres en el disco de las grabaciones. Pide a quien administra «IA» que libere espacio.');
		}
		$running = $this->meetings->running($userId);
		if ($running !== null) {
			throw new StillRecording($running);
		}
		$meeting = new Meeting();
		$meeting->setSecretary($userId);
		$meeting->setTitle($title);
		$meeting->setPlace($place);
		$meeting->setPresides($presides);
		$meeting->setAttendees($attendees);
		$meeting->setExcused($excused);
		$meeting->setTabla($tabla);
		$meeting->setFolder($folder);
		$meeting->setState(Meeting::RECORDING);
		$meeting->setStartedAt($this->time->getTime());
		$meeting->setHeartbeatAt($meeting->getStartedAt());
		$this->meetings->insert($meeting);
		return $this->view($meeting, -1);
	}

	/**
	 * $userId's Meeting $id, with its Pieces after the sequence number $since.
	 *
	 * @return IaEscribaMeeting
	 * @throws Forbidden while «Escriba Virtual» is off for them
	 * @throws DoesNotExistException when it is not theirs
	 */
	public function one(string $userId, int $id, int $since): array {
		return $this->view($this->own($userId, $id), $since);
	}

	/**
	 * What $userId's Meeting $id carries over as the Acta anterior of a new one (ADR 0004): its
	 * typed title, place, who presides and Asistentes, its Destination while they can open it,
	 * and for the Tabla the Pendientes and Acuerdos its Acta file holds now, as people corrected
	 * it; a heading the file no longer has offers nothing and is named in a notice.
	 *
	 * @return IaCarryOver
	 * @throws DoesNotExistException when it is not theirs
	 * @throws Refused when it has no Acta file they can open, the file can't be read, or it is in the «Recursos Humanos» folder
	 */
	public function carryOver(string $userId, int $id): array {
		$meeting = $this->meetings->ofSecretary($userId, $id);
		$file = $meeting->getActaFile() === null ? null : $this->access->chosen($userId, $meeting->getActaFile(), 'file', byHand: true);
		if (!$file instanceof File) {
			throw new Refused(self::NO_ACTA);
		}
		$acta = $this->reader->read($file);
		$pendientes = $acta->section(ActaFile::PENDIENTES);
		$acuerdos = $acta->section(ActaFile::ACUERDOS);
		$destination = $this->access->node($userId, $meeting->getFolder(), 'folder', byHand: true);
		return [
			'title' => $meeting->getTitle(),
			'place' => (string)$meeting->getPlace(),
			'presides' => (string)$meeting->getPresides(),
			'attendees' => (string)$meeting->getAttendees(),
			'folder' => $destination === null ? null : ['id' => $destination->getId(), 'name' => $destination->getName()],
			'items' => [
				...array_map(static fn (string $pendiente): string => "Pendiente: $pendiente", ActaFile::lines($pendientes)),
				...self::acuerdos((string)$acuerdos),
			],
			'notices' => array_values(array_filter([
				$pendientes === null ? 'El acta anterior ya no tiene el título «' . ActaFile::PENDIENTES . '»: no se ofrece ningún pendiente.' : null,
				$acuerdos === null ? 'El acta anterior ya no tiene el título «' . ActaFile::ACUERDOS . '»: no se ofrece ningún acuerdo.' : null,
			])),
		];
	}

	/**
	 * Pauses $userId's Meeting $id: its browser captures nothing until it is resumed.
	 *
	 * @return IaEscribaMeeting
	 * @throws Forbidden while «Escriba Virtual» is off for them
	 * @throws DoesNotExistException when it is not theirs
	 * @throws Refused when it is not recording
	 */
	public function pause(string $userId, int $id): array {
		return $this->move($userId, $id, Meeting::RECORDING, Meeting::PAUSED, self::NOT_RECORDING);
	}

	/**
	 * Resumes $userId's paused Meeting $id.
	 *
	 * @return IaEscribaMeeting
	 * @throws Forbidden while «Escriba Virtual» is off for them
	 * @throws DoesNotExistException when it is not theirs
	 * @throws Refused when it is not paused
	 */
	public function resume(string $userId, int $id): array {
		return $this->move($userId, $id, Meeting::PAUSED, Meeting::RECORDING, 'Esta reunión no está en pausa.');
	}

	/**
	 * «Silenciar»: $userId's recording Meeting $id sends no sound from $offset ms of its recording time; its clock, state and heartbeat go on.
	 *
	 * @return IaEscribaMeeting
	 * @throws Forbidden while «Escriba Virtual» is off for them
	 * @throws DoesNotExistException when it is not theirs
	 * @throws Refused when it is not recording, is muted already, or $offset is out of bounds
	 */
	public function mute(string $userId, int $id, int $offset): array {
		$meeting = $this->own($userId, $id);
		if ($meeting->getState() !== Meeting::RECORDING) {
			throw new Refused(self::NOT_RECORDING);
		}
		if ($offset < 0 || $offset > self::MAX_RECORDING || $this->open($meeting) !== null) {
			throw new Refused('No se puede silenciar la reunión en este momento.');
		}
		$meeting->setMuted(json_encode([...$this->stretches($meeting), [$offset, null, $this->time->getTime()]]));
		$this->meetings->update($meeting);
		return $this->view($meeting, -1);
	}

	/**
	 * «Activar sonido»: $userId's muted Meeting $id sounds again from $offset ms of its recording time.
	 *
	 * @return IaEscribaMeeting
	 * @throws Forbidden while «Escriba Virtual» is off for them
	 * @throws DoesNotExistException when it is not theirs
	 * @throws Refused when it is not recording and muted, or $offset is before the mute or past MAX_RECORDING
	 */
	public function unmute(string $userId, int $id, int $offset): array {
		$meeting = $this->own($userId, $id);
		$open = $this->open($meeting);
		if ($meeting->getState() !== Meeting::RECORDING || $open === null || $offset < $open[0] || $offset > self::MAX_RECORDING) {
			throw new Refused('Esta reunión no está silenciada.');
		}
		$this->endStretch($meeting, $offset);
		$this->meetings->update($meeting);
		return $this->view($meeting, -1);
	}

	/**
	 * The heartbeat of the page recording $userId's Meeting $id: it is alive, recording or paused.
	 *
	 * @return IaEscribaMeetingItem
	 * @throws Forbidden while «Escriba Virtual» is off for them
	 * @throws DoesNotExistException when it is not theirs
	 * @throws Refused when it is neither recording nor paused: an Interrumpida one goes on only by «Continuar grabación»
	 */
	public function heartbeat(string $userId, int $id): array {
		$meeting = $this->own($userId, $id);
		if (!in_array($meeting->getState(), [Meeting::RECORDING, Meeting::PAUSED], true)) {
			throw new Refused(self::NOT_RECORDING);
		}
		$meeting->setHeartbeatAt($this->time->getTime());
		$this->meetings->update($meeting);
		return $this->item($meeting);
	}

	/**
	 * Makes Interrumpida every Meeting recording or paused whose page has sent no heartbeat for
	 * SILENT seconds, or whose Secretario no longer uses «IA», which refuses its heartbeats: the run
	 * engine's tick. Its Pieces stay.
	 */
	public function interruptSilent(): void {
		$now = $this->time->getTime();
		foreach ($this->meetings->allRunning() as $meeting) {
			if ($meeting->getHeartbeatAt() > $now - self::SILENT && $this->access->uses($meeting->getSecretary())) {
				continue;
			}
			$meeting->setState(Meeting::INTERRUPTED);
			$this->endStretch($meeting, null, $meeting->getHeartbeatAt());
			$this->meetings->update($meeting);
		}
	}

	/**
	 * «Continuar grabación»: $userId's Interrumpida Meeting $id records again, its next Piece after
	 * its last one.
	 *
	 * @return IaEscribaMeeting
	 * @throws Forbidden while «Escriba Virtual» is off for them
	 * @throws DoesNotExistException when it is not theirs
	 * @throws Refused when it is not Interrumpida
	 * @throws StillRecording while they are recording another Meeting or have it paused
	 */
	public function continueRecording(string $userId, int $id): array {
		$meeting = $this->own($userId, $id);
		if ($meeting->getState() !== Meeting::INTERRUPTED) {
			throw new Refused(self::NOT_INTERRUPTED);
		}
		$running = $this->meetings->running($userId);
		if ($running !== null) {
			throw new StillRecording($running);
		}
		$meeting->setState(Meeting::RECORDING);
		$meeting->setHeartbeatAt($this->time->getTime());
		$this->meetings->update($meeting);
		return $this->view($meeting, -1);
	}

	/**
	 * Ends $userId's Meeting $id: it stops recording, its Pieces are transcribed, and its Acta is
	 * written once they all are. An Interrumpida one («Terminar y escribir el acta») ended when its
	 * page last answered.
	 *
	 * @return IaEscribaMeeting
	 * @throws Forbidden while «Escriba Virtual» is off for them
	 * @throws DoesNotExistException when it is not theirs
	 * @throws Refused when it has already ended
	 */
	public function end(string $userId, int $id): array {
		$meeting = $this->own($userId, $id);
		if (!in_array($meeting->getState(), [Meeting::RECORDING, Meeting::PAUSED, Meeting::INTERRUPTED], true)) {
			throw new Refused('Esta reunión ya terminó.');
		}
		$this->close($meeting);
		return $this->view($meeting, -1);
	}

	/**
	 * An admin's «Terminar y escribir el acta» from «Estado» on the Interrumpida Meeting $id, whoever
	 * its Secretario is: it ends as its Secretario's own does.
	 *
	 * @throws DoesNotExistException when there is no such Meeting
	 * @throws Refused when it is not Interrumpida
	 */
	public function endInterrupted(int $id): void {
		$this->close($this->interrupted($id));
	}

	/**
	 * An admin's «Borrar grabación» from «Estado» on the Interrumpida Meeting $id: its folder in the
	 * Recordings account's home goes first, then its Pieces, then the Meeting itself, so that a
	 * failure leaves it Interrumpida for the next try. No Acta is written.
	 *
	 * @throws DoesNotExistException when there is no such Meeting
	 * @throws Refused when it is not Interrumpida
	 */
	public function erase(int $id): void {
		$meeting = $this->interrupted($id);
		$this->recordings->remove($meeting->getId());
		$this->pieces->forgetMeeting($meeting->getId());
		$this->meetings->delete($meeting);
		$this->notifications->markProcessed($this->notifications->createNotification()->setApp(Application::APP_ID)->setObject('meeting', (string)$id));
	}

	/**
	 * The run engine's tick: every Interrumpida Meeting whose endsBy has come ends as its
	 * Secretario's «Terminar y escribir el acta» would end it, and its Acta is written.
	 */
	public function endForgotten(): void {
		$now = $this->time->getTime();
		foreach ($this->meetings->interrupted() as $meeting) {
			if (self::endsBy($meeting) <= $now) {
				$this->close($meeting);
			}
		}
	}

	/** When the Interrumpida Meeting ends by itself if nobody continues or ends it: FORGOTTEN after its cut, its page's last heartbeat. */
	public static function endsBy(Meeting $meeting): int {
		return (int)$meeting->getHeartbeatAt() + self::FORGOTTEN;
	}

	/**
	 * The run engine's tick: the Secretario de actas of each Interrumpida Meeting cut before the
	 * last Off hours ended is notified, once per cut, while «Escriba Virtual» shows to them
	 * (offered): a reminder waits while it is off for them or no provider takes the Speech model's
	 * tasks.
	 */
	public function remind(): void {
		$now = $this->time->getDateTime();
		$ended = $this->settings->offHoursEnded($now);
		foreach ($this->meetings->interrupted() as $meeting) {
			$cut = (int)$meeting->getHeartbeatAt();
			// A «Continuar grabación» moves the cut on, so the next cut is reminded of again.
			if ($cut >= $ended || $meeting->getRemindedCut() === $cut || !$this->offered($meeting->getSecretary())) {
				continue;
			}
			$meeting->setRemindedCut($cut);
			$this->meetings->update($meeting);
			$this->notifications->notify($this->notifications->createNotification()
				->setApp(Application::APP_ID)
				->setUser($meeting->getSecretary())
				->setObject('meeting', (string)$meeting->getId())
				->setDateTime($now)
				->setSubject('meeting_interrupted', ['name' => $meeting->getTitle()]));
		}
	}

	/**
	 * «Rehacer acta» on $userId's Meeting $id: the Model writes its Acta again from the kept
	 * Transcript, into a new file beside the last one, which stays as it is.
	 *
	 * @return IaEscribaMeeting
	 * @throws Forbidden while «Escriba Virtual» is off for them
	 * @throws DoesNotExistException when it is not theirs
	 * @throws Refused when its Acta is not ready
	 */
	public function redo(string $userId, int $id): array {
		$meeting = $this->own($userId, $id);
		if ($meeting->getState() !== Meeting::READY || !$this->actas->again($meeting)) {
			throw new Refused(self::NOT_READY);
		}
		return $this->view($meeting, -1);
	}

	/**
	 * «Finalizar» on $userId's Meeting $id: its Recording and Transcript are deleted, and it is
	 * Finalizada; its Acta files stay.
	 *
	 * @return IaEscribaMeeting
	 * @throws Forbidden while «Escriba Virtual» is off for them
	 * @throws DoesNotExistException when it is not theirs
	 * @throws Refused when its Acta is not ready
	 */
	public function finalize(string $userId, int $id): array {
		$meeting = $this->own($userId, $id);
		if ($meeting->getState() !== Meeting::READY) {
			throw new Refused(self::NOT_READY);
		}
		$this->finish($meeting, Meeting::BY_SECRETARY);
		return $this->view($meeting, -1);
	}

	/** The retention job: every Meeting whose Acta was saved KEEP or more before $now is Finalizada. */
	public function finalizeKept(int $now): void {
		foreach ($this->meetings->readySince($now - self::KEEP) as $meeting) {
			$this->finish($meeting, Meeting::BY_RETENTION);
		}
	}

	/**
	 * The WAV audio of the Piece $sequence of $userId's Meeting $id, as it was uploaded.
	 *
	 * @throws Forbidden while «Escriba Virtual» is off for them
	 * @throws DoesNotExistException when the Meeting is not theirs or has no such Piece
	 */
	public function audio(string $userId, int $id, int $sequence): string {
		$meeting = $this->own($userId, $id);
		if ($this->pieces->bySequence($meeting->getId(), $sequence) === null) {
			throw new DoesNotExistException('No such Piece');
		}
		return $this->recordings->audio($meeting->getId(), $sequence);
	}

	/**
	 * Takes the Piece $sequence of $userId's Meeting $id: its WAV $audio, where it starts in recording
	 * time and how long it lasts, in milliseconds. The same sequence number again is the Piece
	 * already taken, unchanged.
	 *
	 * @return array{piece: IaPiece, created: bool}
	 * @throws Forbidden while «Escriba Virtual» is off for them
	 * @throws DoesNotExistException when the Meeting is not theirs
	 * @throws Refused when a number is out of bounds, the Piece ends past MAX_RECORDING, or the audio is no WAV or too large
	 * @throws Unavailable when no provider takes the Speech model's `core:audio2text` tasks
	 */
	public function upload(string $userId, int $id, int $sequence, int $offset, int $duration, string $audio): array {
		$meeting = $this->own($userId, $id);
		if ($sequence < 0 || $offset < 0) {
			throw new Refused('El número y el inicio de la pieza no pueden ser negativos.');
		}
		if ($duration <= 0 || $duration > self::MAX_DURATION) {
			throw new Refused('La pieza debe durar más de 0 y hasta 30 segundos.');
		}
		if ($offset + $duration > self::MAX_RECORDING) {
			throw new Refused('Una reunión se graba hasta 3 horas.');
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
		if (!$this->model->speechAvailable()) {
			throw new Unavailable('El modelo de voz no está disponible. La pieza se enviará de nuevo en unos segundos.');
		}
		$piece = new Piece();
		$piece->setMeetingId($meeting->getId());
		$piece->setSequence($sequence);
		$piece->setOffsetMs($offset);
		$piece->setDurationMs($duration);
		$piece->setState(Piece::TRANSCRIBING);
		$this->pieces->insert($piece);
		try {
			$file = $this->recordings->putAudio($meeting->getId(), $sequence, $audio);
			$piece->setTaskId($this->model->transcribe($piece->getId(), $file));
		} catch (Throwable $e) {
			// No Piece is left without a task: the same sequence number again is taken anew.
			$this->pieces->delete($piece);
			$this->recordings->removeAudio($meeting->getId(), $sequence);
			throw $e;
		}
		$this->pieces->update($piece);
		return ['piece' => $this->pieceView($piece), 'created' => true];
	}

	/**
	 * Takes the outcome of the Piece $pieceId's task: its text, stored in the Recordings account's
	 * home, or its failure. The task is deleted either way, once the text is stored and before the
	 * Piece's state; but a failure the nightly backup explains stays for recover().
	 */
	public function take(int $pieceId, Task $task, bool $failed): void {
		$piece = $this->pieces->byId($pieceId);
		if ($piece !== null && $failed && $this->health->interrupted((int)$task->getScheduledAt())) {
			return;
		}
		if ($piece !== null && !$failed) {
			$this->recordings->putText($piece->getMeetingId(), $piece->getSequence(), (string)($task->getOutput()['output'] ?? ''));
		}
		$this->model->forget($task);
		if ($piece !== null) {
			$this->settle($piece, $failed ? Piece::FAILED : Piece::DONE);
		}
	}

	/**
	 * The run engine's triage of a Piece being transcribed (Runs::tick), as for a Run's task
	 * (ModelGateway::outcome): an answer whose event was lost is taken; a task that is gone, failed,
	 * was cancelled or got stuck fails the Piece.
	 * One that the nightly backup explains is asked for again once the pause is over.
	 */
	public function recover(Piece $piece): void {
		// Read before outcome(), which deletes the task of a failure.
		$asked = $this->model->task((int)$piece->getTaskId());
		$cut = $asked !== null && $this->health->interrupted((int)$asked->getScheduledAt());
		$task = $cut && $this->health->paused(false) ? null : $this->model->outcome($piece->getTaskId());
		if ($task === null) {
			return;
		}
		if ($task === false && $cut) {
			$piece->setTaskId($this->model->transcribe($piece->getId(), (int)$asked->getInput()['input']));
			$this->pieces->update($piece);
			return;
		}
		if ($task === false) {
			$this->settle($piece, Piece::FAILED);
			return;
		}
		$this->take($piece->getId(), $task, false);
	}

	/**
	 * Ends the Meeting: it stops recording, its Pieces are transcribed, and its Acta is written once
	 * they all are. An Interrumpida one ended when its page last answered.
	 */
	private function close(Meeting $meeting): void {
		$meeting->setEndedAt($meeting->getState() === Meeting::INTERRUPTED ? (int)$meeting->getHeartbeatAt() : $this->time->getTime());
		$this->endStretch($meeting, null);
		$meeting->setState(Meeting::TRANSCRIBING);
		$this->meetings->update($meeting);
		$this->writeWhenSettled($meeting);
	}

	/**
	 * The Interrumpida Meeting $id, whoever its Secretario is.
	 *
	 * @throws DoesNotExistException when there is no such Meeting
	 * @throws Refused when it is not Interrumpida
	 */
	private function interrupted(int $id): Meeting {
		$meeting = $this->meetings->byId($id) ?? throw new DoesNotExistException('No such Meeting');
		if ($meeting->getState() !== Meeting::INTERRUPTED) {
			throw new Refused(self::NOT_INTERRUPTED);
		}
		return $meeting;
	}

	/**
	 * Moves $userId's Meeting $id from the state $from to $to.
	 *
	 * @return IaEscribaMeeting
	 * @throws Forbidden while «Escriba Virtual» is off for them
	 * @throws DoesNotExistException when it is not theirs
	 * @throws Refused with $refusal when it is not in $from
	 */
	private function move(string $userId, int $id, string $from, string $to, string $refusal): array {
		$meeting = $this->own($userId, $id);
		if ($meeting->getState() !== $from) {
			throw new Refused($refusal);
		}
		$meeting->setState($to);
		$this->endStretch($meeting, null);
		$this->meetings->update($meeting);
		return $this->view($meeting, -1);
	}

	/** @return list<array{0: int, 1: ?int, 2: int}> the Meeting's muted stretches */
	private function stretches(Meeting $meeting): array {
		return json_decode((string)($meeting->getMuted() ?? '[]'), true);
	}

	/** @return ?array{0: int, 1: null, 2: int} the Meeting's muted stretch still open, if any */
	private function open(Meeting $meeting): ?array {
		$last = $this->stretches($meeting)[count($this->stretches($meeting)) - 1] ?? null;
		return $last !== null && $last[1] === null ? $last : null;
	}

	/** Ends the open muted stretch, if any, at $end ms of recording time, or after the time it has been open until the Unix time $at (now). */
	private function endStretch(Meeting $meeting, ?int $end, ?int $at = null): void {
		[$from, , $since] = $this->open($meeting) ?? [null, null, null];
		if ($from !== null) {
			$stretches = $this->stretches($meeting);
			$stretches[array_key_last($stretches)][1] = min(self::MAX_RECORDING, $end ?? $from + max(0, ($at ?? $this->time->getTime()) - $since) * 1000) - $from;
			$meeting->setMuted(json_encode($stretches));
		}
	}

	/** @return string a muted stretch of $ms ms (null while open) as the Transcript marks it */
	private static function mark(?int $ms): string {
		return match (true) {
			$ms === null => '(silenciado)',
			$ms < 60_000 => '(silenciado menos de 1 min)',
			default => '(silenciado ' . intdiv($ms, 60_000) . ' min)',
		};
	}

	/** Ends the Piece $piece as $state, with no task; the last one of an ended Meeting has its Acta written. */
	private function settle(Piece $piece, string $state): void {
		$piece->setState($state);
		$piece->setTaskId(null);
		$this->pieces->update($piece);
		$this->writeWhenSettled($this->meetings->byId($piece->getMeetingId()));
	}

	/**
	 * Opens the Run of the Meeting's Acta once it has ended and no Piece of it is being transcribed.
	 * Ending a Meeting and settling its last Piece each store their change before they look at the
	 * other's, so at least one of them opens it.
	 */
	private function writeWhenSettled(?Meeting $meeting): void {
		if ($meeting?->getState() !== Meeting::TRANSCRIBING) {
			return;
		}
		$transcribing = array_filter($this->pieces->after($meeting->getId(), -1), static fn (Piece $piece): bool => $piece->getState() === Piece::TRANSCRIBING);
		if ($transcribing === []) {
			$this->actas->open($meeting);
		}
	}

	/**
	 * The Meeting is Finalizada by $by: its folder in the Recordings account's home is deleted first,
	 * then its Pieces, so that a failure leaves it ready for the next try.
	 *
	 * @param Meeting::BY_* $by
	 */
	private function finish(Meeting $meeting, string $by): void {
		$this->recordings->remove($meeting->getId());
		$this->pieces->forgetMeeting($meeting->getId());
		$meeting->setState(Meeting::FINALIZADA);
		$meeting->setFinalizedAt($this->time->getTime());
		$meeting->setFinalizedBy($by);
		$this->meetings->update($meeting);
	}

	/** @throws Forbidden while «Escriba Virtual» is off for $userId */
	private function allowed(string $userId): void {
		if (!$this->access->escriba($userId)) {
			throw new Forbidden(self::OFF);
		}
	}

	/**
	 * $userId's Meeting $id.
	 *
	 * @throws Forbidden while «Escriba Virtual» is off for them
	 * @throws DoesNotExistException when it is not theirs
	 */
	private function own(string $userId, int $id): Meeting {
		$this->allowed($userId);
		return $this->meetings->ofSecretary($userId, $id);
	}

	/**
	 * «Seguimiento del acuerdo N: …» for each row of the Acuerdos table, N its «N°» cell, or
	 * «Seguimiento de un acuerdo: …» when that cell is empty; the header row, a row whose Acuerdo
	 * is empty and a line that is no row are left out.
	 *
	 * @return list<string>
	 */
	private static function acuerdos(string $section): array {
		$items = [];
		foreach (explode("\n", $section) as $row) {
			[$number, $acuerdo] = explode("\t", $row) + [1 => ''];
			if ($acuerdo !== '' && $number !== 'N°') {
				$items[] = ($number === '' ? 'Seguimiento de un acuerdo: ' : "Seguimiento del acuerdo $number: ") . $acuerdo;
			}
		}
		return $items;
	}

	/**
	 * A typed field of the header, its lines trimmed and the blank ones left out.
	 *
	 * @throws Refused when it is longer than $max characters, naming the field $label
	 */
	private static function typed(string $text, int $max, string $label): string {
		$text = implode("\n", ActaFile::lines($text));
		if (mb_strlen($text) > $max) {
			throw new Refused("«{$label}» puede tener hasta $max caracteres.");
		}
		return $text;
	}

	/** @return IaEscribaMeeting */
	private function view(Meeting $meeting, int $since): array {
		return $this->item($meeting) + [
			'pieces' => array_map($this->pieceView(...), $this->pieces->after($meeting->getId(), $since)),
		];
	}

	/** @return IaEscribaMeetingItem */
	private function item(Meeting $meeting): array {
		return [
			'id' => $meeting->getId(),
			'title' => $meeting->getTitle(),
			'folder' => $meeting->getFolder(),
			'state' => $meeting->getState(),
			'startedAt' => $meeting->getStartedAt(),
			'endedAt' => $meeting->getEndedAt(),
			'readyAt' => $meeting->getReadyAt(),
			'keptUntil' => $meeting->getState() === Meeting::READY ? $meeting->getReadyAt() + self::KEEP : null,
			'endsBy' => $meeting->getState() === Meeting::INTERRUPTED ? self::endsBy($meeting) : null,
			'finalizedAt' => $meeting->getFinalizedAt(),
			'finalizedBy' => $meeting->getFinalizedBy(),
			'acta' => $this->acta($meeting),
			'muted' => array_map(static fn (array $s): array => ['offset' => $s[0], 'duration' => $s[1], 'mark' => self::mark($s[1])], $this->stretches($meeting)),
		];
	}

	/** @return ?IaActaFile the Meeting's Acta file, as its Secretario finds it now; null before it is saved or once it is gone */
	private function acta(Meeting $meeting): ?array {
		$file = $meeting->getActaFile() === null ? null : $this->access->file($meeting->getSecretary(), $meeting->getActaFile(), byHand: true);
		return $file === null ? null : [
			'fileId' => $file->getId(),
			'name' => $file->getName(),
			'folder' => ltrim($this->access->path($meeting->getSecretary(), $file->getParent()), '/'),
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
