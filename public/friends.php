<?php
/**
 * FRIENDS — Friend Loans & Repayments Manager
 */
define('PAGE_TITLE', 'Friends');
define('PAGE_ID', 'friends');

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/finance.php';

startSecureSession();
requireAuth();

$userId = getCurrentUserId();
$db = getDB();

$successMsg = '';
$errorMsg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRF()) {
        $errorMsg = 'Security token expired. Please try again.';
    } else {
        $action = $_POST['action'] ?? '';

        if ($action === 'add_friend') {
            $name = sanitize($_POST['name'] ?? '');
            $phone = sanitize($_POST['phone'] ?? '');
            $notes = sanitize($_POST['notes'] ?? '');

            if (!consumeIdempotencyKey($_POST['idempotency_key'] ?? null)) {
                $successMsg = 'This friend entry was already recorded.';
            } elseif (empty($name)) {
                $errorMsg = 'Friend name is required.';
            } else {
                $stmt = $db->prepare('INSERT INTO friends (user_id, name, phone, notes) VALUES (?, ?, ?, ?)');
                $stmt->execute([$userId, $name, $phone, $notes]);
                invalidateFinanceCache($userId);
                $successMsg = "Friend '{$name}' added successfully.";
            }
        } elseif ($action === 'edit_friend') {
            $friendId = (int)($_POST['friend_id'] ?? 0);
            $name = sanitize($_POST['name'] ?? '');
            $phone = sanitize($_POST['phone'] ?? '');
            $notes = sanitize($_POST['notes'] ?? '');

            if ($friendId <= 0 || empty($name)) {
                $errorMsg = 'Friend name is required.';
            } else {
                $stmt = $db->prepare('UPDATE friends SET name = ?, phone = ?, notes = ? WHERE id = ? AND user_id = ?');
                $stmt->execute([$name, $phone, $notes, $friendId, $userId]);
                invalidateFinanceCache($userId);
                $successMsg = "Friend '{$name}' updated successfully.";
            }
        } elseif ($action === 'add_transaction') {
            $friendId = (int)($_POST['friend_id'] ?? 0);
            $type = in_array($_POST['type'] ?? '', ['given', 'received', 'repaid'], true) ? $_POST['type'] : 'given';
            $amount = (float)($_POST['amount'] ?? 0);
            $date = trim($_POST['transaction_date'] ?? date('Y-m-d'));
            $desc = sanitize($_POST['description'] ?? '');

            // Ownership check on friend_id
            $ownStmt = $db->prepare('SELECT id FROM friends WHERE id = ? AND user_id = ? LIMIT 1');
            $ownStmt->execute([$friendId, $userId]);

            if (!consumeIdempotencyKey($_POST['idempotency_key'] ?? null)) {
                $successMsg = 'This transaction was already recorded.';
            } elseif (!$ownStmt->fetch() || $amount <= 0 || !isValidDate($date)) {
                $errorMsg = 'Please provide valid transaction details.';
            } else {
                $stmt = $db->prepare(
                    'INSERT INTO friend_transactions (friend_id, user_id, type, amount, transaction_date, description)
                     VALUES (?, ?, ?, ?, ?, ?)'
                );
                $stmt->execute([$friendId, $userId, $type, $amount, $date, $desc]);

                $txMonth = (int)date('n', strtotime($date));
                $txYear = (int)date('Y', strtotime($date));
                generateMonthlyFinancialRecord($userId, $txYear, $txMonth);

                $successMsg = ($type === 'given' ? 'Loan of ' : 'Repayment of ') . formatINR($amount) . ' recorded.';
            }
        } elseif ($action === 'edit_transaction') {
            $txId = (int)($_POST['transaction_id'] ?? 0);
            $type = in_array($_POST['type'] ?? '', ['given', 'received', 'repaid'], true) ? $_POST['type'] : 'given';
            $amount = (float)($_POST['amount'] ?? 0);
            $date = trim($_POST['transaction_date'] ?? date('Y-m-d'));
            $desc = sanitize($_POST['description'] ?? '');

            if ($txId <= 0 || $amount <= 0 || !isValidDate($date)) {
                $errorMsg = 'Please provide valid transaction details.';
            } else {
                $stmt = $db->prepare('SELECT transaction_date FROM friend_transactions WHERE id = ? AND user_id = ?');
                $stmt->execute([$txId, $userId]);
                $oldTx = $stmt->fetch();

                if ($oldTx) {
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

                    $successMsg = 'Transaction updated successfully.';
                } else {
                    $errorMsg = 'Transaction not found.';
                }
            }
        } elseif ($action === 'delete_transaction') {
            $txId = (int)($_POST['transaction_id'] ?? 0);
            $stmt = $db->prepare('SELECT transaction_date FROM friend_transactions WHERE id = ? AND user_id = ?');
            $stmt->execute([$txId, $userId]);
            $oldTx = $stmt->fetch();

            if ($oldTx) {
                $stmt = $db->prepare('DELETE FROM friend_transactions WHERE id = ? AND user_id = ?');
                $stmt->execute([$txId, $userId]);

                $m = (int)date('n', strtotime($oldTx['transaction_date']));
                $y = (int)date('Y', strtotime($oldTx['transaction_date']));
                generateMonthlyFinancialRecord($userId, $y, $m);

                $successMsg = 'Transaction removed.';
            }
        } elseif ($action === 'settle_up') {
            $friendId = (int)($_POST['friend_id'] ?? 0);
            $remaining = (float)($_POST['remaining'] ?? 0);

            $ownStmt = $db->prepare('SELECT id FROM friends WHERE id = ? AND user_id = ? LIMIT 1');
            $ownStmt->execute([$friendId, $userId]);

            if ($ownStmt->fetch() && $remaining > 0) {
                $stmt = $db->prepare(
                    'INSERT INTO friend_transactions (friend_id, user_id, type, amount, transaction_date, description)
                     VALUES (?, ?, "repaid", ?, CURDATE(), "Full settlement")'
                );
                $stmt->execute([$friendId, $userId, $remaining]);

                generateMonthlyFinancialRecord($userId, (int)date('Y'), (int)date('n'));
                $successMsg = 'Friend account settled completely.';
            }
        } elseif ($action === 'delete_friend') {
            $friendId = (int)($_POST['friend_id'] ?? 0);
            $stmt = $db->prepare('DELETE FROM friends WHERE id = ? AND user_id = ?');
            $stmt->execute([$friendId, $userId]);

            generateMonthlyFinancialRecord($userId, (int)date('Y'), (int)date('n'));
            $successMsg = 'Friend and history removed.';
        }
    }
}

