<?php
/**
 * EXPENSES — Full Expense Tracker & Recurring Bills
 */
define('PAGE_TITLE', 'Expenses');
define('PAGE_ID', 'expenses');

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/finance.php';

startSecureSession();
requireAuth();

$userId = getCurrentUserId();
$db = getDB();
$settings = getUserSettings($userId);

$year = max(2000, min(2100, (int)($_GET['year'] ?? date('Y'))));
$month = max(1, min(12, (int)($_GET['month'] ?? date('n'))));
$categoryFilter = sanitize($_GET['category'] ?? '');
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 25;

$successMsg = '';
$errorMsg = '';

$allowedPaymentMethods = ['cash', 'upi', 'bank', 'card', 'wallet', 'other'];
$allowedFrequencies = ['daily', 'weekly', 'monthly', 'quarterly', 'yearly'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRF()) {
        $errorMsg = 'Security token expired. Please try again.';
    } else {
        $action = $_POST['action'] ?? '';

        if ($action === 'add_expense') {
            $title = sanitize($_POST['title'] ?? '');
            $amount = (float)($_POST['amount'] ?? 0);
            $category = sanitize($_POST['category'] ?? 'Other');
            $expenseDate = trim($_POST['expense_date'] ?? date('Y-m-d'));
            $paymentMethod = in_array($_POST['payment_method'] ?? '', $allowedPaymentMethods, true) ? $_POST['payment_method'] : 'cash';
            $isRecurring = isset($_POST['is_recurring']) ? 1 : 0;
            $notes = sanitize($_POST['notes'] ?? '');

            if (!consumeIdempotencyKey($_POST['idempotency_key'] ?? null)) {
                $successMsg = 'This expense was already recorded.';
            } elseif (empty($title) || $amount <= 0 || !isValidDate($expenseDate)) {
                $errorMsg = 'Please provide a valid title, positive amount, and date.';
            } else {
                $stmt = $db->prepare(
                    'INSERT INTO expenses (user_id, category, title, amount, expense_date, payment_method, is_recurring, notes)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $stmt->execute([$userId, $category, $title, $amount, $expenseDate, $paymentMethod, $isRecurring, $notes]);

                $expMonth = (int)date('n', strtotime($expenseDate));
                $expYear = (int)date('Y', strtotime($expenseDate));
                generateMonthlyFinancialRecord($userId, $expYear, $expMonth);

                $successMsg = 'Expense of ' . formatINR($amount) . ' added successfully.';
            }
        } elseif ($action === 'edit_expense') {
            $expenseId = (int)($_POST['expense_id'] ?? 0);
            $title = sanitize($_POST['title'] ?? '');
            $amount = (float)($_POST['amount'] ?? 0);
            $category = sanitize($_POST['category'] ?? 'Other');
            $expenseDate = trim($_POST['expense_date'] ?? date('Y-m-d'));
            $paymentMethod = in_array($_POST['payment_method'] ?? '', $allowedPaymentMethods, true) ? $_POST['payment_method'] : 'cash';
            $isRecurring = isset($_POST['is_recurring']) ? 1 : 0;
            $notes = sanitize($_POST['notes'] ?? '');

            if ($expenseId <= 0 || empty($title) || $amount <= 0 || !isValidDate($expenseDate)) {
                $errorMsg = 'Please provide a valid title, positive amount, and date.';
            } else {
                $stmt = $db->prepare('SELECT expense_date FROM expenses WHERE id = ? AND user_id = ?');
                $stmt->execute([$expenseId, $userId]);
                $oldExp = $stmt->fetch();

                if ($oldExp) {
                    $stmt = $db->prepare(
                        'UPDATE expenses SET category = ?, title = ?, amount = ?, expense_date = ?, payment_method = ?, is_recurring = ?, notes = ?
                         WHERE id = ? AND user_id = ?'
                    );
                    $stmt->execute([$category, $title, $amount, $expenseDate, $paymentMethod, $isRecurring, $notes, $expenseId, $userId]);

                    $oldM = (int)date('n', strtotime($oldExp['expense_date']));
                    $oldY = (int)date('Y', strtotime($oldExp['expense_date']));
                    generateMonthlyFinancialRecord($userId, $oldY, $oldM);

                    $newM = (int)date('n', strtotime($expenseDate));
                    $newY = (int)date('Y', strtotime($expenseDate));
                    if ($newY !== $oldY || $newM !== $oldM) {
                        generateMonthlyFinancialRecord($userId, $newY, $newM);
                    }

                    $successMsg = 'Expense updated successfully.';
                } else {
                    $errorMsg = 'Expense record not found.';
                }
            }
        } elseif ($action === 'delete_expense') {
            $expenseId = (int)($_POST['expense_id'] ?? 0);
            $stmt = $db->prepare('SELECT expense_date FROM expenses WHERE id = ? AND user_id = ?');
            $stmt->execute([$expenseId, $userId]);
            $exp = $stmt->fetch();

            if ($exp) {
                $stmt = $db->prepare('DELETE FROM expenses WHERE id = ? AND user_id = ?');
                $stmt->execute([$expenseId, $userId]);

                $expMonth = (int)date('n', strtotime($exp['expense_date']));
                $expYear = (int)date('Y', strtotime($exp['expense_date']));
                generateMonthlyFinancialRecord($userId, $expYear, $expMonth);

                $successMsg = 'Expense deleted.';
            }
        } elseif ($action === 'add_recurring') {
            $name = sanitize($_POST['name'] ?? '');
            $amount = (float)($_POST['amount'] ?? 0);
            $category = sanitize($_POST['category'] ?? 'Bills');
            $frequency = in_array($_POST['frequency'] ?? '', $allowedFrequencies, true) ? $_POST['frequency'] : 'monthly';
            $startDate = trim($_POST['start_date'] ?? date('Y-m-d'));
            $notes = sanitize($_POST['notes'] ?? '');

            if (empty($name) || $amount <= 0 || !isValidDate($startDate)) {
                $errorMsg = 'Please provide valid recurring bill details.';
            } else {
                $stmt = $db->prepare(
                    'INSERT INTO recurring_expenses (user_id, name, amount, category, frequency, start_date, notes)
                     VALUES (?, ?, ?, ?, ?, ?, ?)'
                );
                $stmt->execute([$userId, $name, $amount, $category, $frequency, $startDate, $notes]);
                generateMonthlyFinancialRecord($userId, $year, $month);
                $successMsg = 'Recurring expense added successfully.';
            }
        } elseif ($action === 'edit_recurring') {
            $recId = (int)($_POST['recurring_id'] ?? 0);
            $name = sanitize($_POST['name'] ?? '');
            $amount = (float)($_POST['amount'] ?? 0);
            $category = sanitize($_POST['category'] ?? 'Bills');
            $frequency = in_array($_POST['frequency'] ?? '', $allowedFrequencies, true) ? $_POST['frequency'] : 'monthly';
            $startDate = trim($_POST['start_date'] ?? date('Y-m-d'));
            $notes = sanitize($_POST['notes'] ?? '');

            if ($recId <= 0 || empty($name) || $amount <= 0 || !isValidDate($startDate)) {
                $errorMsg = 'Please provide valid recurring bill details.';
            } else {
                $stmt = $db->prepare(
                    'UPDATE recurring_expenses SET name = ?, amount = ?, category = ?, frequency = ?, start_date = ?, notes = ?
                     WHERE id = ? AND user_id = ?'
                );
                $stmt->execute([$name, $amount, $category, $frequency, $startDate, $notes, $recId, $userId]);
                generateMonthlyFinancialRecord($userId, $year, $month);
                $successMsg = 'Recurring expense updated successfully.';
            }
        } elseif ($action === 'delete_recurring') {
            $recId = (int)($_POST['recurring_id'] ?? 0);
            $stmt = $db->prepare('DELETE FROM recurring_expenses WHERE id = ? AND user_id = ?');
            $stmt->execute([$recId, $userId]);
            generateMonthlyFinancialRecord($userId, $year, $month);
            $successMsg = 'Recurring expense removed.';
        }
    }
}

