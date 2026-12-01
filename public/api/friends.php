<?php
/**
 * API — Friends & Personal Loans CRUD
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
    jsonResponse(['success' => true, 'data' => getFriendMoneySummary($userId)]);

} elseif ($method === 'POST') {
    $raw = file_get_contents('php://input');
    $input = ($raw ? json_decode($raw, true) : null) ?: $_POST;
    requireCSRF(is_array($input) ? $input : null);

    $action = $input['action'] ?? '';

    if ($action === 'add_friend') {
        $name = sanitize((string)($input['name'] ?? ''));
        $phone = sanitize((string)($input['phone'] ?? ''));
        $notes = sanitize((string)($input['notes'] ?? ''));

        if (empty($name)) {
            jsonResponse(['success' => false, 'message' => 'Friend name is required'], 422);
        }

        $stmt = $db->prepare('INSERT INTO friends (user_id, name, phone, notes) VALUES (?, ?, ?, ?)');
        $stmt->execute([$userId, $name, $phone, $notes]);
        invalidateFinanceCache($userId);
        jsonResponse(['success' => true, 'id' => (int)$db->lastInsertId(), 'message' => 'Friend added'], 201);

    } elseif ($action === 'edit_friend') {
        $friendId = (int)($input['friend_id'] ?? 0);
        $name = sanitize((string)($input['name'] ?? ''));
        $phone = sanitize((string)($input['phone'] ?? ''));
        $notes = sanitize((string)($input['notes'] ?? ''));

        if ($friendId <= 0 || empty($name)) {
            jsonResponse(['success' => false, 'message' => 'Friend ID and name are required'], 422);
        }

        $stmt = $db->prepare('UPDATE friends SET name = ?, phone = ?, notes = ? WHERE id = ? AND user_id = ?');
        $stmt->execute([$name, $phone, $notes, $friendId, $userId]);
        invalidateFinanceCache($userId);
        jsonResponse(['success' => true, 'message' => 'Friend details updated']);

    } elseif ($action === 'add_transaction') {
        $friendId = (int)($input['friend_id'] ?? 0);
        $t = (string)($input['type'] ?? 'given');
        $type = in_array($t, ['given', 'received', 'repaid'], true) ? $t : 'given';
        $amount = (float)($input['amount'] ?? 0);
        $date = trim((string)($input['transaction_date'] ?? date('Y-m-d')));
        $desc = sanitize((string)($input['description'] ?? ''));

        $ownStmt = $db->prepare('SELECT id FROM friends WHERE id = ? AND user_id = ? LIMIT 1');
        $ownStmt->execute([$friendId, $userId]);
        if (!$ownStmt->fetch() || $amount <= 0 || !isValidDate($date)) {
            jsonResponse(['success' => false, 'message' => 'Invalid transaction data'], 422);
        }

        $stmt = $db->prepare(
            'INSERT INTO friend_transactions (friend_id, user_id, type, amount, transaction_date, description)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$friendId, $userId, $type, $amount, $date, $desc]);
        $txId = (int)$db->lastInsertId();

        $m = (int)date('n', strtotime($date));
        $y = (int)date('Y', strtotime($date));
        generateMonthlyFinancialRecord($userId, $y, $m);

        jsonResponse(['success' => true, 'id' => $txId, 'message' => 'Transaction recorded'], 201);

    } elseif ($action === 'edit_transaction') {
        $txId = (int)($input['transaction_id'] ?? 0);
        $t = (string)($input['type'] ?? 'given');
        $type = in_array($t, ['given', 'received', 'repaid'], true) ? $t : 'given';
        $amount = (float)($input['amount'] ?? 0);
        $date = trim((string)($input['transaction_date'] ?? date('Y-m-d')));
        $desc = sanitize((string)($input['description'] ?? ''));

        if ($txId <= 0 || $amount <= 0 || !isValidDate($date)) {
            jsonResponse(['success' => false, 'message' => 'Invalid transaction data'], 422);
        }

        $stmt = $db->prepare('SELECT transaction_date FROM friend_transactions WHERE id = ? AND user_id = ?');
        $stmt->execute([$txId, $userId]);
        $oldTx = $stmt->fetch();

        if (!$oldTx) {
            jsonResponse(['success' => false, 'message' => 'Transaction not found'], 404);
        }

        $stmt = $db->prepare(
            'UPDATE friend_transactions SET type = ?, amount = ?, transaction_date = ?, description = ? WHERE id = ? AND user_id = ?'
        );
        $stmt->execute([$type, $amount, $date, $desc, $txId, $userId]);

        $oldM = (int)date('n', strtotime($oldTx['transaction_date']));
        $oldY = (int)date('Y', strtotime($oldTx['transaction_date']));
        generateMonthlyFinancialRecord($userId, $oldY, $oldM);

        $newM = (int)date('n', strtotime($date));
        $newY = (int)date('Y', strtotime($date));
        if ($newY !== $oldY || $newM !== $oldM) {
            generateMonthlyFinancialRecord($userId, $newY, $newM);
        }

        jsonResponse(['success' => true, 'message' => 'Transaction updated']);

    } elseif ($action === 'delete_transaction') {
        $txId = (int)($input['transaction_id'] ?? 0);
        $stmt = $db->prepare('SELECT transaction_date FROM friend_transactions WHERE id = ? AND user_id = ?');
        $stmt->execute([$txId, $userId]);
        $oldTx = $stmt->fetch();

        if (!$oldTx) {
            jsonResponse(['success' => false, 'message' => 'Transaction not found'], 404);
        }

        $stmt = $db->prepare('DELETE FROM friend_transactions WHERE id = ? AND user_id = ?');
        $stmt->execute([$txId, $userId]);
        $m = (int)date('n', strtotime($oldTx['transaction_date']));
        $y = (int)date('Y', strtotime($oldTx['transaction_date']));
        generateMonthlyFinancialRecord($userId, $y, $m);

        jsonResponse(['success' => true, 'message' => 'Transaction deleted']);

    } elseif ($action === 'delete_friend') {
        $friendId = (int)($input['friend_id'] ?? 0);
        $stmt = $db->prepare('DELETE FROM friends WHERE id = ? AND user_id = ?');
        $stmt->execute([$friendId, $userId]);
        generateMonthlyFinancialRecord($userId, (int)date('Y'), (int)date('n'));
        jsonResponse(['success' => true, 'message' => 'Friend removed']);
    }

    jsonResponse(['success' => false, 'message' => 'Unknown action'], 400);
}

jsonResponse(['success' => false, 'message' => 'Method not allowed'], 405);
