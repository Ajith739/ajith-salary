<?php
/**
 * Lightweight Liveness Healthcheck Endpoint
 * Returns HTTP 200 immediately with no database queries, auth, or secrets.
 */
if (!headers_sent()) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('X-Content-Type-Options: nosniff');
}
http_response_code(200);
echo json_encode([
    'status'    => 'ok',
    'service'   => 'myfinance',
    'timestamp' => gmdate('c')
]);
