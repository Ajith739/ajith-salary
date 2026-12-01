<?php
/**
 * API — Analytics Trends & Distribution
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

$currentMonth = (int)date('n');
$currentYear = (int)date('Y');

$periods = [];
for ($i = 11; $i >= 0; $i--) {
    $m = $currentMonth - $i;
    $y = $currentYear;
    while ($m < 1) {
        $m += 12;
        $y--;
    }
    $periods[] = ['year' => $y, 'month' => $m];
}

$monthlyBatch = getMonthlyFinancialsBatch($userId, $periods, true);
$trendData = [];
foreach ($periods as $p) {
    $mf = $monthlyBatch[$p['year'] . '-' . $p['month']];
    $trendData[] = [
        'label' => getShortMonthName($p['month']) . ' ' . $p['year'],
        'income' => (float)$mf['total_income'],
        'expenses' => (float)$mf['total_expenses'],
        'savings' => (float)$mf['savings'],
        'savings_rate' => (float)$mf['savings_rate']
    ];
}

$stmt = $db->prepare('SELECT category, SUM(amount) AS total FROM expenses WHERE user_id = ? GROUP BY category ORDER BY total DESC');
$stmt->execute([$userId]);
$categories = $stmt->fetchAll();

$stmt = $db->prepare('SELECT payment_method, SUM(amount) AS total FROM expenses WHERE user_id = ? GROUP BY payment_method ORDER BY total DESC');
$stmt->execute([$userId]);
$paymentMethods = $stmt->fetchAll();

jsonResponse([
    'success' => true,
    'data' => [
        'trends' => $trendData,
        'categories' => $categories,
        'payment_methods' => $paymentMethods
    ]
]);