$summary = getFriendMoneySummary($userId);
$friends = $summary['friends'];

$transactionsByFriend = [];
$stmt = $db->prepare(
    'SELECT id, friend_id, type, amount, transaction_date, description
     FROM friend_transactions WHERE user_id = ? ORDER BY transaction_date DESC, created_at DESC'
);
$stmt->execute([$userId]);
foreach ($stmt->fetchAll() as $t) {
    $transactionsByFriend[$t['friend_id']][] = $t;
}

include __DIR__ . '/../includes/header.php';
?>

<!-- ─── PAGE HEADER & ACTIONS ─── -->
<div class="page-header-actions">
    <div>
        <h2 class="page-heading">Friend Loans &amp; Repayments</h2>
        <p class="page-lead">Track money lent to friends and repayments received</p>
    </div>
    <div class="action-group">
        <button type="button" class="btn-secondary-custom" onclick="openAddFriendModal()">
            <i class="fas fa-user-plus" aria-hidden="true"></i> Add Friend
        </button>
        <?php if (!empty($friends)): ?>
        <button type="button" class="btn-primary-custom" onclick="openRecordTxModal()">
            <i class="fas fa-exchange-alt" aria-hidden="true"></i> Record Transaction
        </button>
        <?php endif; ?>
    </div>
</div>

<!-- ─── FEEDBACK ALERTS ─── -->
<?php if ($successMsg): ?>
<div class="alert-item alert-success" role="status">
    <i class="fas fa-check-circle" aria-hidden="true"></i>
    <span><?= e($successMsg) ?></span>
</div>
<?php endif; ?>

<?php if ($errorMsg): ?>
<div class="alert-item alert-danger" role="alert">
    <i class="fas fa-exclamation-circle" aria-hidden="true"></i>
    <span><?= e($errorMsg) ?></span>
</div>
<?php endif; ?>

