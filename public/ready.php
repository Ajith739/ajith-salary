<?php
/**
 * Readiness Endpoint — Verifies database connectivity without exposing credentials or internals.
 */
define('DB_THROW_ON_ERROR', true);
require_once __DIR__ . '/../config/database.php';

if (!headers_sent()) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('X-Content-Type-Options: nosniff');
}

try {
    $pdo = getDB();
    $pdo->query('SELECT 1');
    http_response_code(200);
    echo json_encode([
        'status'    => 'ready',
        'database'  => 'connected',
        'timestamp' => gmdate('c')
    ]);
} catch (Throwable $e) {
    error_log('Readiness check failed: ' . $e->getMessage());
    http_response_code(503);
    echo json_encode([
        'status'    => 'unavailable',
        'database'  => 'disconnected',
        'timestamp' => gmdate('c')
    ]);
}
