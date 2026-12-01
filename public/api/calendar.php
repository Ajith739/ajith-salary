<?php
/**
 * API — Calendar Days & Daily Expenses
 */
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/calendar.php';
require_once __DIR__ . '/../../includes/finance.php';

sendSecurityHeaders(true);
startSecureSession();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    jsonResponse(['success' => false, 'message' => 'Method not allowed'], 405);
}

if (!isLoggedIn()) {
    jsonResponse(['success' => false, 'message' => 'Unauthorized'], 401);
}

$userId = getCurrentUserId();
$db = getDB();
$settings = getUserSettings($userId);

$year = max(2000, min(2100, (int)($_GET['year'] ?? date('Y'))));
$month = max(1, min(12, (int)($_GET['month'] ?? date('n'))));

$calData = getCalendarData($year, $month, $settings);
$workingDays = getWorkingDays($year, $month, $settings);
$range = getMonthDateRange($year, $month);

$stmt = $db->prepare(
    'SELECT id, category, title, amount, expense_date, payment_method, notes
     FROM expenses
     WHERE user_id = ? AND expense_date >= ? AND expense_date < ?
     ORDER BY expense_date ASC, created_at ASC'
);
$stmt->execute([$userId, $range['start'], $range['end']]);
$allExp = $stmt->fetchAll();

$expenses = [];
$expensesByDayItems = [];
foreach ($allExp as $e) {
    $d = $e['expense_date'];
    $expenses[$d] = ($expenses[$d] ?? 0.0) + (float)$e['amount'];
    $expensesByDayItems[$d][] = $e;
}

jsonResponse([
    'success' => true,
    'data' => [
        'calendar' => $calData,
        'working_days' => $workingDays,
        'daily_travel' => (float)($settings['daily_travel_cost'] ?? 40),
        'expenses_by_day' => $expenses,
        'expenses_by_day_items' => $expensesByDayItems
    ]
]);