<!-- ─── SUMMARY CARDS ─── -->
<section class="kpi-grid-4" aria-label="Friend loan summary">
    <div class="stat-card stat-friends">
        <div class="stat-card-top">
            <span class="stat-label">Total Outstanding</span>
            <div class="stat-icon" aria-hidden="true"><i class="fas fa-hand-holding-usd"></i></div>
        </div>
        <div class="stat-content">
            <div class="stat-value"><?= formatINR($summary['total_outstanding']) ?></div>
            <div class="stat-meta">Awaiting repayment</div>
        </div>
    </div>

    <div class="stat-card stat-expense">
        <div class="stat-card-top">
            <span class="stat-label">Total Lent</span>
            <div class="stat-icon" aria-hidden="true"><i class="fas fa-arrow-up"></i></div>
        </div>
        <div class="stat-content">
            <div class="stat-value"><?= formatINR($summary['total_given']) ?></div>
            <div class="stat-meta">Lifetime money given</div>
        </div>
    </div>

    <div class="stat-card stat-income">
        <div class="stat-card-top">
            <span class="stat-label">Total Repaid</span>
            <div class="stat-icon" aria-hidden="true"><i class="fas fa-arrow-down"></i></div>
        </div>
        <div class="stat-content">
            <div class="stat-value"><?= formatINR($summary['total_repaid']) ?></div>
            <div class="stat-meta">Successfully returned</div>
        </div>
    </div>

    <div class="stat-card stat-balance">
        <div class="stat-card-top">
            <span class="stat-label">Tracked Friends</span>
            <div class="stat-icon" aria-hidden="true"><i class="fas fa-users"></i></div>
        </div>
        <div class="stat-content">
            <div class="stat-value"><?= count($friends) ?></div>
            <div class="stat-meta"><?= count(array_filter($friends, fn($f) => $f['remaining'] > 0)) ?> with pending dues</div>
        </div>
    </div>
</section>

