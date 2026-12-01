<?php
/**
 * API — Dashboard Metrics & Charts
 */
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/functions.php';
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

$year = max(2000, min(2100, (int)($_GET['year'] ?? date('Y'))));
$month = max(1, min(12, (int)($_GET['month'] ?? date('n'))));

$monthly = getMonthlyFinancialRecord($userId, $year, $month);
$friendSummary = getFriendMoneySummary($userId);
$goalProjections = getGoalProjections($userId);
$currentMonthRecord = ($year === (int)date('Y') && $month === (int)date('n')) ? $monthly : null;
$health = calculateFinancialHealth($userId, $currentMonthRecord, $friendSummary);
$alerts = generateAlerts($userId);

$chartPeriods = [];
for ($i = 5; $i >= 0; $i--) {
    $cm = $month - $i;
    $cy = $year;
    while ($cm < 1) {
        $cm += 12;
        $cy--;
    }
    $chartPeriods[] = ['year' => $cy, 'month' => $cm];
}

$batch = getMonthlyFinancialsBatch($userId, $chartPeriods, true);
$chartData = [];
foreach ($chartPeriods as $p) {
    $mf = $batch[$p['year'] . '-' . $p['month']];
    $chartData[] = [
        'label' => getShortMonthName($p['month']) . ' ' . $p['year'],
        'income' => (float)$mf['total_income'],
        'expenses' => (float)$mf['total_expenses'],
        'savings' => (float)$mf['savings']
    ];
}

$range = getMonthDateRange($year, $month);
$stmt = $db->prepare(
    'SELECT category, SUM(amount) AS total FROM expenses
     WHERE user_id = ? AND expense_date >= ? AND expense_date < ?
     GROUP BY category ORDER BY total DESC'
);
$stmt->execute([$userId, $range['start'], $range['end']]);
$categories = $stmt->fetchAll();

jsonResponse([
    'success' => true,
    'data' => [
        'monthly' => $monthly,
        'health' => $health,
        'friend_summary' => $friendSummary,
        'goals' => $goalProjections,
        'alerts' => $alerts,
        'chart_data' => $chartData,
        'categories' => $categories
    ]
]);
