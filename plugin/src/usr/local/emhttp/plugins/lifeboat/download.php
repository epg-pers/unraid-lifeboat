<?php

declare(strict_types=1);

/*
 * Sends the flash drive ZIP from a backup to the browser.
 * As with api.php, Unraid's web server only serves this to logged-in users, and its request
 * filter rejects any POST without a valid csrf_token before this file runs.
 */

require __DIR__ . '/lib/autoload.php';

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Use POST.';
    exit;
}

$payload = json_decode((string) ($_POST['payload'] ?? '{}'), true);
set_time_limit(0);
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close(); // a long download must not hold up the other pages
}
while (ob_get_level() > 0) {
    ob_end_clean();
}
$problem = Lifeboat\Download::send(
    static fn (): array => (new Lifeboat\Api(new Lifeboat\App()))->flashZip(is_array($payload) ? $payload : []),
    static function (string $line, int $status): void {
        header($line, true, $status);
    },
    static function (string $chunk): void {
        echo $chunk;
        flush();
    }
);
if ($problem !== null) {
    error_log('Lifeboat: ' . $problem->getMessage() . ' at ' . $problem->getFile() . ':' . $problem->getLine());
}