<!-- ─── FRIENDS LEDGER GRID ─── -->
<section class="cards-auto-grid" aria-label="Friends ledger">
    <?php if (empty($friends)): ?>
    <div class="table-card card-padded" style="grid-column: 1 / -1;">
        <div class="empty-state">
            <i class="fas fa-user-friends" aria-hidden="true"></i>
            <p>No friends added yet. Click "Add Friend" to start tracking personal loans.</p>
        </div>
    </div>
    <?php else: foreach ($friends as $f):
        $txList = $transactionsByFriend[$f['id']] ?? [];
    ?>
    <article class="widget-card">
        <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; margin-bottom: 14px;">
            <div style="display: flex; align-items: center; gap: 12px; min-width: 0;">
                <div class="friend-avatar" style="width: 40px; height: 40px; font-size: 15px;" aria-hidden="true">
                    <?= e(strtoupper(substr($f['name'], 0, 1))) ?>
                </div>
                <div style="min-width: 0;">
                    <h3 style="font-weight: 700; margin: 0; font-size: 15px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;"><?= e($f['name']) ?></h3>
                    <span class="text-muted" style="font-size: 12px;"><?= e($f['phone'] ?: 'No phone added') ?></span>
                </div>
            </div>
            <span class="friend-status-badge status-<?= e($f['status']) ?>">
                <?= ucfirst(e($f['status'])) ?>
            </span>
        </div>

        <div class="sub-surface-box" style="margin-bottom: 14px;">
            <div style="display: flex; justify-content: space-between; align-items: baseline; margin-bottom: 6px;">
                <span class="text-muted" style="font-size: 12.5px;">Remaining Due</span>
                <span class="tabular-nums <?= $f['remaining'] > 0 ? 'text-warning' : 'text-success' ?>" style="font-weight: 700; font-size: 17px;">
                    <?= formatINR($f['remaining']) ?>
                </span>
            </div>
            <div style="display: flex; justify-content: space-between; font-size: 12px; color: var(--text-muted);" class="tabular-nums">
                <span>Given: <?= formatINR((float)$f['total_given']) ?></span>
                <span>Repaid: <?= formatINR((float)$f['total_repaid']) ?></span>
            </div>
        </div>

        <div style="display: flex; gap: 8px; margin-bottom: 14px; align-items: center; flex-wrap: wrap;">
            <button type="button" class="btn-primary-custom btn-sm-custom" style="flex: 1;"
                    onclick='openQuickRepayModal(<?= (int)$f['id'] ?>, <?= htmlspecialchars(json_encode($f['name']), ENT_QUOTES, "UTF-8") ?>, <?= (float)$f['remaining'] ?>)'>
                <i class="fas fa-check" aria-hidden="true"></i> Repay
            </button>
            <?php if ($f['remaining'] > 0): ?>
            <form method="POST" action="" style="flex: 1;" onsubmit="return confirm('Settle full remaining balance of <?= formatINR($f['remaining']) ?>?');">
                <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                <input type="hidden" name="action" value="settle_up">
                <input type="hidden" name="friend_id" value="<?= (int)$f['id'] ?>">
                <input type="hidden" name="remaining" value="<?= (float)$f['remaining'] ?>">
                <button type="submit" class="btn-success-custom btn-sm-custom btn-full">
                    <i class="fas fa-handshake" aria-hidden="true"></i> Settle Up
                </button>
            </form>
            <?php endif; ?>
            <button type="button" class="btn-table-action edit" title="Edit friend" aria-label="Edit friend"
                    onclick='openEditFriendModal(<?= htmlspecialchars(json_encode($f), ENT_QUOTES, "UTF-8") ?>)'>
                <i class="fas fa-user-edit" aria-hidden="true"></i>
            </button>
            <form method="POST" action="" onsubmit="return confirm('Delete this friend and all history?');">
                <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                <input type="hidden" name="action" value="delete_friend">
                <input type="hidden" name="friend_id" value="<?= (int)$f['id'] ?>">
                <button type="submit" class="btn-table-action delete" title="Delete friend" aria-label="Delete friend">
                    <i class="fas fa-trash" aria-hidden="true"></i>
                </button>
            </form>
        </div>

        <div style="border-top: 1px solid var(--border-color); padding-top: 12px; margin-top: auto;">
            <div style="font-size: 11px; font-weight: 600; text-transform: uppercase; letter-spacing: 0.04em; color: var(--text-muted); margin-bottom: 8px;">
                Transaction History (<?= count($txList) ?>)
            </div>
            <?php if (empty($txList)): ?>
            <p class="text-muted" style="font-size: 12.5px; margin: 4px 0;">No transactions yet.</p>
            <?php else: foreach (array_slice($txList, 0, 5) as $tx): ?>
            <div style="display: flex; justify-content: space-between; align-items: center; gap: 8px; font-size: 12.5px; padding: 6px 0; border-bottom: 1px dashed var(--border-color);">
                <div style="flex: 1; min-width: 0;">
                    <div style="display: flex; align-items: center; gap: 6px;">
                        <span class="<?= $tx['type'] === 'given' ? 'text-danger' : 'text-success' ?>" style="font-weight: 600;">
                            <?= $tx['type'] === 'given' ? 'Given' : ($tx['type'] === 'received' ? 'Received' : 'Repaid') ?>
                        </span>
                        <span class="text-muted" style="font-size: 11.5px;"><?= date('d M Y', strtotime($tx['transaction_date'])) ?></span>
                    </div>
                    <?php if (!empty($tx['description'])): ?>
                    <div class="text-muted" style="font-size: 11.5px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">
                        <?= e($tx['description']) ?>
                    </div>
                    <?php endif; ?>
                </div>
                <div style="display: flex; align-items: center; gap: 6px;">
                    <span class="tabular-nums <?= $tx['type'] === 'given' ? 'text-danger' : 'text-success' ?>" style="font-weight: 700;">
                        <?= $tx['type'] === 'given' ? '-' : '+' ?><?= formatINR((float)$tx['amount']) ?>
                    </span>
                    <button type="button" class="btn-table-action sm edit" title="Edit transaction" aria-label="Edit transaction"
                            onclick='openEditTxModal(<?= htmlspecialchars(json_encode($tx), ENT_QUOTES, "UTF-8") ?>)'>
                        <i class="fas fa-edit" aria-hidden="true"></i>
                    </button>
                    <form method="POST" action="" style="display: inline;" onsubmit="return confirm('Delete this transaction?');">
                        <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                        <input type="hidden" name="action" value="delete_transaction">
                        <input type="hidden" name="transaction_id" value="<?= (int)$tx['id'] ?>">
                        <button type="submit" class="btn-table-action sm delete" title="Delete transaction" aria-label="Delete transaction">
                            <i class="fas fa-trash" aria-hidden="true"></i>
                        </button>
                    </form>
                </div>
            </div>
            <?php endforeach; endif; ?>
        </div>
    </article>
    <?php endforeach; endif; ?>