$categories = $db->query('SELECT id, name FROM expense_categories ORDER BY name ASC')->fetchAll();

$range = getMonthDateRange($year, $month);

// Monthly total & top category using index-friendly range
$stmt = $db->prepare(
    'SELECT category, SUM(amount) AS cat_sum, COUNT(*) AS cat_cnt
     FROM expenses
     WHERE user_id = ? AND expense_date >= ? AND expense_date < ?
     GROUP BY category ORDER BY cat_sum DESC'
);
$stmt->execute([$userId, $range['start'], $range['end']]);
$categoryStats = $stmt->fetchAll();

$totalMonthExpenses = 0.0;
$totalMonthCount = 0;
foreach ($categoryStats as $cs) {
    $totalMonthExpenses += (float)$cs['cat_sum'];
    $totalMonthCount += (int)$cs['cat_cnt'];
}
$topCatName = !empty($categoryStats) ? $categoryStats[0]['category'] : 'None';
$topCatAmount = !empty($categoryStats) ? (float)$categoryStats[0]['cat_sum'] : 0.0;

// Filtered count for pagination
$whereSql = 'user_id = ? AND expense_date >= ? AND expense_date < ?';
$whereParams = [$userId, $range['start'], $range['end']];
if (!empty($categoryFilter)) {
    $whereSql .= ' AND category = ?';
    $whereParams[] = $categoryFilter;
}

