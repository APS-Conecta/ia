<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Escriba;

use OCA\Ia\ResponseDefinitions;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;

/**
 * Where «Escriba Virtual» keeps Recordings and Transcripts (ADR 0005): files in the home of the
 * Recordings account, one folder per Meeting named by its id, each Piece's audio and text named by
 * its sequence number. The database holds neither, and the suite's backup skips that home. What
 * is deleted there skips the trash bin too (RecordingsTrashListener). Beside those folders lies the
 * audio of Health's probe of the Speech model.
 *
 * @psalm-import-type IaRecordingsDisk from ResponseDefinitions
 */
class Recordings {
	/** The Recordings account (CONTEXT.md), which RecordingsAccount creates. */
	public const ACCOUNT = 'ia-grabaciones';
	/** The file of Health's probe of the Speech model, in the Recordings account's home. */
	private const PROBE = 'health.wav';
	/** The probe's sample rate, in Hz; the probe lasts one second. */
	private const PROBE_RATE = 16_000;

	public function __construct(
		private IRootFolder $root,
	) {
	}

	/** Stores the audio of the Meeting $meetingId's Piece $sequence; answers its file id. */
	public function putAudio(int $meetingId, int $sequence, string $audio): int {
		return $this->folder($meetingId)->newFile("$sequence.wav", $audio)->getId();
	}

	/** Deletes the audio of the Meeting $meetingId's Piece $sequence, if putAudio stored it. */
	public function removeAudio(int $meetingId, int $sequence): void {
		$folder = $this->folder($meetingId);
		if ($folder->nodeExists("$sequence.wav")) {
			$folder->get("$sequence.wav")->delete();
		}
	}

	/** The audio of the Meeting $meetingId's Piece $sequence, which putAudio stored. */
	public function audio(int $meetingId, int $sequence): string {
		/** @var File $file */
		$file = $this->folder($meetingId)->get("$sequence.wav");
		return $file->getContent();
	}

	/** Deletes the Meeting $meetingId's folder, its Recording and Transcript, if it has one. */
	public function remove(int $meetingId): void {
		$home = $this->root->getUserFolder(self::ACCOUNT);
		if ($home->nodeExists((string)$meetingId)) {
			$home->get((string)$meetingId)->delete();
		}
	}

	/** Stores the text of the Meeting $meetingId's Piece $sequence. */
	public function putText(int $meetingId, int $sequence, string $text): void {
		$this->folder($meetingId)->newFile("$sequence.txt", $text);
	}

	/** The text of the Meeting $meetingId's Piece $sequence, which putText stored. */
	public function text(int $meetingId, int $sequence): string {
		/** @var File $file */
		$file = $this->folder($meetingId)->get("$sequence.txt");
		return $file->getContent();
	}

	/** The file id of the audio of Health's probe of the Speech model, a second of silence, stored the first time it is asked for. */
	public function probeAudio(): int {
		$home = $this->root->getUserFolder(self::ACCOUNT);
		if ($home->nodeExists(self::PROBE)) {
			return $home->get(self::PROBE)->getId();
		}
		$samples = str_repeat("\0", 2 * self::PROBE_RATE);
		return $home->newFile(self::PROBE, 'RIFF' . pack('V', 36 + strlen($samples)) . 'WAVEfmt '
			. pack('VvvVVvv', 16, 1, 1, self::PROBE_RATE, 2 * self::PROBE_RATE, 2, 16) . 'data' . pack('V', strlen($samples)) . $samples)->getId();
	}

	/**
	 * The bytes the Recordings account's home takes, and those still free for it: the free space on
	 * its disk, less under a quota; null when the storage doesn't know.
	 *
	 * @return IaRecordingsDisk
	 */
	public function space(): array {
		$home = $this->root->getUserFolder(self::ACCOUNT);
		$free = $home->getFreeSpace();
		return ['used' => (int)$home->getSize(), 'free' => $free < 0 ? null : (int)$free];
	}

	/** The Meeting's folder, made the first time a Piece of it arrives. */
	private function folder(int $meetingId): Folder {
		$home = $this->root->getUserFolder(self::ACCOUNT);
		$name = (string)$meetingId;
		/** @var Folder $folder only «IA» writes in this home: a folder per Meeting */
		$folder = $home->nodeExists($name) ? $home->get($name) : $home->newFolder($name);
		return $folder;
	}
}
