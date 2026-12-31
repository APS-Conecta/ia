<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

/*
 * What «IA» finds for each question of documents-questions.json by words and by meaning, up to its own limit and not
 * only the passages it answers with (APS-Conecta/ia#316): the app's own classes ask its index, as an account, inside the
 * instance's Nextcloud container. IaRankingTest.php runs it once the index holds the documents and their vectors.
 *
 * Usage: php rank.php <account>, which prints {"words": [["<file>-<position>", …], …], "meaning": […]}, a list per question
 */

use OCA\Ia\Access\Access;
use OCA\Ia\Search\Embeddings;
use OCA\Ia\Search\PassageIndex;
use OCP\Server;

require __DIR__ . '/../../../../lib/base.php';
\OC_App::loadApps();
require __DIR__ . '/lib.php';

/** Times a question's vector is asked for: one that comes late is none to «IA». */
const TRIES = 10;

$roots = Server::get(Access::class)->roots($argv[1] ?? refuse('usage: php rank.php <account>'));
$index = Server::get(PassageIndex::class);
$embeddings = Server::get(Embeddings::class);
$embeddings->load();
$rankings = ['words' => [], 'meaning' => []];
foreach (array_column(loadJson(__DIR__ . '/documents-questions.json'), 'question') as $question) {
	for ($vector = null, $try = 0; $vector === null && $try < TRIES; $try++) {
		$vector = $embeddings->ofQuestion($question);
	}
	$rankings['words'][] = array_keys($index->byWords($question, $roots, []));
	$rankings['meaning'][] = array_keys($index->byMeaning($vector ?? refuse('a question got no vector in time'), (string)$embeddings->model(), $roots, []));
}
echo json_encode($rankings, JSON_THROW_ON_ERROR);
