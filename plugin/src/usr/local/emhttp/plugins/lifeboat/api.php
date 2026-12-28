<?php

declare(strict_types=1);

/*
 * HTTP entry point for the Lifeboat web UI.
 * Unraid's web server only serves this to logged-in users, and its request
 * filter rejects any POST without a valid csrf_token before this file runs.
 */

require __DIR__ . '/lib/autoload.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Use POST.']);
    exit;
}

try {
    $payload = json_decode((string) ($_POST['payload'] ?? '{}'), true);
    $api = new Lifeboat\Api(new Lifeboat\App());
    $data = $api->handle((string) ($_POST['action'] ?? ''), is_array($payload) ? $payload : []);
    echo json_encode(['ok' => true, 'data' => $data], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
} catch (InvalidArgumentException | Lifeboat\ResticException $e) {
    echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_INVALID_UTF8_SUBSTITUTE);
} catch (Throwable $e) {
    error_log('Lifeboat: ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
    echo json_encode(['ok' => false, 'error' => 'Something went wrong: ' . $e->getMessage()], JSON_INVALID_UTF8_SUBSTITUTE);
}