$stmt = $db->prepare("SELECT COUNT(*) FROM expenses WHERE {$whereSql}");
$stmt->execute($whereParams);
$filteredCount = (int)$stmt->fetchColumn();

$totalPages = max(1, (int)ceil($filteredCount / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

$stmt = $db->prepare(
    "SELECT id, category, title, amount, expense_date, payment_method, is_recurring, notes
     FROM expenses WHERE {$whereSql}
     ORDER BY expense_date DESC, created_at DESC LIMIT {$perPage} OFFSET {$offset}"
);
$stmt->execute($whereParams);
$expenses = $stmt->fetchAll();

$daysInMonth = cal_days_in_month(CAL_GREGORIAN, $month, $year);
$currentDay = ($year == (int)date('Y') && $month == (int)date('n')) ? (int)date('j') : $daysInMonth;
$dailyAverage = $currentDay > 0 ? ($totalMonthExpenses / $currentDay) : 0;

$recurringExpenses = getActiveRecurringExpenses($userId);
$totalRecurringMonthly = calculateRecurringExpenses($userId, $year, $month);

// Travel & recharge summary from settings/calendar
$workingDays = getWorkingDays($year, $month, $settings);
$travelCost = $workingDays * (float)$settings['daily_travel_cost'];
$rechargeCost = calculateMonthlyRecharge($userId, $year, $month);

include __DIR__ . '/../includes/header.php';
?>

<!-- ─── PAGE HEADER & ACTIONS ─── -->
<div class="page-header-actions">
    <div>
        <h2 class="page-heading">Expense Tracker</h2>
        <p class="page-lead">Manage daily spending, travel allowance, and recurring bills</p>
    </div>
    <div class="action-group">
        <button type="button" class="btn-secondary-custom" onclick="openAddRecurringModal()">
            <i class="fas fa-redo" aria-hidden="true"></i> Add Recurring
        </button>
        <button type="button" class="btn-primary-custom" onclick="openAddExpenseModal()">
            <i class="fas fa-plus" aria-hidden="true"></i> Add Expense
        </button>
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

<!-- ─── STATS CARDS ─── -->
<section class="kpi-grid-4" aria-label="Expense summary">
    <div class="stat-card stat-expense">
        <div class="stat-card-top">
            <span class="stat-label"><?= getMonthName($month) ?> Spending</span>
            <div class="stat-icon" aria-hidden="true"><i class="fas fa-receipt"></i></div>
        </div>
        <div class="stat-content">
            <div class="stat-value"><?= formatINR($totalMonthExpenses) ?></div>
            <div class="stat-meta"><?= $totalMonthCount ?> transaction(s) logged</div>
        </div>
    </div>

    <div class="stat-card stat-income">
        <div class="stat-card-top">
            <span class="stat-label">Daily Average</span>
            <div class="stat-icon" aria-hidden="true"><i class="fas fa-calendar-day"></i></div>
        </div>
        <div class="stat-content">
            <div class="stat-value"><?= formatINR($dailyAverage) ?></div>
            <div class="stat-meta">Over <?= $currentDay ?> day(s)</div>
        </div>
    </div>

    <div class="stat-card stat-friends">
        <div class="stat-card-top">
            <span class="stat-label">Top Category</span>
            <div class="stat-icon" aria-hidden="true"><i class="fas fa-chart-pie"></i></div>
        </div>
        <div class="stat-content">
            <div class="stat-value stat-value-sm"><?= e($topCatName) ?></div>
            <div class="stat-meta"><?= formatINR($topCatAmount) ?> spent</div>
        </div>
    </div>

    <div class="stat-card stat-emi">
        <div class="stat-card-top">
            <span class="stat-label">Fixed + Recurring</span>
            <div class="stat-icon" aria-hidden="true"><i class="fas fa-redo"></i></div>
        </div>
        <div class="stat-content">
            <div class="stat-value"><?= formatINR($totalRecurringMonthly + $travelCost + $rechargeCost) ?></div>
            <div class="stat-meta">Bills <?= formatINR($totalRecurringMonthly) ?> · Travel <?= formatINR($travelCost) ?></div>
        </div>
    </div>
</section>

<!-- ─── FILTER ROW ─── -->
<div class="filter-bar">
    <form method="GET" action="" class="filter-form">
        <label for="expFilterMonth" class="sr-only">Month</label>
        <select id="expFilterMonth" name="month" class="filter-select">
            <?php for ($m = 1; $m <= 12; $m++): ?>
            <option value="<?= $m ?>" <?= $month == $m ? 'selected' : '' ?>><?= getMonthName($m) ?></option>
            <?php endfor; ?>
        </select>

        <label for="expFilterYear" class="sr-only">Year</label>
        <select id="expFilterYear" name="year" class="filter-select">
            <?php for ($y = (int)date('Y') - 2; $y <= (int)date('Y') + 1; $y++): ?>
            <option value="<?= $y ?>" <?= $year == $y ? 'selected' : '' ?>><?= $y ?></option>
            <?php endfor; ?>
        </select>

        <label for="expFilterCategory" class="sr-only">Category</label>
        <select id="expFilterCategory" name="category" class="filter-select">
            <option value="">All Categories</option>
            <?php foreach ($categories as $cat): ?>
            <option value="<?= e($cat['name']) ?>" <?= $categoryFilter === $cat['name'] ? 'selected' : '' ?>><?= e($cat['name']) ?></option>
            <?php endforeach; ?>
        </select>

        <button type="submit" class="btn-primary-custom btn-sm-custom">
            <i class="fas fa-filter" aria-hidden="true"></i> Filter
        </button>
    </form>

    <div class="filter-meta">
        Showing <strong><?= $filteredCount ?></strong> record(s) for <?= getMonthName($month) ?> <?= $year ?>
    </div>
</div>

<!-- ─── EXPENSES TABLE ─── -->
<div class="table-card">
    <div class="card-header-bar card-header-bordered">
        <h3 class="section-heading">
            <i class="fas fa-list text-primary-accent" aria-hidden="true"></i> <?= getMonthName($month) ?> <?= $year ?> Expenses
        </h3>
        <div class="filter-meta">
            Auto-tracked: Commute <?= formatINR($travelCost) ?> (<?= $workingDays ?> work days) · Recharge <?= formatINR($rechargeCost) ?>
        </div>
    </div>
    <div class="table-responsive-wrap">
        <table class="custom-table">
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Title</th>
                    <th>Category</th>
                    <th>Payment</th>
                    <th class="text-right">Amount</th>
                    <th>Notes</th>
                    <th class="text-right">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($expenses)): ?>
                <tr>
                    <td colspan="7">
                        <div class="empty-state">
                            <i class="fas fa-receipt" aria-hidden="true"></i>
                            <p>No expenses recorded for this period. Click "Add Expense" to log spending.</p>
                        </div>
                    </td>
                </tr>
                <?php else: foreach ($expenses as $exp): ?>
                <tr>
                    <td class="tabular-nums" style="white-space: nowrap; font-weight: 500;">
                        <?= date('d M Y', strtotime($exp['expense_date'])) ?>
                    </td>
                    <td style="font-weight: 600;">
                        <?= e($exp['title']) ?>
                        <?php if ($exp['is_recurring']): ?>
                        <span class="badge-custom status-active" style="margin-left: 6px;">Recurring</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <span class="badge-custom status-active"><?= e($exp['category']) ?></span>
                    </td>
                    <td>
                        <span class="badge-custom status-neutral" style="text-transform: uppercase;">
                            <?= e($exp['payment_method']) ?>
                        </span>
                    </td>
                    <td class="text-right tabular-nums text-danger" style="font-weight: 700; white-space: nowrap;">
                        -<?= formatINR((float)$exp['amount']) ?>
                    </td>
                    <td class="text-muted" style="max-width: 220px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">
                        <?= e($exp['notes'] ?: '—') ?>
                    </td>
                    <td class="text-right">
                        <div class="table-actions justify-end">
                            <button type="button" class="btn-table-action edit" title="Edit expense" aria-label="Edit expense"
                                    onclick='openEditExpenseModal(<?= htmlspecialchars(json_encode($exp), ENT_QUOTES, "UTF-8") ?>)'>
                                <i class="fas fa-edit" aria-hidden="true"></i>
                            </button>
                            <form method="POST" action="" style="display: inline;" onsubmit="return confirm('Delete this expense?');">
                                <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                                <input type="hidden" name="action" value="delete_expense">
                                <input type="hidden" name="expense_id" value="<?= (int)$exp['id'] ?>">
                                <button type="submit" class="btn-table-action delete" title="Delete expense" aria-label="Delete expense">
                                    <i class="fas fa-trash" aria-hidden="true"></i>
                                </button>
                            </form>
                        </div>
                    </td>
                </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
    <?php if ($totalPages > 1): ?>
    <div class="pagination-bar">
        <span>Page <?= $page ?> of <?= $totalPages ?> (<?= $filteredCount ?> records)</span>
        <div class="pagination-links">
            <a href="?month=<?= $month ?>&amp;year=<?= $year ?>&amp;category=<?= urlencode($categoryFilter) ?>&amp;page=<?= max(1, $page - 1) ?>" class="page-btn <?= $page <= 1 ? 'disabled' : '' ?>">Prev</a>
            <a href="?month=<?= $month ?>&amp;year=<?= $year ?>&amp;category=<?= urlencode($categoryFilter) ?>&amp;page=<?= min($totalPages, $page + 1) ?>" class="page-btn <?= $page >= $totalPages ? 'disabled' : '' ?>">Next</a>
        </div>
    </div>
    <?php endif; ?>
</div>

<!-- ─── RECURRING EXPENSES SECTION ─── -->
<div class="table-card">
    <div class="card-header-bar card-header-bordered">
        <h3 class="section-heading">
            <i class="fas fa-redo text-info" aria-hidden="true"></i> Active Subscriptions &amp; Recurring Bills
        </h3>
    </div>
    <div class="table-responsive-wrap">
        <table class="custom-table">
            <thead>
                <tr>
                    <th>Bill / Service</th>
                    <th>Category</th>
                    <th>Frequency</th>
                    <th class="text-right">Amount</th>
                    <th>Start Date</th>
                    <th>Notes</th>
                    <th class="text-right">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($recurringExpenses)): ?>
                <tr>
                    <td colspan="7">
                        <div class="empty-state">
                            <i class="fas fa-redo" aria-hidden="true"></i>
                            <p>No recurring bills configured yet.</p>
                        </div>
                    </td>
                </tr>
                <?php else: foreach ($recurringExpenses as $rec): ?>
                <tr>
                    <td style="font-weight: 600;"><?= e($rec['name']) ?></td>
                    <td><span class="badge-custom status-active"><?= e($rec['category']) ?></span></td>
                    <td style="text-transform: capitalize;"><?= e($rec['frequency']) ?></td>
                    <td class="text-right tabular-nums text-danger" style="font-weight: 700; white-space: nowrap;"><?= formatINR((float)$rec['amount']) ?></td>
                    <td class="tabular-nums" style="white-space: nowrap;"><?= date('d M Y', strtotime($rec['start_date'])) ?></td>
                    <td class="text-muted"><?= e($rec['notes'] ?: '—') ?></td>
                    <td class="text-right">
                        <div class="table-actions justify-end">
                            <button type="button" class="btn-table-action edit" title="Edit recurring bill" aria-label="Edit recurring bill"
                                    onclick='openEditRecurringModal(<?= htmlspecialchars(json_encode($rec), ENT_QUOTES, "UTF-8") ?>)'>
                                <i class="fas fa-edit" aria-hidden="true"></i>
                            </button>
                            <form method="POST" action="" style="display: inline;" onsubmit="return confirm('Remove this recurring bill?');">
                                <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                                <input type="hidden" name="action" value="delete_recurring">
                                <input type="hidden" name="recurring_id" value="<?= (int)$rec['id'] ?>">
                                <button type="submit" class="btn-table-action delete" title="Delete recurring bill" aria-label="Delete recurring bill">
                                    <i class="fas fa-trash" aria-hidden="true"></i>
                                </button>
                            </form>
                        </div>
                    </td>
                </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<script>
