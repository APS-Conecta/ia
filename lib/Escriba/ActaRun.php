<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Escriba;

use OCA\Ia\Access\Access;
use OCA\Ia\AppInfo\Application;
use OCA\Ia\Db\Meeting;
use OCA\Ia\Db\MeetingMapper;
use OCA\Ia\Db\Piece;
use OCA\Ia\Db\PieceMapper;
use OCA\Ia\Db\Run;
use OCA\Ia\Db\RunMapper;
use OCA\Ia\Model\ModelGateway;
use OCA\Ia\Run\Kind;
use OCA\Ia\Run\Steps;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception;
use OCP\Files\Folder;
use OCP\Files\NotFoundException;
use OCP\Notification\IManager as INotificationManager;
use OCP\TaskProcessing\Task;
use Throwable;

/**
 * An Acta's Run (spec ia#53, Writing the Acta): once every Piece of an ended Meeting is settled,
 * the Model writes its Acta from the Transcript, and the Acta is saved as an ODT in the Meeting's
 * folder, as its Secretario de actas.
 *
 * - **When.** At once, never in Off hours (open), with the engine's recovery, three attempts and
 *   stuck-task rules (Runs).
 * - **Steps.** The Transcript, its Pieces' texts in order, is cut into chunks that fit the Model's
 *   context; each chunk's notes are asked for in the answer protocol (TEMA with its DESARROLLO,
 *   ACUERDO with its RESPONSABLE and PLAZO, PENDIENTE, OBSERVACION, PROXIMA REUNION), then the notes
 *   are merged in context-sized rounds until one answer is left: the Acta's sections, its topics
 *   the Tabla. When the Secretario typed a Tabla, every ask names its items and wants a TEMA for
 *   each, in its order (format). No other typed field reaches the Model. A Transcript with no
 *   text is written without the Model. An answer without a TEMA is a failed attempt.
 * - **Saved.** As the Secretario, in the Meeting's folder, «Acta <Título> <AAAA-MM-DD>.odt», with
 *   « (2)», « (3)» when the name is taken; the Meeting is ready, and its Secretario is told. A
 *   folder they can no longer write to fails the Run.
 *
 * Its progress is the Run's results: the round, the notes the round merges and the round's
 * answers so far. The Transcript itself is read from the Recordings account's home each time.
 *
 * @psalm-import-type IaActaContent from ActaFile
 * @psalm-type IaActaProgress = array{round: int, notes: list<string>, partials: list<string>}
 */
class ActaRun implements Kind {
	/** How the Model answers, after the topics it writes (SAID or TYPED). */
	private const FORMAT = "DESARROLLO: lo que se dijo sobre ese tema, en una a tres oraciones\n"
		. "Después, una línea por cada cosa:\n"
		. "ACUERDO: algo que se decidió | RESPONSABLE: quién se encarga, o - si no se dijo | PLAZO: para cuándo, o - si no se dijo\n"
		. "PENDIENTE: un tema que quedó abierto para la próxima reunión\n"
		. "OBSERVACION: un problema o una alerta de cumplimiento que se mencionó\n"
		. "PROXIMA REUNION: cuándo o dónde será la próxima reunión, si se dijo\n"
		. 'Escribe al menos un TEMA. No agregues nada que no se haya dicho. ' . ModelGateway::CLOSE;
	private const ANSWER = 'Responde solo con líneas como estas, sin títulos ni explicaciones. ';
	/** The topics when no Tabla was typed: the Model writes the Tabla. */
	private const SAID = "Por cada tema que se trató, dos líneas:\nTEMA: el nombre del tema, en pocas palabras\n";
	/** The topics when a Tabla was typed, its items following: one TEMA per item, in its order. */
	private const TYPED = "La reunión siguió esta tabla:\n";
	private const TYPED_TOPICS = "Por cada tema de la tabla, en el mismo orden y sin saltarte ninguno, dos líneas; lo que se trató fuera de la tabla va en el tema más cercano:\n"
		. "TEMA: el tema, como está en la tabla\n";
	private const WHOLE = 'Lee la transcripción de una reunión de un centro de salud, que está entre las marcas <<< y >>>; no dice quién habló. ';
	private const PART = 'Lee la parte %d de %d de la transcripción de una reunión de un centro de salud, que está entre las marcas <<< y >>>; no dice quién habló. ';
	private const MERGE = 'Estas son las notas de las partes de una reunión de un centro de salud, entre las marcas <<< y >>>. '
		. 'Únelas: junta en un solo TEMA los temas iguales, con un DESARROLLO que reúna lo que dicen sus notas, y deja cada acuerdo, pendiente y observación una sola vez. ';
	/** The keys that tell more of an item: a topic's DESARROLLO, an Acuerdo's RESPONSABLE and PLAZO. */
	private const DETAIL_KEYS = ['DESARROLLO', 'RESPONSABLE', 'PLAZO'];
	/** Where a detail key starts on an item's line, with the separator before it: it is read from a line of its own. */
	private const DETAILS = '/\s*[|;,—–-]?\s*(?=\**\s*(?:DESARROLLO|RESPONSABLE|PLAZO)\s*\**\s*:)/iu';
	/** Each line key of the answer protocol, and the section of the Acta its lines go to. */
	private const SECTIONS = ['TEMA' => 'tabla', 'ACUERDO' => 'acuerdos', 'PENDIENTE' => 'pendientes', 'OBSERVACION' => 'observaciones', 'PROXIMA REUNION' => 'proxima'];

