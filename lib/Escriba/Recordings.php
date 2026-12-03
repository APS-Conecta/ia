<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Escriba;

use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;

/**
 * Where «Escriba Virtual» keeps Recordings and Transcripts (ADR 0005): files in the home of the
 * Recordings account, one folder per Meeting named by its id, each Piece's audio and text named by
 * its sequence number. The database holds neither, and the suite's backup skips that home. What
 * is deleted there skips the trash bin too (RecordingsTrashListener).
 */
class Recordings {
	/** The Recordings account (CONTEXT.md), which RecordingsAccount creates. */
	public const ACCOUNT = 'ia-grabaciones';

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

	/** The Meeting's folder, made the first time a Piece of it arrives. */
	private function folder(int $meetingId): Folder {
		$home = $this->root->getUserFolder(self::ACCOUNT);
		$name = (string)$meetingId;
		/** @var Folder $folder only «IA» writes in this home: a folder per Meeting */
		$folder = $home->nodeExists($name) ? $home->get($name) : $home->newFolder($name);
		return $folder;
	}
}