window.EXPENSE_CATEGORIES = <?= json_encode(array_column($categories, 'name')) ?>;

function openAddExpenseModal() {
    const categoryOptions = window.EXPENSE_CATEGORIES.map(c => `<option value="${escapeHtml(c)}">${escapeHtml(c)}</option>`).join('');
    const html = `
        <form method="POST" action="">
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="action" value="add_expense">

            <div class="form-group-custom">
                <label for="addExpTitle">Title <span class="required-mark">*</span></label>
                <div class="input-icon-wrap">
                    <i class="fas fa-tag" aria-hidden="true"></i>
                    <input id="addExpTitle" type="text" name="title" placeholder="e.g. Grocery Shopping, Dinner" required>
                </div>
            </div>

            <div class="form-grid-2">
                <div class="form-group-custom">
                    <label for="addExpAmt">Amount (₹) <span class="required-mark">*</span></label>
                    <div class="input-icon-wrap">
                        <i class="fas fa-rupee-sign" aria-hidden="true"></i>
                        <input id="addExpAmt" type="number" step="0.01" min="0.01" name="amount" placeholder="0.00" required>
                    </div>
                </div>
                <div class="form-group-custom">
                    <label for="addExpDate">Expense Date <span class="required-mark">*</span></label>
                    <input id="addExpDate" type="date" name="expense_date" value="<?= date('Y-m-d') ?>" required>
                </div>
            </div>

            <div class="form-grid-2">
                <div class="form-group-custom">
                    <label for="addExpCat">Category</label>
                    <select id="addExpCat" name="category">${categoryOptions}</select>
                </div>
                <div class="form-group-custom">
                    <label for="addExpPay">Payment Method</label>
                    <select id="addExpPay" name="payment_method">
                        <option value="upi">UPI</option>
                        <option value="cash">Cash</option>
                        <option value="bank">Bank Transfer</option>
                        <option value="card">Debit/Credit Card</option>
                    </select>
                </div>
            </div>

            <div class="form-group-custom">
                <label for="addExpNotes">Notes (optional)</label>
                <textarea id="addExpNotes" name="notes" rows="2" placeholder="Add extra details..."></textarea>
            </div>

            <button type="submit" class="btn-primary-custom btn-full">
                <i class="fas fa-plus" aria-hidden="true"></i> Save Expense
            </button>
        </form>
    `;
    window.openModal('Add New Expense', html);
}