	public function __construct(
		private RunMapper $runs,
		private MeetingMapper $meetings,
		private PieceMapper $pieces,
		private Recordings $recordings,
		private ActaFile $file,
		private Access $access,
		private Steps $steps,
		private ModelGateway $model,
		private INotificationManager $notifications,
		private ITimeFactory $time,
	) {
	}

	/**
	 * Opens the Run of the Meeting's Acta and asks its first step at once; the Meeting, being
	 * written, is ready on return when its Acta needed no Model. Nothing when another process
	 * opened it first.
	 */
	public function open(Meeting $meeting): void {
		$run = new Run();
		$run->setKind(Run::ACTA);
		$run->setTarget((string)$meeting->getId());
		$run->setState(Run::WAITING);
		$run->setOffHours(false);
		$run->setActor($meeting->getSecretary());
		$run->setStep(0);
		$run->setSteps(0);
		$run->setAttempts(0);
		$run->setVersion(0);
		$run->setUpdatedAt($this->time->getTime());
		try {
			$this->runs->insert($run);
		} catch (Exception $e) {
			if ($e->getReason() !== Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw $e;
			}
			return;
		}
		$meeting->setState(Meeting::WRITING);
		$this->meetings->update($meeting);
		$this->next($run, $meeting, self::state($run));
	}

	public function resume(Run $run): void {
		$meeting = $this->meeting($run);
		if ($meeting !== null) {
			$this->next($run, $meeting, self::state($run));
		}
	}

	public function finish(Run $run, Task $task, ?string $error): void {
		$this->model->forget($task);
		if ($run->getTaskId() !== $task->getId() || $run->getState() !== Run::WORKING) {
			return;
		}
		$meeting = $this->meeting($run);
		if ($meeting === null) {
			return;
		}
		$answer = (string)($task->getOutput()['output'] ?? '');
		$acta = self::acta($answer);
		if ($error !== null || $acta['tabla'] === []) {
			$run->retry($error ?? 'El modelo respondió vacío.');
			$this->runs->save($run);
			return;
		}
		$run->setAttempts(0);
		$run->setStep($run->getStep() + 1);
		$state = self::state($run);
		$batches = $this->batches($meeting, $state);
		if (count($batches) === 1) {
			$this->save($run, $meeting, $acta);
			return;
		}
		$state['partials'][] = ModelGateway::prose($answer);
		if (count($state['partials']) === count($batches)) {
			// The round's notes are the next round's input, until one batch is left.
			$state = ['round' => $state['round'] + 1, 'notes' => $state['partials'], 'partials' => []];
		}
		$this->next($run, $meeting, $state);
	}

	public function requeue(Run $run): bool {
		$run->requeue();
		return $this->runs->save($run);
	}

	public function about(Run $run): array {
		return ['name' => null, 'date' => null];
	}

