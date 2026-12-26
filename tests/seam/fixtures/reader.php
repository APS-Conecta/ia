<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

/*
 * A stand-in for the suite's reader (gestion-aio ADR 0008) where the harness's own can't be made to take its time on
 * demand (SearchTest): PHP's built-in server runs it with READER_DIR, a folder where the file `asked` says that a
 * document came; once `asked` is taken away it answers what the file `answer` holds.
 */

$dir = getenv('READER_DIR');
$asked = "$dir/asked";
touch($asked);
while (file_exists($asked)) {
	usleep(50_000);
	clearstatcache();
}
header('Content-Type: application/json');
readfile("$dir/answer");
