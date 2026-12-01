<?php
/**
 * API — Financial Settings & User Theme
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
$db = getDB();
$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    $settings = getUserSettings($userId);
    jsonResponse(['success' => true, 'data' => $settings]);

} elseif ($method === 'POST') {
    $raw = file_get_contents('php://input');
    $input = ($raw ? json_decode($raw, true) : null) ?: $_POST;
    requireCSRF(is_array($input) ? $input : null);

    $action = $input['action'] ?? '';

    if ($action === 'update_theme') {
        $theme = trim((string)($input['theme'] ?? 'light'));
        if (!in_array($theme, ['dark', 'light'], true)) {
            jsonResponse(['success' => false, 'message' => 'Invalid theme'], 422);
        }
        $stmt = $db->prepare('UPDATE users SET theme = ? WHERE id = ?');
        $stmt->execute([$theme, $userId]);
        $_SESSION['user_theme'] = $theme;
        if (!empty($_SESSION['user_email'])) {
            setAuthCookie($userId, (string)($_SESSION['user_name'] ?? ''), (string)$_SESSION['user_email'], $theme);
        }
        jsonResponse(['success' => true, 'theme' => $theme]);
    }

    $salary = (float)($input['salary'] ?? 18000);
    $salaryDate = max(1, min(31, (int)($input['salary_date'] ?? 1)));
    $travel = max(0.0, (float)($input['daily_travel_cost'] ?? 40));

    if ($salary <= 0) {
        jsonResponse(['success' => false, 'message' => 'Salary must be positive'], 422);
    }

    $stmt = $db->prepare('UPDATE financial_settings SET salary = ?, salary_date = ?, daily_travel_cost = ?, updated_at = NOW() WHERE user_id = ?');
    $stmt->execute([$salary, $salaryDate, $travel, $userId]);
    invalidateUserSettingsCache($userId);
    generateMonthlyFinancialRecord($userId, (int)date('Y'), (int)date('n'));

    jsonResponse(['success' => true, 'message' => 'Settings updated']);
}

jsonResponse(['success' => false, 'message' => 'Method not allowed'], 405);