function openEditExpenseModal(exp) {
    if (!exp) return;
    const catOptions = window.EXPENSE_CATEGORIES.map(c => `<option value="${escapeHtml(c)}" ${exp.category === c ? 'selected' : ''}>${escapeHtml(c)}</option>`).join('');
    const paymentMethods = ['upi', 'cash', 'bank', 'card'];
    const payOptions = paymentMethods.map(p => `<option value="${p}" ${exp.payment_method === p ? 'selected' : ''}>${p.toUpperCase()}</option>`).join('');

    const html = `
        <form method="POST" action="">
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="action" value="edit_expense">
            <input type="hidden" name="expense_id" value="${parseInt(exp.id, 10) || 0}">

            <div class="form-group-custom">
                <label for="editExpTitle">Title <span class="required-mark">*</span></label>
                <div class="input-icon-wrap">
                    <i class="fas fa-tag" aria-hidden="true"></i>
                    <input id="editExpTitle" type="text" name="title" value="${escapeHtml(exp.title || '')}" required>
                </div>
            </div>

            <div class="form-grid-2">
                <div class="form-group-custom">
                    <label for="editExpAmt">Amount (₹) <span class="required-mark">*</span></label>
                    <div class="input-icon-wrap">
                        <i class="fas fa-rupee-sign" aria-hidden="true"></i>
                        <input id="editExpAmt" type="number" step="0.01" min="0.01" name="amount" value="${escapeHtml(exp.amount)}" required>
                    </div>
                </div>
                <div class="form-group-custom">
                    <label for="editExpDate">Expense Date <span class="required-mark">*</span></label>
                    <input id="editExpDate" type="date" name="expense_date" value="${escapeHtml(exp.expense_date)}" required>
                </div>
            </div>

            <div class="form-grid-2">
                <div class="form-group-custom">
                    <label for="editExpCat">Category</label>
                    <select id="editExpCat" name="category">${catOptions}</select>
                </div>
                <div class="form-group-custom">
                    <label for="editExpPay">Payment Method</label>
                    <select id="editExpPay" name="payment_method">${payOptions}</select>
                </div>
            </div>

            <div class="form-group-custom">
                <label for="editExpNotes">Notes (optional)</label>
                <textarea id="editExpNotes" name="notes" rows="2">${escapeHtml(exp.notes || '')}</textarea>
            </div>

            <button type="submit" class="btn-primary-custom btn-full">
                <i class="fas fa-save" aria-hidden="true"></i> Update Expense
            </button>
        </form>
    `;
    window.openModal('Edit Expense', html);
}

