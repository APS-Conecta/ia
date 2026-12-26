<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

/*
 * A stand-in for the suite's reader (gestion-aio ADR 0008) where the harness's own can't be made to take its time on
 * demand (SearchTest): PHP's built-in server runs it with READER_DIR, a folder where the file `asked` says that a
 * document came; once `asked` is taken away it answers what the file `answer` holds. With READER_BEHIND, the harness's
 * own reader's address, it passes each document on to that one and answers what it says, and the file `asks` holds what
 * each was asked with, a line each (UpkeepTest).
 */

$dir = getenv('READER_DIR');
$behind = getenv('READER_BEHIND');
if ($behind !== false) {
	file_put_contents("$dir/asks", $_SERVER['QUERY_STRING'] . "\n", FILE_APPEND);
	$curl = curl_init($behind . ltrim($_SERVER['REQUEST_URI'], '/'));
	curl_setopt_array($curl, [CURLOPT_POSTFIELDS => file_get_contents('php://input'), CURLOPT_HTTPHEADER => ['Content-Type: application/octet-stream'], CURLOPT_RETURNTRANSFER => true]);
	$answer = curl_exec($curl);
	http_response_code(curl_getinfo($curl, CURLINFO_RESPONSE_CODE));
	header('Content-Type: application/json');
	echo $answer;
	return;
}
$asked = "$dir/asked";
touch($asked);
while (file_exists($asked)) {
	usleep(50_000);
	clearstatcache();
}
header('Content-Type: application/json');
readfile("$dir/answer");
