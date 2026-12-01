<?php
/**
 * API — Expenses CRUD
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
$allowedPaymentMethods = ['cash', 'upi', 'bank', 'card', 'wallet', 'other'];

if ($method === 'GET') {
    $year = max(2000, min(2100, (int)($_GET['year'] ?? date('Y'))));
    $month = max(1, min(12, (int)($_GET['month'] ?? date('n'))));
    $category = sanitize((string)($_GET['category'] ?? ''));
    $limit = max(1, min(200, (int)($_GET['limit'] ?? 100)));
    $offset = max(0, ((max(1, (int)($_GET['page'] ?? 1)) - 1) * $limit));

    $range = getMonthDateRange($year, $month);
    $sql = 'SELECT id, category, title, amount, expense_date, payment_method, is_recurring, notes
            FROM expenses WHERE user_id = ? AND expense_date >= ? AND expense_date < ?';
    $params = [$userId, $range['start'], $range['end']];

    if ($category !== '') {
        $sql .= ' AND category = ?';
        $params[] = $category;
    }

    $sql .= " ORDER BY expense_date DESC, created_at DESC LIMIT {$limit} OFFSET {$offset}";
    $stmt = $db->prepare($sql);
    $stmt->execute($params);

    jsonResponse(['success' => true, 'data' => $stmt->fetchAll()]);

} elseif ($method === 'POST') {
    $raw = file_get_contents('php://input');
    $input = ($raw ? json_decode($raw, true) : null) ?: $_POST;
    requireCSRF(is_array($input) ? $input : null);

    $action = $input['action'] ?? 'add';

    if ($action === 'delete') {
        $id = (int)($input['id'] ?? 0);
        $stmt = $db->prepare('SELECT expense_date FROM expenses WHERE id = ? AND user_id = ?');
        $stmt->execute([$id, $userId]);
        $exp = $stmt->fetch();

        if (!$exp) {
            jsonResponse(['success' => false, 'message' => 'Expense not found'], 404);
        }

        $stmt = $db->prepare('DELETE FROM expenses WHERE id = ? AND user_id = ?');
        $stmt->execute([$id, $userId]);
        $m = (int)date('n', strtotime($exp['expense_date']));
        $y = (int)date('Y', strtotime($exp['expense_date']));
        generateMonthlyFinancialRecord($userId, $y, $m);

        jsonResponse(['success' => true, 'message' => 'Expense deleted']);

    } elseif ($action === 'edit') {
        $id = (int)($input['id'] ?? 0);
        $title = sanitize((string)($input['title'] ?? ''));
        $amount = (float)($input['amount'] ?? 0);
        $category = sanitize((string)($input['category'] ?? 'Other'));
        $expenseDate = trim((string)($input['expense_date'] ?? date('Y-m-d')));
        $pm = (string)($input['payment_method'] ?? 'cash');
        $paymentMethod = in_array($pm, $allowedPaymentMethods, true) ? $pm : 'cash';
        $notes = sanitize((string)($input['notes'] ?? ''));

        if ($id <= 0 || empty($title) || $amount <= 0 || !isValidDate($expenseDate)) {
            jsonResponse(['success' => false, 'message' => 'Invalid parameters'], 422);
        }

        $stmt = $db->prepare('SELECT expense_date FROM expenses WHERE id = ? AND user_id = ?');
        $stmt->execute([$id, $userId]);
        $oldExp = $stmt->fetch();

        if (!$oldExp) {
            jsonResponse(['success' => false, 'message' => 'Expense not found'], 404);
        }

        $stmt = $db->prepare(
            'UPDATE expenses SET category = ?, title = ?, amount = ?, expense_date = ?, payment_method = ?, notes = ?
             WHERE id = ? AND user_id = ?'
        );
        $stmt->execute([$category, $title, $amount, $expenseDate, $paymentMethod, $notes, $id, $userId]);

        $oldM = (int)date('n', strtotime($oldExp['expense_date']));
        $oldY = (int)date('Y', strtotime($oldExp['expense_date']));
        generateMonthlyFinancialRecord($userId, $oldY, $oldM);

        $newM = (int)date('n', strtotime($expenseDate));
        $newY = (int)date('Y', strtotime($expenseDate));
        if ($newY !== $oldY || $newM !== $oldM) {
            generateMonthlyFinancialRecord($userId, $newY, $newM);
        }

        jsonResponse(['success' => true, 'message' => 'Expense updated successfully']);

    } elseif ($action === 'add') {
        $title = sanitize((string)($input['title'] ?? ''));
        $amount = (float)($input['amount'] ?? 0);
        $category = sanitize((string)($input['category'] ?? 'Other'));
        $expenseDate = trim((string)($input['expense_date'] ?? date('Y-m-d')));
        $pm = (string)($input['payment_method'] ?? 'cash');
        $paymentMethod = in_array($pm, $allowedPaymentMethods, true) ? $pm : 'cash';
        $notes = sanitize((string)($input['notes'] ?? ''));

        if (empty($title) || $amount <= 0 || !isValidDate($expenseDate)) {
            jsonResponse(['success' => false, 'message' => 'Invalid parameters'], 422);
        }

        $stmt = $db->prepare(
            'INSERT INTO expenses (user_id, category, title, amount, expense_date, payment_method, notes)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$userId, $category, $title, $amount, $expenseDate, $paymentMethod, $notes]);
        $id = (int)$db->lastInsertId();

        $m = (int)date('n', strtotime($expenseDate));
        $y = (int)date('Y', strtotime($expenseDate));
        generateMonthlyFinancialRecord($userId, $y, $m);

        jsonResponse(['success' => true, 'id' => $id, 'message' => 'Expense created successfully'], 201);
    }

    jsonResponse(['success' => false, 'message' => 'Unknown action'], 400);
}

jsonResponse(['success' => false, 'message' => 'Method not allowed'], 405);
