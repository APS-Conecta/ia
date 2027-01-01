<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

/*
 * What the Makefile's instance-logs prints of a log of JSON lines on its standard input: of Nextcloud's log, the entries
 * of «IA» from warning up; of Elasticsearch's, every entry, as compose.dev.yaml has it log from warning up
 * (AIO_LOG_LEVEL: warn); of each, its time, who logged it, its level and its message. The rest of an entry, an exception
 * with its arguments or a request among it, can hold a document's text and is left out.
 *
 * Usage: php log-lines.php < <log>
 */

while (($line = fgets(STDIN)) !== false) {
	$entry = json_decode($line, true);
	$elastic = isset($entry['log.level']);
	if ($elastic || (($entry['app'] ?? null) === 'ia' && $entry['level'] >= 2)) {
		echo implode(' ', $elastic ? [$entry['@timestamp'], $entry['log.logger'], $entry['log.level'], $entry['message']] : [$entry['time'], 'ia', $entry['level'], $entry['message']]), "\n";
	}
}