</section>

<script>
function openAddFriendModal() {
    const html = `
        <form method="POST" action="">
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="action" value="add_friend">

            <div class="form-group-custom">
                <label for="addFrName">Friend Name <span class="required-mark">*</span></label>
                <div class="input-icon-wrap">
                    <i class="fas fa-user" aria-hidden="true"></i>
                    <input id="addFrName" type="text" name="name" placeholder="Friend full name" required>
                </div>
            </div>

            <div class="form-group-custom">
                <label for="addFrPhone">Phone Number (optional)</label>
                <div class="input-icon-wrap">
                    <i class="fas fa-phone" aria-hidden="true"></i>
                    <input id="addFrPhone" type="text" name="phone" placeholder="+91 98765 43210">
                </div>
            </div>

            <div class="form-group-custom">
                <label for="addFrNotes">Notes</label>
                <textarea id="addFrNotes" name="notes" rows="2" placeholder="Colleague, friend, etc."></textarea>
            </div>

            <button type="submit" class="btn-primary-custom btn-full">
                <i class="fas fa-user-plus" aria-hidden="true"></i> Add Friend
            </button>
        </form>
    `;
    window.openModal('Add New Friend', html);
}

function openEditFriendModal(f) {
    if (!f) return;
    const html = `
        <form method="POST" action="">
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="action" value="edit_friend">
            <input type="hidden" name="friend_id" value="${parseInt(f.id, 10) || 0}">

            <div class="form-group-custom">
                <label for="editFrName">Friend Name <span class="required-mark">*</span></label>
                <div class="input-icon-wrap">
                    <i class="fas fa-user" aria-hidden="true"></i>
                    <input id="editFrName" type="text" name="name" value="${escapeHtml(f.name || '')}" required>
                </div>
            </div>

            <div class="form-group-custom">
                <label for="editFrPhone">Phone Number</label>
                <div class="input-icon-wrap">
                    <i class="fas fa-phone" aria-hidden="true"></i>
                    <input id="editFrPhone" type="text" name="phone" value="${escapeHtml(f.phone || '')}">
                </div>
            </div>

            <div class="form-group-custom">
                <label for="editFrNotes">Notes</label>
                <textarea id="editFrNotes" name="notes" rows="2">${escapeHtml(f.notes || '')}</textarea>
            </div>

            <button type="submit" class="btn-primary-custom btn-full">
                <i class="fas fa-save" aria-hidden="true"></i> Update Friend
            </button>
        </form>
    `;
    window.openModal('Edit Friend Details', html);
}

function openRecordTxModal() {
    const html = `
        <form method="POST" action="">
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="action" value="add_transaction">

            <div class="form-group-custom">
                <label for="txFriendId">Friend <span class="required-mark">*</span></label>
                <select id="txFriendId" name="friend_id" required>
                    <?php foreach ($friends as $f): ?>
                    <option value="<?= (int)$f['id'] ?>"><?= e($f['name']) ?> (Due: <?= formatINR($f['remaining']) ?>)</option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-group-custom">
                <label for="txType">Transaction Type <span class="required-mark">*</span></label>
                <select id="txType" name="type" required>
                    <option value="given">Money Given / Lent (They owe you)</option>
                    <option value="repaid">Money Repaid (Debt reduced)</option>
                    <option value="received">Money Received (Debt reduced)</option>
                </select>
            </div>

            <div class="form-grid-2">
                <div class="form-group-custom">
                    <label for="txAmount">Amount (₹) <span class="required-mark">*</span></label>
                    <div class="input-icon-wrap">
                        <i class="fas fa-rupee-sign" aria-hidden="true"></i>
                        <input id="txAmount" type="number" step="0.01" min="0.01" name="amount" placeholder="0.00" required>
                    </div>
                </div>
                <div class="form-group-custom">
                    <label for="txDate">Date <span class="required-mark">*</span></label>
                    <input id="txDate" type="date" name="transaction_date" value="<?= date('Y-m-d') ?>" required>
                </div>
            </div>

            <div class="form-group-custom">
                <label for="txDesc">Description (optional)</label>
                <textarea id="txDesc" name="description" rows="2" placeholder="Reason or note"></textarea>
            </div>

            <button type="submit" class="btn-primary-custom btn-full">
                <i class="fas fa-save" aria-hidden="true"></i> Save Transaction
            </button>
        </form>
    `;
    window.openModal('Record Friend Transaction', html);
}

