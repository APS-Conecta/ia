<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Db;

use OCP\AppFramework\Db\Entity;

/**
 * What the index of passages still has to do about a file or folder, or why it can't hold a file, by its id alone. A file
 * that is in the index as it is now has none.
 *
 * @method int getFileId()
 * @method void setFileId(int $fileId)
 * @method int getState()
 * @method void setState(int $state)
 * @method int getNoted()
 * @method void setNoted(int $noted)
 * @method string|null getEtag()
 * @method void setEtag(?string $etag)
 * @method string|null getReason()
 * @method void setReason(?string $reason)
 * @method int getTried()
 * @method void setTried(int $tried)
 */
class IndexFile extends Entity {
	/** Something happened to it, or to what the folder holds: the next turn looks at what. */
	public const NOTED = 0;
	/** To be read, by day too. The numbers of this one and the next are their order in line. */
	public const WAITING = 1;
	/** To be read in Off hours. */
	public const NIGHT = 2;
	/** An Unread file (CONTEXT.md). */
	public const UNREAD = 3;

	// Null until set: Entity writes only the fields a setter changed.
	protected ?int $fileId = null;
	protected ?int $state = null;
	/** Bumped by every note: what was found out about the file before the last one is not saved (IndexFileMapper). */
	protected ?int $noted = null;
	/** The version the reader was asked for in vain: a scan too long for the day, or an Unread file. */
	protected ?string $etag = null;
	/** Why it is an Unread file, in a few words. */
	protected ?string $reason = null;
	/** When it was last taken to be read, as a Unix time: one that ends its turn badly goes behind the rest. */
	protected ?int $tried = null;

	public function __construct() {
		$this->addType('fileId', 'integer');
		$this->addType('state', 'integer');
		$this->addType('noted', 'integer');
		$this->addType('tried', 'integer');
	}
}