function openAddRecurringModal() {
    const html = `
        <form method="POST" action="">
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="action" value="add_recurring">

            <div class="form-group-custom">
                <label for="addRecName">Bill Name <span class="required-mark">*</span></label>
                <div class="input-icon-wrap">
                    <i class="fas fa-redo" aria-hidden="true"></i>
                    <input id="addRecName" type="text" name="name" placeholder="e.g. WiFi, Netflix, Gym" required>
                </div>
            </div>

            <div class="form-grid-2">
                <div class="form-group-custom">
                    <label for="addRecAmt">Amount (₹) <span class="required-mark">*</span></label>
                    <div class="input-icon-wrap">
                        <i class="fas fa-rupee-sign" aria-hidden="true"></i>
                        <input id="addRecAmt" type="number" step="0.01" min="0.01" name="amount" placeholder="0.00" required>
                    </div>
                </div>
                <div class="form-group-custom">
                    <label for="addRecDate">Start Date <span class="required-mark">*</span></label>
                    <input id="addRecDate" type="date" name="start_date" value="<?= date('Y-m-d') ?>" required>
                </div>
            </div>

            <div class="form-grid-2">
                <div class="form-group-custom">
                    <label for="addRecCat">Category</label>
                    <select id="addRecCat" name="category">
                        <option value="Bills">Bills &amp; Utilities</option>
                        <option value="Subscriptions">Subscriptions</option>
                        <option value="Rent">Rent</option>
                        <option value="Health">Health / Gym</option>
                        <option value="Other">Other</option>
                    </select>
                </div>
                <div class="form-group-custom">
                    <label for="addRecFreq">Frequency</label>
                    <select id="addRecFreq" name="frequency">
                        <option value="monthly">Monthly</option>
                        <option value="quarterly">Quarterly</option>
                        <option value="yearly">Yearly</option>
                        <option value="weekly">Weekly</option>
                    </select>
                </div>
            </div>

            <div class="form-group-custom">
                <label for="addRecNotes">Notes (optional)</label>
                <textarea id="addRecNotes" name="notes" rows="2" placeholder="Account numbers, due date remarks..."></textarea>
            </div>

            <button type="submit" class="btn-primary-custom btn-full">
                <i class="fas fa-check" aria-hidden="true"></i> Save Recurring Bill
            </button>
        </form>
    `;
    window.openModal('Add Recurring Bill', html);
}

