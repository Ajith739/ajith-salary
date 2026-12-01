<?php
/**
 * CALENDAR VIEW — Working Days, Indian Holidays & Daily Expenses
 */
define('PAGE_TITLE', 'Calendar');
define('PAGE_ID', 'calendar');

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/calendar.php';
require_once __DIR__ . '/../includes/finance.php';

startSecureSession();
requireAuth();

$userId = getCurrentUserId();
$db = getDB();
$settings = getUserSettings($userId);

$year = max(2000, min(2100, (int)($_GET['year'] ?? date('Y'))));
$month = max(1, min(12, (int)($_GET['month'] ?? date('n'))));

$successMsg = '';
$errorMsg = '';

$allowedPaymentMethods = ['cash', 'upi', 'bank', 'card', 'wallet', 'other'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRF()) {
        $errorMsg = 'Security token expired. Please try again.';
    } else {
        $action = $_POST['action'] ?? '';

        if ($action === 'update_travel_cost') {
            $newCost = max(0.0, (float)($_POST['daily_travel_cost'] ?? 40));
            $stmt = $db->prepare('UPDATE financial_settings SET daily_travel_cost = ? WHERE user_id = ?');
            $stmt->execute([$newCost, $userId]);
            invalidateUserSettingsCache($userId);
            $settings = getUserSettings($userId);
            generateMonthlyFinancialRecord($userId, $year, $month);
            $successMsg = 'Daily travel allowance updated to ' . formatINR($newCost) . '.';

        } elseif ($action === 'add_date_expense') {
            $title = sanitize($_POST['title'] ?? '');
            $amount = (float)($_POST['amount'] ?? 0);
            $category = sanitize($_POST['category'] ?? 'Travel');
            $expenseDate = trim($_POST['expense_date'] ?? date('Y-m-d'));
            $paymentMethod = in_array($_POST['payment_method'] ?? '', $allowedPaymentMethods, true) ? $_POST['payment_method'] : 'cash';
            $notes = sanitize($_POST['notes'] ?? '');

            if (!consumeIdempotencyKey($_POST['idempotency_key'] ?? null)) {
                $successMsg = 'This expense was already logged.';
            } elseif (empty($title) || $amount <= 0 || !isValidDate($expenseDate)) {
                $errorMsg = 'Please provide a valid title, positive amount, and date.';
            } else {
                $stmt = $db->prepare(
                    'INSERT INTO expenses (user_id, category, title, amount, expense_date, payment_method, notes)
                     VALUES (?, ?, ?, ?, ?, ?, ?)'
                );
                $stmt->execute([$userId, $category, $title, $amount, $expenseDate, $paymentMethod, $notes]);

                $expM = (int)date('n', strtotime($expenseDate));
                $expY = (int)date('Y', strtotime($expenseDate));
                generateMonthlyFinancialRecord($userId, $expY, $expM);

                $successMsg = 'Expense of ' . formatINR($amount) . ' logged for ' . date('d M Y', strtotime($expenseDate)) . '.';
            }

        } elseif ($action === 'edit_date_expense') {
            $expenseId = (int)($_POST['expense_id'] ?? 0);
            $title = sanitize($_POST['title'] ?? '');
            $amount = (float)($_POST['amount'] ?? 0);
            $category = sanitize($_POST['category'] ?? 'Travel');
            $expenseDate = trim($_POST['expense_date'] ?? date('Y-m-d'));
            $paymentMethod = in_array($_POST['payment_method'] ?? '', $allowedPaymentMethods, true) ? $_POST['payment_method'] : 'cash';
            $notes = sanitize($_POST['notes'] ?? '');

            if ($expenseId <= 0 || empty($title) || $amount <= 0 || !isValidDate($expenseDate)) {
                $errorMsg = 'Please provide a valid title, positive amount, and date.';
            } else {
                $stmt = $db->prepare('SELECT expense_date FROM expenses WHERE id = ? AND user_id = ?');
                $stmt->execute([$expenseId, $userId]);
                $oldExp = $stmt->fetch();

                if ($oldExp) {
                    $stmt = $db->prepare(
                        'UPDATE expenses SET category = ?, title = ?, amount = ?, expense_date = ?, payment_method = ?, notes = ?
                         WHERE id = ? AND user_id = ?'
                    );
                    $stmt->execute([$category, $title, $amount, $expenseDate, $paymentMethod, $notes, $expenseId, $userId]);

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

        } elseif ($action === 'delete_date_expense') {
            $expenseId = (int)($_POST['expense_id'] ?? 0);
            $stmt = $db->prepare('SELECT expense_date FROM expenses WHERE id = ? AND user_id = ?');
            $stmt->execute([$expenseId, $userId]);
            $exp = $stmt->fetch();

            if ($exp) {
                $stmt = $db->prepare('DELETE FROM expenses WHERE id = ? AND user_id = ?');
                $stmt->execute([$expenseId, $userId]);

                $expM = (int)date('n', strtotime($exp['expense_date']));
                $expY = (int)date('Y', strtotime($exp['expense_date']));
                generateMonthlyFinancialRecord($userId, $expY, $expM);

                $successMsg = 'Expense deleted.';
            }
        }
    }
}

$calData = getCalendarData($year, $month, $settings);
$workingDays = getWorkingDays($year, $month, $settings);
$dailyTravel = isset($settings['daily_travel_cost']) ? (float)$settings['daily_travel_cost'] : 40.0;
$totalTravelCost = $workingDays * $dailyTravel;
$daysInMonth = $calData['daysInMonth'];
$holidaysCount = $daysInMonth - $workingDays;

$categories = $db->query('SELECT id, name FROM expense_categories ORDER BY name ASC')->fetchAll();

$range = getMonthDateRange($year, $month);

// Single indexed query for all expenses in month; compute daily aggregates in PHP!
$stmt = $db->prepare(
    'SELECT id, category, title, amount, expense_date, payment_method, notes
     FROM expenses
     WHERE user_id = ? AND expense_date >= ? AND expense_date < ?
     ORDER BY expense_date ASC, created_at ASC'
);
$stmt->execute([$userId, $range['start'], $range['end']]);
$monthExpenses = $stmt->fetchAll();

$dailyExpenses = [];
$expensesByDate = [];
foreach ($monthExpenses as $exp) {
    $dateKey = $exp['expense_date'];
    $expensesByDate[$dateKey][] = $exp;
    if (!isset($dailyExpenses[$dateKey])) {
        $dailyExpenses[$dateKey] = ['total' => 0.0, 'count' => 0];
    }
    $dailyExpenses[$dateKey]['total'] += (float)$exp['amount'];
    $dailyExpenses[$dateKey]['count']++;
}

include __DIR__ . '/../includes/header.php';
?>

<!-- ─── PERIOD SELECTOR ─── -->
<div class="period-selector">
    <div>
        <h2 class="page-heading">Working Days &amp; Travel Calendar</h2>
        <p class="page-lead">Select any day to view, add, or edit expenses</p>
    </div>

    <div class="period-controls">
        <a href="?year=<?= $month == 1 ? $year - 1 : $year ?>&amp;month=<?= $month == 1 ? 12 : $month - 1 ?>"
           class="btn-icon" aria-label="Previous month" title="Previous month">
            <i class="fas fa-chevron-left" aria-hidden="true"></i>
        </a>
        <span class="period-current"><?= getMonthName($month) ?> <?= $year ?></span>
        <a href="?year=<?= $month == 12 ? $year + 1 : $year ?>&amp;month=<?= $month == 12 ? 1 : $month + 1 ?>"
           class="btn-icon" aria-label="Next month" title="Next month">
            <i class="fas fa-chevron-right" aria-hidden="true"></i>
        </a>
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
<section class="kpi-grid-4" aria-label="Calendar summary">
    <div class="stat-card stat-income">
        <div class="stat-card-top">
            <span class="stat-label">Working Days</span>
            <div class="stat-icon" aria-hidden="true"><i class="fas fa-briefcase"></i></div>
        </div>
        <div class="stat-content">
            <div class="stat-value"><?= $workingDays ?> Days</div>
            <div class="stat-meta">Mon-Fri + 1st/3rd/5th Sat</div>
        </div>
    </div>

    <div class="stat-card stat-expense">
        <div class="stat-card-top">
            <span class="stat-label">Holidays &amp; Weekends</span>
            <div class="stat-icon" aria-hidden="true"><i class="fas fa-coffee"></i></div>
        </div>
        <div class="stat-content">
            <div class="stat-value"><?= $holidaysCount ?> Days</div>
            <div class="stat-meta">Sundays + 2nd/4th Saturdays</div>
        </div>
    </div>

    <div class="stat-card stat-friends">
        <div class="stat-card-top">
            <span class="stat-label">Calculated Travel Cost</span>
            <div class="stat-icon" aria-hidden="true"><i class="fas fa-bus"></i></div>
        </div>
        <div class="stat-content">
            <div class="stat-value"><?= formatINR($totalTravelCost) ?></div>
            <div class="stat-meta"><?= $workingDays ?> days × <?= formatINR($dailyTravel) ?>/day</div>
        </div>
    </div>

    <div class="stat-card stat-balance">
        <div class="stat-card-top">
            <span class="stat-label">Daily Travel Rate</span>
            <button type="button" class="btn-table-action sm edit" title="Edit daily travel cost" aria-label="Edit daily travel allowance"
                    onclick="openEditTravelCostModal(<?= $dailyTravel ?>)">
                <i class="fas fa-edit" aria-hidden="true"></i>
            </button>
        </div>
        <div class="stat-content">
            <div class="stat-value"><?= formatINR($dailyTravel) ?></div>
            <div class="stat-meta">Per working day</div>
        </div>
    </div>
</section>

<!-- ─── CALENDAR CONTAINER ─── -->
<div class="calendar-card">
    <div class="card-header-bar" style="border-bottom: 1px solid var(--border-color); padding-bottom: 14px; margin-bottom: 16px;">
        <h3 class="section-heading">
            <i class="far fa-calendar-alt text-primary-accent" aria-hidden="true"></i> <?= getMonthName($month) ?> <?= $year ?>
        </h3>
        <div class="calendar-legend">
            <span class="legend-item">
                <span class="legend-dot" style="background-color: var(--primary);"></span> Working Day
            </span>
            <span class="legend-item">
                <span class="legend-dot" style="background-color: var(--danger);"></span> Holiday
            </span>
            <span class="legend-item">
                <span class="legend-dot" style="background-color: var(--warning);"></span> Logged Expenses
            </span>
        </div>
    </div>

    <div class="calendar-grid" role="grid" aria-label="<?= getMonthName($month) ?> <?= $year ?> calendar">
        <div class="calendar-header-day text-danger">Sun</div>
        <div class="calendar-header-day">Mon</div>
        <div class="calendar-header-day">Tue</div>
        <div class="calendar-header-day">Wed</div>
        <div class="calendar-header-day">Thu</div>
        <div class="calendar-header-day">Fri</div>
        <div class="calendar-header-day text-danger">Sat</div>

        <?php for ($i = 0; $i < $calData['firstDayOfWeek']; $i++): ?>
        <div class="calendar-day-cell empty" aria-hidden="true"></div>
        <?php endfor; ?>

        <?php foreach ($calData['days'] as $day):
            $dateStr = $day['date'];
            $hasExpense = isset($dailyExpenses[$dateStr]);
            $expData = $hasExpense ? $dailyExpenses[$dateStr] : null;
            $holidayLabel = (string)($day['holidayType'] ?? '');
        ?>
        <div class="calendar-day-cell <?= $day['isHoliday'] ? 'is-holiday' : 'is-working' ?> <?= $day['isToday'] ? 'is-today' : '' ?>"
             role="button" tabindex="0"
             aria-label="<?= e($dateStr . ($day['isHoliday'] ? ' ' . $holidayLabel : ' Working day')) ?>"
             onclick='openDateExpenseModal(<?= json_encode($dateStr) ?>, <?= $day["isHoliday"] ? "true" : "false" ?>, <?= json_encode($holidayLabel) ?>)'
             onkeydown='if(event.key==="Enter"||event.key===" "){event.preventDefault();openDateExpenseModal(<?= json_encode($dateStr) ?>, <?= $day["isHoliday"] ? "true" : "false" ?>, <?= json_encode($holidayLabel) ?>);}'>
            <div class="calendar-cell-top">
                <span class="calendar-date-num"><?= (int)$day['day'] ?></span>
                <?php if ($day['isToday']): ?>
                <span class="badge-custom status-active" style="font-size: 10px; padding: 1px 6px;">Today</span>
                <?php endif; ?>
            </div>

            <?php if ($day['isHoliday']): ?>
            <div class="calendar-holiday-tag" title="<?= e($holidayLabel) ?>"><?= e($holidayLabel) ?></div>
            <?php else: ?>
            <div class="calendar-travel-tag">Travel: <?= formatINR($dailyTravel) ?></div>
            <?php endif; ?>

            <?php if ($hasExpense): ?>
            <div class="calendar-expense-tag tabular-nums" title="<?= (int)$expData['count'] ?> expense(s)">
                <i class="fas fa-receipt" aria-hidden="true"></i> <?= formatINR($expData['total']) ?>
            </div>
            <?php endif; ?>
        </div>
        <?php endforeach; ?>
    </div>
</div>

<script>
window.CALENDAR_EXPENSES = <?= json_encode($expensesByDate, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
window.EXPENSE_CATEGORIES = <?= json_encode(array_column($categories, 'name')) ?>;
window.DAILY_TRAVEL = <?= (float)$dailyTravel ?>;

function openDateExpenseModal(dateStr, isHoliday, holidayName) {
    const list = window.CALENDAR_EXPENSES[dateStr] || [];
    const catOptions = window.EXPENSE_CATEGORIES.map(c => `<option value="${escapeHtml(c)}" ${c === 'Travel' ? 'selected' : ''}>${escapeHtml(c)}</option>`).join('');

    const dateBadge = isHoliday
        ? `<span class="badge-custom status-danger"><i class="fas fa-coffee" aria-hidden="true"></i> ${escapeHtml(holidayName || 'Holiday')}</span>`
        : `<span class="badge-custom status-active"><i class="fas fa-briefcase" aria-hidden="true"></i> Working Day (₹${window.DAILY_TRAVEL})</span>`;

    let rowsHtml = '';
    if (list.length === 0) {
        rowsHtml = `
            <div class="sub-surface-box text-center text-muted" style="margin-bottom: 16px;">
                No personal expenses logged for this date.
            </div>
        `;
    } else {
        const totalDayAmount = list.reduce((sum, item) => sum + parseFloat(item.amount || 0), 0);
        rowsHtml = `
            <div style="margin-bottom: 16px;">
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px;">
                    <span class="text-muted" style="font-size: 12px; font-weight: 600; text-transform: uppercase;">Logged Expenses (${list.length})</span>
                    <strong class="text-danger tabular-nums" style="font-size: 14px;">Total: ₹${totalDayAmount.toLocaleString('en-IN')}</strong>
                </div>
                <div class="table-responsive-wrap" style="max-height: 200px; overflow-y: auto; border: 1px solid var(--border-color); border-radius: 8px;">
                    <table class="custom-table" style="font-size: 12.5px;">
                        <thead>
                            <tr>
                                <th>Title</th>
                                <th>Category</th>
                                <th class="text-right">Amount</th>
                                <th class="text-right">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            ${list.map(item => `
                                <tr>
                                    <td style="font-weight: 600;">${escapeHtml(item.title)}</td>
                                    <td><span class="badge-custom status-active">${escapeHtml(item.category)}</span></td>
                                    <td class="text-right tabular-nums text-danger" style="font-weight: 700;">-₹${parseFloat(item.amount).toLocaleString('en-IN')}</td>
                                    <td class="text-right">
                                        <div class="table-actions justify-end">
                                            <button type="button" class="btn-table-action sm edit" title="Edit" aria-label="Edit expense" onclick='openEditDateExpenseModal(${JSON.stringify(item)})'>
                                                <i class="fas fa-edit" aria-hidden="true"></i>
                                            </button>
                                            <form method="POST" action="" style="display: inline;" onsubmit="return confirm('Delete this expense?');">
                                                <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                                                <input type="hidden" name="action" value="delete_date_expense">
                                                <input type="hidden" name="expense_id" value="${parseInt(item.id, 10) || 0}">
                                                <button type="submit" class="btn-table-action sm delete" title="Delete" aria-label="Delete expense">
                                                    <i class="fas fa-trash" aria-hidden="true"></i>
                                                </button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            `).join('')}
                        </tbody>
                    </table>
                </div>
            </div>
        `;
    }

    const html = `
        <div>
            <div style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 8px; margin-bottom: 14px;">
                <strong style="font-size: 15px;"><i class="far fa-calendar" aria-hidden="true"></i> ${escapeHtml(dateStr)}</strong>
                ${dateBadge}
            </div>
            ${rowsHtml}

            <div style="border-top: 1px solid var(--border-color); padding-top: 14px;">
                <h4 style="margin: 0 0 12px 0; font-size: 14px; font-weight: 700;">Add Expense on ${escapeHtml(dateStr)}</h4>
                <form method="POST" action="">
                    <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                    <input type="hidden" name="action" value="add_date_expense">
                    <input type="hidden" name="expense_date" value="${escapeHtml(dateStr)}">

                    <div class="form-grid-2">
                        <div class="form-group-custom">
                            <label for="modalExpTitle">Title <span class="required-mark">*</span></label>
                            <input type="text" id="modalExpTitle" name="title" placeholder="e.g. Commute, Lunch" required>
                        </div>
                        <div class="form-group-custom">
                            <div style="display: flex; justify-content: space-between; align-items: center;">
                                <label for="modalExpAmount">Amount (₹) <span class="required-mark">*</span></label>
                                <button type="button" style="background: none; border: none; color: var(--primary-text); font-size: 11.5px; cursor: pointer; font-weight: 600;"
                                        onclick="document.getElementById('modalExpAmount').value = ${window.DAILY_TRAVEL}; document.getElementById('modalExpTitle').value = 'Daily Commute';">
                                    Use ₹${window.DAILY_TRAVEL}
                                </button>
                            </div>
                            <div class="input-icon-wrap">
                                <i class="fas fa-rupee-sign" aria-hidden="true"></i>
                                <input type="number" id="modalExpAmount" step="0.01" min="0.01" name="amount" placeholder="0.00" required>
                            </div>
                        </div>
                    </div>

                    <div class="form-grid-2">
                        <div class="form-group-custom">
                            <label for="modalExpCat">Category</label>
                            <select id="modalExpCat" name="category">${catOptions}</select>
                        </div>
                        <div class="form-group-custom">
                            <label for="modalExpPay">Payment Method</label>
                            <select id="modalExpPay" name="payment_method">
                                <option value="cash">Cash</option>
                                <option value="upi" selected>UPI</option>
                                <option value="card">Card</option>
                                <option value="bank">Bank Transfer</option>
                            </select>
                        </div>
                    </div>

                    <div class="form-group-custom">
                        <label for="modalExpNotes">Notes (optional)</label>
                        <input id="modalExpNotes" type="text" name="notes" placeholder="Remarks or memo...">
                    </div>

                    <button type="submit" class="btn-primary-custom btn-full">
                        <i class="fas fa-plus" aria-hidden="true"></i> Save Expense
                    </button>
                </form>
            </div>
        </div>
    `;

    window.openModal('Date Expenses — ' + dateStr, html);
}

function openEditDateExpenseModal(exp) {
    if (!exp) return;
    const catOptions = window.EXPENSE_CATEGORIES.map(c => `<option value="${escapeHtml(c)}" ${exp.category === c ? 'selected' : ''}>${escapeHtml(c)}</option>`).join('');
    const paymentMethods = ['cash', 'upi', 'card', 'bank'];
    const payOptions = paymentMethods.map(p => `<option value="${p}" ${exp.payment_method === p ? 'selected' : ''}>${p.toUpperCase()}</option>`).join('');

    const html = `
        <form method="POST" action="">
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="action" value="edit_date_expense">
            <input type="hidden" name="expense_id" value="${parseInt(exp.id, 10) || 0}">

            <div class="form-group-custom">
                <label for="editCalExpTitle">Title <span class="required-mark">*</span></label>
                <div class="input-icon-wrap">
                    <i class="fas fa-tag" aria-hidden="true"></i>
                    <input id="editCalExpTitle" type="text" name="title" value="${escapeHtml(exp.title || '')}" required>
                </div>
            </div>

            <div class="form-grid-2">
                <div class="form-group-custom">
                    <label for="editCalExpAmt">Amount (₹) <span class="required-mark">*</span></label>
                    <div class="input-icon-wrap">
                        <i class="fas fa-rupee-sign" aria-hidden="true"></i>
                        <input id="editCalExpAmt" type="number" step="0.01" min="0.01" name="amount" value="${escapeHtml(exp.amount)}" required>
                    </div>
                </div>
                <div class="form-group-custom">
                    <label for="editCalExpDate">Expense Date <span class="required-mark">*</span></label>
                    <input id="editCalExpDate" type="date" name="expense_date" value="${escapeHtml(exp.expense_date)}" required>
                </div>
            </div>

            <div class="form-grid-2">
                <div class="form-group-custom">
                    <label for="editCalExpCat">Category</label>
                    <select id="editCalExpCat" name="category">${catOptions}</select>
                </div>
                <div class="form-group-custom">
                    <label for="editCalExpPay">Payment Method</label>
                    <select id="editCalExpPay" name="payment_method">${payOptions}</select>
                </div>
            </div>

            <div class="form-group-custom">
                <label for="editCalExpNotes">Notes (optional)</label>
                <textarea id="editCalExpNotes" name="notes" rows="2">${escapeHtml(exp.notes || '')}</textarea>
            </div>

            <button type="submit" class="btn-primary-custom btn-full">
                <i class="fas fa-save" aria-hidden="true"></i> Update Expense
            </button>
        </form>
    `;
    window.openModal('Edit Expense — ' + exp.expense_date, html);
}

function openEditTravelCostModal(currentCost) {
    const html = `
        <form method="POST" action="">
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="action" value="update_travel_cost">

            <p class="text-muted" style="margin-bottom: 14px;">
                Update your daily commute travel cost. Multiplied automatically across working days in your calendar.
            </p>

            <div class="form-group-custom">
                <label for="editDailyTravel">Daily Travel Allowance (₹ / working day) <span class="required-mark">*</span></label>
                <div class="input-icon-wrap">
                    <i class="fas fa-bus" aria-hidden="true"></i>
                    <input id="editDailyTravel" type="number" step="0.01" min="0" name="daily_travel_cost" value="${parseFloat(currentCost) || 0}" required>
                </div>
            </div>

            <button type="submit" class="btn-primary-custom btn-full">
                <i class="fas fa-save" aria-hidden="true"></i> Save Travel Allowance
            </button>
        </form>
    `;
    window.openModal('Edit Daily Travel Allowance', html);
}
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
