<?php
/**
 * API — Monthly Financial Record Fetch (GET) & Recompute (POST)
 */
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/finance.php';

sendSecurityHeaders(true);
startSecureSession();

if (!isLoggedIn()) {
    jsonResponse(['success' => false, 'message' => 'Unauthorized'], 401);
}

$userId = getCurrentUserId();
$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    $year = (int)($_GET['year'] ?? date('Y'));
    $month = (int)($_GET['month'] ?? date('n'));

    if ($year < 2000 || $year > 2100 || $month < 1 || $month > 12) {
        jsonResponse(['success' => false, 'message' => 'Invalid month or year'], 422);
    }

    $record = getMonthlyFinancialRecord($userId, $year, $month);
    jsonResponse(['success' => true, 'data' => ['year' => $year, 'month' => $month, 'record' => $record]]);

} elseif ($method === 'POST') {
    $raw = file_get_contents('php://input');
    $input = ($raw ? json_decode($raw, true) : null) ?: $_POST;
    requireCSRF(is_array($input) ? $input : null);

    $year = (int)($input['year'] ?? date('Y'));
    $month = (int)($input['month'] ?? date('n'));

    if ($year < 2000 || $year > 2100 || $month < 1 || $month > 12) {
        jsonResponse(['success' => false, 'message' => 'Invalid month or year'], 422);
    }

    $record = generateMonthlyFinancialRecord($userId, $year, $month);
    jsonResponse(['success' => true, 'data' => ['year' => $year, 'month' => $month, 'record' => $record]]);
}

jsonResponse(['success' => false, 'message' => 'Method not allowed'], 405);
