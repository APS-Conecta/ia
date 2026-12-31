<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

/*
 * What «IA» finds for each question of a file by words and by meaning, up to its own limit and not only the passages it
 * answers with (APS-Conecta/ia#316), and how near the nearest passages are to it (APS-Conecta/ia#317): the app's own
 * classes ask its index, as an account that can open every document, inside the instance's Nextcloud container.
 * IaRankingTest.php runs it once the index holds the documents and their vectors.
 *
 * Usage: php rank.php <account> <questions.json>, which prints {"words": [["<file>-<position>", …], …], "meaning": […],
 * "likeness": [[<cosine>, …], …]}, a list per question
 */

use OCA\Ia\Access\Access;
use OCA\Ia\Search\Embeddings;
use OCA\Ia\Search\PassageIndex;
use OCA\Ia\Search\Search;
use OCP\Server;

require __DIR__ . '/../../../../lib/base.php';
\OC_App::loadApps();
require __DIR__ . '/lib.php';

/** Times a question's vector is asked for: one that comes late is none to «IA». */
const TRIES = 10;

[, $account, $questions] = $argv + ['', '', ''];
$questions !== '' || refuse('usage: php rank.php <account> <questions.json>');
$roots = Server::get(Access::class)->roots($account);
$search = Server::get(Search::class);
$index = Server::get(PassageIndex::class);
$embeddings = Server::get(Embeddings::class);
$embeddings->load();
$rankings = ['words' => [], 'meaning' => [], 'likeness' => []];
foreach (array_column(loadJson($questions), 'question') as $question) {
	for ($vector = null, $try = 0; $vector === null && $try < TRIES; $try++) {
		$vector = $embeddings->ofQuestion($question);
	}
	$vector ?? refuse('a question got no vector in time');
	$rankings['words'][] = array_keys($index->byWords($question, $roots, []));
	$rankings['meaning'][] = array_keys($search->near($account, $vector, $roots));
	$rankings['likeness'][] = array_column($index->byMeaning($vector, (string)$embeddings->model(), $roots, []), 'likeness');
}
echo json_encode($rankings, JSON_THROW_ON_ERROR);