function openEditTxModal(tx) {
    if (!tx) return;
    const html = `
        <form method="POST" action="">
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="action" value="edit_transaction">
            <input type="hidden" name="transaction_id" value="${parseInt(tx.id, 10) || 0}">

            <div class="form-group-custom">
                <label for="editTxType">Transaction Type <span class="required-mark">*</span></label>
                <select id="editTxType" name="type" required>
                    <option value="given" ${tx.type === 'given' ? 'selected' : ''}>Money Given / Lent</option>
                    <option value="repaid" ${tx.type === 'repaid' ? 'selected' : ''}>Money Repaid</option>
                    <option value="received" ${tx.type === 'received' ? 'selected' : ''}>Money Received</option>
                </select>
            </div>

            <div class="form-grid-2">
                <div class="form-group-custom">
                    <label for="editTxAmt">Amount (₹) <span class="required-mark">*</span></label>
                    <div class="input-icon-wrap">
                        <i class="fas fa-rupee-sign" aria-hidden="true"></i>
                        <input id="editTxAmt" type="number" step="0.01" min="0.01" name="amount" value="${escapeHtml(tx.amount)}" required>
                    </div>
                </div>
                <div class="form-group-custom">
                    <label for="editTxDate">Date <span class="required-mark">*</span></label>
                    <input id="editTxDate" type="date" name="transaction_date" value="${escapeHtml(tx.transaction_date)}" required>
                </div>
            </div>

            <div class="form-group-custom">
                <label for="editTxDesc">Description (optional)</label>
                <textarea id="editTxDesc" name="description" rows="2">${escapeHtml(tx.description || '')}</textarea>
            </div>

            <button type="submit" class="btn-primary-custom btn-full">
                <i class="fas fa-save" aria-hidden="true"></i> Update Transaction
            </button>
        </form>
    `;
    window.openModal('Edit Transaction', html);
}

function openQuickRepayModal(friendId, friendName, remaining) {
    const safeName = escapeHtml(friendName);
    const remVal = Math.max(0, parseFloat(remaining) || 0);
    const html = `
        <form method="POST" action="">
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="action" value="add_transaction">
            <input type="hidden" name="friend_id" value="${parseInt(friendId, 10) || 0}">
            <input type="hidden" name="type" value="repaid">

            <p class="text-muted" style="margin-bottom: 14px;">
                Recording repayment from <strong>${safeName}</strong>.
                Outstanding balance: <strong>₹${remVal.toLocaleString('en-IN')}</strong>
            </p>

            <div class="form-grid-2">
                <div class="form-group-custom">
                    <label for="repayAmt">Amount Received (₹) <span class="required-mark">*</span></label>
                    <div class="input-icon-wrap">
                        <i class="fas fa-rupee-sign" aria-hidden="true"></i>
                        <input id="repayAmt" type="number" step="0.01" min="0.01" ${remVal > 0 ? 'max="' + remVal + '"' : ''} name="amount" value="${remVal > 0 ? remVal : ''}" required>
                    </div>
                </div>
                <div class="form-group-custom">
                    <label for="repayDate">Date Received <span class="required-mark">*</span></label>
                    <input id="repayDate" type="date" name="transaction_date" value="<?= date('Y-m-d') ?>" required>
                </div>
            </div>

            <div class="form-group-custom">
                <label for="repayNote">Note (optional)</label>
                <input id="repayNote" type="text" name="description" placeholder="UPI / Cash repayment">
            </div>

            <button type="submit" class="btn-success-custom btn-full">
                <i class="fas fa-check" aria-hidden="true"></i> Record Repayment
            </button>
        </form>
    `;
    window.openModal('Record Repayment — ' + friendName, html);
}
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
