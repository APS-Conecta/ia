<?php
// HUNT: slows the request /tmp/hunt.rule names, before Nextcloud starts.
(static function (): void {
	[$rule, $seconds] = explode(' ', trim((string)@file_get_contents('/tmp/hunt.rule'))) + ['', '0'];
	$user = $_SERVER['PHP_AUTH_USER'] ?? '';
	$slow = match (true) {
		$rule === '' => false,
		$rule === 'first' => str_starts_with($user, 'escriba-') && @mkdir("/tmp/hunt-$user"),
		default => str_contains($_SERVER['HTTP_USER_AGENT'] ?? '', 'Chrome') && $_SERVER['REQUEST_METHOD'] === 'GET' && preg_match($rule, $_SERVER['REQUEST_URI']) === 1,
	};
	if ($slow) {
		sleep((int)$seconds);
	}
})();
