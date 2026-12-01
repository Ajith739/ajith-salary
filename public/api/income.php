<?php
/**
 * API — Income CRUD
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
$allowedTypes = ['salary', 'freelance', 'bonus', 'interest', 'refund', 'gift', 'other'];

if ($method === 'GET') {
    $year = max(2000, min(2100, (int)($_GET['year'] ?? date('Y'))));
    $month = max(1, min(12, (int)($_GET['month'] ?? date('n'))));
    $range = getMonthDateRange($year, $month);

    $stmt = $db->prepare(
        'SELECT id, income_type, amount, income_date, description
         FROM income WHERE user_id = ? AND income_date >= ? AND income_date < ?
         ORDER BY income_date DESC'
    );
    $stmt->execute([$userId, $range['start'], $range['end']]);
    jsonResponse(['success' => true, 'data' => $stmt->fetchAll()]);

} elseif ($method === 'POST') {
    $raw = file_get_contents('php://input');
    $input = ($raw ? json_decode($raw, true) : null) ?: $_POST;
    requireCSRF(is_array($input) ? $input : null);

    $action = $input['action'] ?? 'add';

    if ($action === 'delete') {
        $id = (int)($input['id'] ?? 0);
        $stmt = $db->prepare('SELECT income_date FROM income WHERE id = ? AND user_id = ?');
        $stmt->execute([$id, $userId]);
        $inc = $stmt->fetch();

        if (!$inc) {
            jsonResponse(['success' => false, 'message' => 'Income record not found'], 404);
        }

        $stmt = $db->prepare('DELETE FROM income WHERE id = ? AND user_id = ?');
        $stmt->execute([$id, $userId]);

        $m = (int)date('n', strtotime($inc['income_date']));
        $y = (int)date('Y', strtotime($inc['income_date']));
        generateMonthlyFinancialRecord($userId, $y, $m);

        jsonResponse(['success' => true, 'message' => 'Income record removed']);

    } elseif ($action === 'edit') {
        $id = (int)($input['id'] ?? 0);
        $t = (string)($input['income_type'] ?? 'freelance');
        $type = in_array($t, $allowedTypes, true) ? $t : 'freelance';
        $amount = (float)($input['amount'] ?? 0);
        $incomeDate = trim((string)($input['income_date'] ?? date('Y-m-d')));
        $description = sanitize((string)($input['description'] ?? ''));

        if ($id <= 0 || $amount <= 0 || !isValidDate($incomeDate)) {
            jsonResponse(['success' => false, 'message' => 'Invalid income parameters'], 422);
        }

        $stmt = $db->prepare('SELECT income_date FROM income WHERE id = ? AND user_id = ?');
        $stmt->execute([$id, $userId]);
        $oldInc = $stmt->fetch();

        if (!$oldInc) {
            jsonResponse(['success' => false, 'message' => 'Income record not found'], 404);
        }

        $stmt = $db->prepare(
            'UPDATE income SET income_type = ?, amount = ?, income_date = ?, description = ? WHERE id = ? AND user_id = ?'
        );
        $stmt->execute([$type, $amount, $incomeDate, $description, $id, $userId]);

        $oldM = (int)date('n', strtotime($oldInc['income_date']));
        $oldY = (int)date('Y', strtotime($oldInc['income_date']));
        generateMonthlyFinancialRecord($userId, $oldY, $oldM);

        $newM = (int)date('n', strtotime($incomeDate));
        $newY = (int)date('Y', strtotime($incomeDate));
        if ($newY !== $oldY || $newM !== $oldM) {
            generateMonthlyFinancialRecord($userId, $newY, $newM);
        }

        jsonResponse(['success' => true, 'message' => 'Income updated successfully']);

    } elseif ($action === 'add') {
        $t = (string)($input['income_type'] ?? 'freelance');
        $type = in_array($t, $allowedTypes, true) ? $t : 'freelance';
        $amount = (float)($input['amount'] ?? 0);
        $incomeDate = trim((string)($input['income_date'] ?? date('Y-m-d')));
        $description = sanitize((string)($input['description'] ?? ''));

        if ($amount <= 0 || !isValidDate($incomeDate)) {
            jsonResponse(['success' => false, 'message' => 'Invalid income parameters'], 422);
        }

        $stmt = $db->prepare(
            'INSERT INTO income (user_id, income_type, amount, income_date, description) VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->execute([$userId, $type, $amount, $incomeDate, $description]);
        $id = (int)$db->lastInsertId();

        $m = (int)date('n', strtotime($incomeDate));
        $y = (int)date('Y', strtotime($incomeDate));
        generateMonthlyFinancialRecord($userId, $y, $m);

        jsonResponse(['success' => true, 'id' => $id, 'message' => 'Income logged successfully'], 201);
    }

    jsonResponse(['success' => false, 'message' => 'Unknown action'], 400);
}

jsonResponse(['success' => false, 'message' => 'Method not allowed'], 405);
