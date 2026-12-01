<?php
/**
 * API — Financial Goals & Contributions CRUD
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
$allowedPriorities = ['low', 'medium', 'high', 'critical'];

if ($method === 'GET') {
    jsonResponse(['success' => true, 'data' => getGoalProjections($userId)]);

} elseif ($method === 'POST') {
    $raw = file_get_contents('php://input');
    $input = ($raw ? json_decode($raw, true) : null) ?: $_POST;
    requireCSRF(is_array($input) ? $input : null);

    $action = $input['action'] ?? '';

    if ($action === 'add_goal') {
        $name = sanitize((string)($input['name'] ?? ''));
        $targetAmount = (float)($input['target_amount'] ?? 0);
        $savedAmount = max(0.0, (float)($input['saved_amount'] ?? 0));
        $monthlyContrib = max(0.0, (float)($input['monthly_contribution'] ?? 0));
        $targetDate = !empty($input['target_date']) && isValidDate(trim((string)$input['target_date'])) ? trim((string)$input['target_date']) : null;
        $prio = (string)($input['priority'] ?? 'medium');
        $priority = in_array($prio, $allowedPriorities, true) ? $prio : 'medium';
        $icon = sanitize((string)($input['icon'] ?? 'fa-bullseye'));
        $color = preg_match('/^#[a-f0-9]{6}$/i', (string)($input['color'] ?? '')) ? (string)$input['color'] : '#4F46E5';
        $notes = sanitize((string)($input['notes'] ?? ''));

        if (empty($name) || $targetAmount <= 0) {
            jsonResponse(['success' => false, 'message' => 'Invalid goal parameters'], 422);
        }

        $stmt = $db->prepare(
            'INSERT INTO financial_goals
             (user_id, name, target_amount, saved_amount, monthly_contribution, target_date, priority, icon, color, notes)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$userId, $name, $targetAmount, $savedAmount, $monthlyContrib, $targetDate, $priority, $icon, $color, $notes]);
        invalidateFinanceCache($userId);
        jsonResponse(['success' => true, 'id' => (int)$db->lastInsertId(), 'message' => 'Goal created'], 201);

    } elseif ($action === 'add_contribution') {
        $goalId = (int)($input['goal_id'] ?? 0);
        $amount = (float)($input['amount'] ?? 0);
        $date = trim((string)($input['contribution_date'] ?? date('Y-m-d')));
        $notes = sanitize((string)($input['notes'] ?? ''));

        $ownStmt = $db->prepare('SELECT id FROM financial_goals WHERE id = ? AND user_id = ? LIMIT 1');
        $ownStmt->execute([$goalId, $userId]);
        if (!$ownStmt->fetch() || $amount <= 0 || !isValidDate($date)) {
            jsonResponse(['success' => false, 'message' => 'Invalid contribution parameters'], 422);
        }

        $db->beginTransaction();
        try {
            $stmt = $db->prepare(
                'INSERT INTO goal_contributions (goal_id, user_id, amount, contribution_date, notes) VALUES (?, ?, ?, ?, ?)'
            );
            $stmt->execute([$goalId, $userId, $amount, $date, $notes]);

            $stmt = $db->prepare('UPDATE financial_goals SET saved_amount = saved_amount + ? WHERE id = ? AND user_id = ?');
            $stmt->execute([$amount, $goalId, $userId]);
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            jsonResponse(['success' => false, 'message' => 'Failed to save contribution'], 500);
        }

        invalidateFinanceCache($userId);
        jsonResponse(['success' => true, 'message' => 'Contribution added']);

    } elseif ($action === 'edit_goal') {
        $goalId = (int)($input['goal_id'] ?? 0);
        $name = sanitize((string)($input['name'] ?? ''));
        $targetAmount = (float)($input['target_amount'] ?? 0);
        $savedAmount = max(0.0, (float)($input['saved_amount'] ?? 0));
        $monthlyContrib = max(0.0, (float)($input['monthly_contribution'] ?? 0));
        $targetDate = !empty($input['target_date']) && isValidDate(trim((string)$input['target_date'])) ? trim((string)$input['target_date']) : null;
        $prio = (string)($input['priority'] ?? 'medium');
        $priority = in_array($prio, $allowedPriorities, true) ? $prio : 'medium';
        $icon = sanitize((string)($input['icon'] ?? 'fa-bullseye'));
        $color = preg_match('/^#[a-f0-9]{6}$/i', (string)($input['color'] ?? '')) ? (string)$input['color'] : '#4F46E5';
        $notes = sanitize((string)($input['notes'] ?? ''));

        if ($goalId <= 0 || empty($name) || $targetAmount <= 0) {
            jsonResponse(['success' => false, 'message' => 'Invalid goal parameters'], 422);
        }

        $stmt = $db->prepare(
            'UPDATE financial_goals SET
             name = ?, target_amount = ?, saved_amount = ?, monthly_contribution = ?,
             target_date = ?, priority = ?, icon = ?, color = ?, notes = ?
             WHERE id = ? AND user_id = ?'
        );
        $stmt->execute([$name, $targetAmount, $savedAmount, $monthlyContrib, $targetDate, $priority, $icon, $color, $notes, $goalId, $userId]);
        invalidateFinanceCache($userId);
        jsonResponse(['success' => true, 'message' => 'Goal updated']);

    } elseif ($action === 'delete_goal') {
        $goalId = (int)($input['goal_id'] ?? 0);
        $stmt = $db->prepare('DELETE FROM financial_goals WHERE id = ? AND user_id = ?');
        $stmt->execute([$goalId, $userId]);
        invalidateFinanceCache($userId);
        jsonResponse(['success' => true, 'message' => 'Goal removed']);
    }

    jsonResponse(['success' => false, 'message' => 'Unknown action'], 400);
}

jsonResponse(['success' => false, 'message' => 'Method not allowed'], 405);