function openEditRecurringModal(rec) {
    if (!rec) return;
    const cats = ['Bills', 'Subscriptions', 'Rent', 'Health', 'Other'];
    const catOptions = cats.map(c => `<option value="${c}" ${rec.category === c ? 'selected' : ''}>${c}</option>`).join('');
    const freqs = ['monthly', 'quarterly', 'yearly', 'weekly'];
    const freqOptions = freqs.map(f => `<option value="${f}" ${rec.frequency === f ? 'selected' : ''}>${f.charAt(0).toUpperCase() + f.slice(1)}</option>`).join('');

    const html = `
        <form method="POST" action="">
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="action" value="edit_recurring">
            <input type="hidden" name="recurring_id" value="${parseInt(rec.id, 10) || 0}">

            <div class="form-group-custom">
                <label for="editRecName">Bill Name <span class="required-mark">*</span></label>
                <div class="input-icon-wrap">
                    <i class="fas fa-redo" aria-hidden="true"></i>
                    <input id="editRecName" type="text" name="name" value="${escapeHtml(rec.name || '')}" required>
                </div>
            </div>

            <div class="form-grid-2">
                <div class="form-group-custom">
                    <label for="editRecAmt">Amount (₹) <span class="required-mark">*</span></label>
                    <div class="input-icon-wrap">
                        <i class="fas fa-rupee-sign" aria-hidden="true"></i>
                        <input id="editRecAmt" type="number" step="0.01" min="0.01" name="amount" value="${escapeHtml(rec.amount)}" required>
                    </div>
                </div>
                <div class="form-group-custom">
                    <label for="editRecDate">Start Date <span class="required-mark">*</span></label>
                    <input id="editRecDate" type="date" name="start_date" value="${escapeHtml(rec.start_date)}" required>
                </div>
            </div>

            <div class="form-grid-2">
                <div class="form-group-custom">
                    <label for="editRecCat">Category</label>
                    <select id="editRecCat" name="category">${catOptions}</select>
                </div>
                <div class="form-group-custom">
                    <label for="editRecFreq">Frequency</label>
                    <select id="editRecFreq" name="frequency">${freqOptions}</select>
                </div>
            </div>

            <div class="form-group-custom">
                <label for="editRecNotes">Notes (optional)</label>
                <textarea id="editRecNotes" name="notes" rows="2">${escapeHtml(rec.notes || '')}</textarea>
            </div>

            <button type="submit" class="btn-primary-custom btn-full">
                <i class="fas fa-save" aria-hidden="true"></i> Update Recurring Bill
            </button>
        </form>
    `;
    window.openModal('Edit Recurring Bill', html);
}
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
