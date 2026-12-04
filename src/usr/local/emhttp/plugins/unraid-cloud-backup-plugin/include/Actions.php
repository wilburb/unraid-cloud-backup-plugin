<?php
/**
 * HTTP entry point for the pages' AJAX calls. Unraid checks the login and the
 * CSRF token before this runs, but only for POST, so nothing else is accepted.
 */
require_once __DIR__ . '/Api.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'POST only.']);
    exit;
}

echo json_encode(UcbApi::handle($_POST), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