	/**
	 * Asks the round's next batch; with a Transcript of no text, saves the Acta without the Model.
	 *
	 * @param IaActaProgress $state
	 */
	private function next(Run $run, Meeting $meeting, array $state): void {
		$batches = $this->batches($meeting, $state);
		if ($batches === []) {
			$this->save($run, $meeting, self::acta(''));
			return;
		}
		$done = count($state['partials']);
		$run->setSteps($run->getStep() - $done + Steps::asks(count($batches)));
		$run->setResults(json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
		$prompt = match (true) {
			$state['round'] > 0 => self::MERGE,
			count($batches) > 1 => sprintf(self::PART, $done + 1, count($batches)),
			default => self::WHOLE,
		};
		$this->steps->ask($run, $prompt . self::format($meeting) . "\n\n<<<\n{$batches[$done]}\n>>>");
	}

	/**
	 * The round's batches: the Transcript's chunks in the first round, the notes' after; none for a
	 * Transcript of no text.
	 *
	 * @param IaActaProgress $state
	 * @return list<string>
	 */
	private function batches(Meeting $meeting, array $state): array {
		$text = $state['round'] === 0 ? $this->transcript($meeting) : implode("\n", $state['notes']);
		return trim($text) === '' ? [] : ModelGateway::chunks($text, self::MERGE . self::format($meeting));
	}

	/**
	 * How the Model answers: its topics are the Tabla the Secretario de actas typed, numbered, when
	 * they typed one, else the topics it finds. The Tabla's items are only named to the Model: the
	 * Acta copies them as typed (ActaFile).
	 */
	private static function format(Meeting $meeting): string {
		$typed = ActaFile::lines($meeting->getTabla());
		$numbered = implode('', array_map(static fn (int $i, string $item): string => ($i + 1) . ". $item\n", array_keys($typed), $typed));
		return self::ANSWER . ($typed === [] ? self::SAID : self::TYPED . $numbered . self::TYPED_TOPICS) . self::FORMAT;
	}

	/** The Meeting's Transcript: its Pieces' texts, in order; a Piece that failed has none. */
	private function transcript(Meeting $meeting): string {
		$done = array_filter($this->pieces->after($meeting->getId(), -1), static fn (Piece $piece): bool => $piece->getState() === Piece::DONE);
		return implode("\n", array_map(fn (Piece $piece): string => $this->recordings->text($meeting->getId(), $piece->getSequence()), $done));
	}

	/**
	 * Saves the Acta in the Meeting's folder as its Secretario, under a name not taken; the Run is
	 * done first, so that no other process saves it again. A folder that is gone, or that they can
	 * no longer write to, fails the Run.
	 *
	 * @param IaActaContent $acta
	 */
	private function save(Run $run, Meeting $meeting, array $acta): void {
		$run->setState(Run::DONE);
		$run->setTaskId(null);
		$run->setResults(null);
		if (!$this->runs->save($run)) {
			return;
		}
		try {
			$folder = $this->access->node($meeting->getSecretary(), $meeting->getFolder(), 'folder');
			if (!$folder instanceof Folder) {
				throw new NotFoundException();
			}
			$base = $this->file->name($meeting);
			$name = "$base.odt";
			for ($n = 2; $folder->nodeExists($name); $n++) {
				$name = "$base ($n).odt";
			}
			$file = $folder->newFile($name, $this->file->content($meeting, $acta));
		} catch (Throwable) {
			$run->fail('No se pudo guardar el acta en su carpeta.');
			$this->runs->save($run);
			return;
		}
		$meeting->setState(Meeting::READY);
		$meeting->setActaFile($file->getId());
		$meeting->setReadyAt($this->time->getTime());
		$this->meetings->update($meeting);
		$notification = $this->notifications->createNotification();
		$notification->setApp(Application::APP_ID)
			->setUser($meeting->getSecretary())
			->setObject('meeting', (string)$meeting->getId())
			->setDateTime($this->time->getDateTime())
			->setSubject('acta_ready', ['name' => $meeting->getTitle(), 'file' => $file->getId()]);
		$this->notifications->notify($notification);
	}

	/** The Run's Meeting; when it is gone the Run fails and null comes back. */
	private function meeting(Run $run): ?Meeting {
		$meeting = $this->meetings->byId((int)$run->getTarget());
		if ($meeting === null) {
			$run->fail('La reunión ya no existe.');
			$this->runs->save($run);
		}
		return $meeting;
	}

	/**
	 * The Acta's sections in an answer, read leniently: a line goes to the section of its first key
	 * when that key has a value. A DESARROLLO, RESPONSABLE or PLAZO belongs to the item above it,
	 * whether on its line (after «|», «;», «,» or a dash, its key in any case) or on a line of its
	 * own, and so does text with no key under a TEMA, as what was said on it.
	 *
	 * @return IaActaContent
	 */
	private static function acta(string $answer): array {
		$acta = array_fill_keys(array_values(self::SECTIONS), []);
		$last = null;
		foreach (explode("\n", (string)preg_replace(self::DETAILS, "\n", ModelGateway::prose($answer))) as $raw) {
			$line = ModelGateway::lines($raw . "\n" . ModelGateway::END)[0] ?? [];
			$key = array_key_first(array_intersect_key($line, self::SECTIONS));
			if ($key !== null && trim($line[$key]) !== '') {
				$last = self::SECTIONS[$key];
				$acta[$last][] = $line;
				continue;
			}
			if ($key !== null || $last === null) {
				continue;
			}
			$item = array_key_last($acta[$last]);
			$named = array_intersect_key($line, array_flip(self::DETAIL_KEYS));
			$text = trim((string)preg_replace('/^\s*(?:[-*•]|\d+[.)])\s*/u', '', $raw), " \t*");
			$details = $named === [] && $last === 'tabla' && $text !== ''
				? ['DESARROLLO' => trim(($acta[$last][$item]['DESARROLLO'] ?? '') . ' ' . $text)]
				: array_filter($named, static fn (string $value): bool => trim($value) !== '');
			$acta[$last][$item] = array_merge($acta[$last][$item], $details);
		}
		/** @var IaActaContent $acta */
		return $acta;
	}

	/** @return IaActaProgress the Run's progress, the first round's start when it has none */
	private static function state(Run $run): array {
		return json_decode((string)$run->getResults(), true) ?: ['round' => 0, 'notes' => [], 'partials' => []];
	}
}
