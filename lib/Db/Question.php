<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia\Db;

use OCP\AppFramework\Db\Entity;

/**
 * A Question of «Buscar en documentos», for the person who asked it alone (ADR 0008): what they asked, the words that
 * were searched, its sources as JSON, and its Answer as JSON, null until it is written, which numbers them from 1. The
 * sources are a list of {fileId, position, etag}, the best first: the Passages that the Model reads and, when those are
 * fewer than the page shows, the rest of what it shows, each with `read` false. Never the text of a source. A follow-up
 * has the id of the Question that opened its Topic, which has none. That one answers for the whole Topic: its askedAt is
 * when the last of them was asked, its erasedAt when the person erased it, null while they have not, and its folders the
 * team folders picked for the Topic, a list of ids as JSON, null for all that is the person's. One that asks how many
 * documents there are (CountQuestion) has no source and no Answer but what they must be, {type, team, year} as JSON, never
 * the number nor the team's name; any other has null there.
 *
 * @method string getUserId()
 * @method void setUserId(string $userId)
 * @method int|null getTopic()
 * @method void setTopic(?int $topic)
 * @method string getQuestion()
 * @method void setQuestion(string $question)
 * @method string getSearched()
 * @method void setSearched(string $searched)
 * @method string getSources()
 * @method void setSources(string $sources)
 * @method string|null getAnswer()
 * @method void setAnswer(?string $answer)
 * @method int getAskedAt()
 * @method void setAskedAt(int $askedAt)
 * @method int|null getErasedAt()
 * @method string|null getFolders()
 * @method void setFolders(?string $folders)
 * @method string|null getCounted()
 * @method void setCounted(?string $counted)
 */
class Question extends Entity {
	// Null until set: Entity writes only the fields a setter changed.
	protected ?string $userId = null;
	protected ?int $topic = null;
	protected ?string $question = null;
	protected ?string $searched = null;
	protected ?string $sources = null;
	protected ?string $answer = null;
	protected ?int $askedAt = null;
	protected ?int $erasedAt = null;
	protected ?string $folders = null;
	protected ?string $counted = null;

	public function __construct() {
		$this->addType('topic', 'integer');
		$this->addType('askedAt', 'integer');
		$this->addType('erasedAt', 'integer');
	}
}
