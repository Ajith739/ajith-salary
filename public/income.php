<?php
/**
 * INCOME — Salary & Additional Income Management
 */
define('PAGE_TITLE', 'Income');
define('PAGE_ID', 'income');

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
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 25;

$successMsg = '';
$errorMsg = '';

$allowedTypes = ['salary', 'freelance', 'bonus', 'interest', 'refund', 'gift', 'other'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRF()) {
        $errorMsg = 'Security token expired. Please try again.';
    } else {
        $action = $_POST['action'] ?? '';

        if ($action === 'add_income') {
            $type = in_array($_POST['income_type'] ?? '', $allowedTypes, true) ? $_POST['income_type'] : 'freelance';
            $amount = (float)($_POST['amount'] ?? 0);
            $incomeDate = trim($_POST['income_date'] ?? date('Y-m-d'));
            $desc = sanitize($_POST['description'] ?? '');

            if (!consumeIdempotencyKey($_POST['idempotency_key'] ?? null)) {
                $successMsg = 'This income entry was already recorded.';
            } elseif ($amount <= 0 || !isValidDate($incomeDate)) {
                $errorMsg = 'Please enter a valid positive amount and date.';
            } else {
                $stmt = $db->prepare(
                    'INSERT INTO income (user_id, income_type, amount, income_date, description) VALUES (?, ?, ?, ?, ?)'
                );
                $stmt->execute([$userId, $type, $amount, $incomeDate, $desc]);

                $incMonth = (int)date('n', strtotime($incomeDate));
                $incYear = (int)date('Y', strtotime($incomeDate));
                generateMonthlyFinancialRecord($userId, $incYear, $incMonth);

                $successMsg = 'Income of ' . formatINR($amount) . ' added successfully.';
            }
        } elseif ($action === 'edit_income') {
            $incomeId = (int)($_POST['income_id'] ?? 0);
            $type = in_array($_POST['income_type'] ?? '', $allowedTypes, true) ? $_POST['income_type'] : 'freelance';
            $amount = (float)($_POST['amount'] ?? 0);
            $incomeDate = trim($_POST['income_date'] ?? date('Y-m-d'));
            $desc = sanitize($_POST['description'] ?? '');

            if ($incomeId <= 0 || $amount <= 0 || !isValidDate($incomeDate)) {
                $errorMsg = 'Please enter a valid positive amount and date.';
            } else {
                $stmt = $db->prepare('SELECT income_date FROM income WHERE id = ? AND user_id = ?');
                $stmt->execute([$incomeId, $userId]);
                $oldInc = $stmt->fetch();

                if ($oldInc) {
                    $stmt = $db->prepare(
                        'UPDATE income SET income_type = ?, amount = ?, income_date = ?, description = ? WHERE id = ? AND user_id = ?'
                    );
                    $stmt->execute([$type, $amount, $incomeDate, $desc, $incomeId, $userId]);

                    $oldM = (int)date('n', strtotime($oldInc['income_date']));
                    $oldY = (int)date('Y', strtotime($oldInc['income_date']));
                    generateMonthlyFinancialRecord($userId, $oldY, $oldM);

                    $newM = (int)date('n', strtotime($incomeDate));
                    $newY = (int)date('Y', strtotime($incomeDate));
                    if ($newY !== $oldY || $newM !== $oldM) {
                        generateMonthlyFinancialRecord($userId, $newY, $newM);
                    }

                    $successMsg = 'Income entry updated successfully.';
                } else {
                    $errorMsg = 'Income record not found.';
                }
            }
        } elseif ($action === 'edit_salary') {
            $newSalary = (float)($_POST['salary'] ?? 0);
            $newSalaryDate = (int)($_POST['salary_date'] ?? 1);
            if ($newSalary <= 0 || $newSalaryDate < 1 || $newSalaryDate > 31) {
                $errorMsg = 'Please enter a valid salary amount and credit date (1-31).';
            } else {
                $stmt = $db->prepare('UPDATE financial_settings SET salary = ?, salary_date = ? WHERE user_id = ?');
                $stmt->execute([$newSalary, $newSalaryDate, $userId]);
                invalidateUserSettingsCache($userId);
                $settings = getUserSettings($userId);
                generateMonthlyFinancialRecord($userId, $year, $month);
                $successMsg = 'Base monthly salary updated to ' . formatINR($newSalary) . '.';
            }
        } elseif ($action === 'delete_income') {
            $incomeId = (int)($_POST['income_id'] ?? 0);
            $stmt = $db->prepare('SELECT income_date FROM income WHERE id = ? AND user_id = ?');
            $stmt->execute([$incomeId, $userId]);
            $inc = $stmt->fetch();

            if ($inc) {
                $stmt = $db->prepare('DELETE FROM income WHERE id = ? AND user_id = ?');
                $stmt->execute([$incomeId, $userId]);

                $incMonth = (int)date('n', strtotime($inc['income_date']));
                $incYear = (int)date('Y', strtotime($inc['income_date']));
                generateMonthlyFinancialRecord($userId, $incYear, $incMonth);

                $successMsg = 'Income entry deleted.';
            }
        }
    }
}

$monthly = getMonthlyFinancialRecord($userId, $year, $month);
$salary = (float)$settings['salary'];
$workingDays = getWorkingDays($year, $month, $settings);
$dailyRate = $workingDays > 0 ? ($salary / $workingDays) : 0;

$range = getMonthDateRange($year, $month);

// Aggregate total & count in single indexed query
$stmt = $db->prepare(
    'SELECT COUNT(*) AS cnt, COALESCE(SUM(amount), 0) AS total
     FROM income WHERE user_id = ? AND income_date >= ? AND income_date < ?'
);
$stmt->execute([$userId, $range['start'], $range['end']]);
$agg = $stmt->fetch();
$totalRecords = (int)($agg['cnt'] ?? 0);
$additionalIncomeTotal = (float)($agg['total'] ?? 0);
$totalIncome = $salary + $additionalIncomeTotal;

$totalPages = max(1, (int)ceil($totalRecords / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

$stmt = $db->prepare(
    'SELECT id, income_type, amount, income_date, description
     FROM income WHERE user_id = ? AND income_date >= ? AND income_date < ?
     ORDER BY income_date DESC, created_at DESC LIMIT ? OFFSET ?'
);
$stmt->bindValue(1, $userId, PDO::PARAM_INT);
$stmt->bindValue(2, $range['start']);
$stmt->bindValue(3, $range['end']);
$stmt->bindValue(4, $perPage, PDO::PARAM_INT);
$stmt->bindValue(5, $offset, PDO::PARAM_INT);
$stmt->execute();
$incomes = $stmt->fetchAll();

include __DIR__ . '/../includes/header.php';
?>

<!-- ─── PAGE HEADER ─── -->
<div class="page-header-actions">
    <div>
        <h2 class="page-heading">Income Manager</h2>
        <p class="page-lead">Salary schedule and additional income streams</p>
    </div>
    <div class="action-group">
        <a href="settings.php" class="btn-secondary-custom">
            <i class="fas fa-cog" aria-hidden="true"></i> Salary Settings
        </a>
        <button type="button" class="btn-primary-custom" onclick="openAddIncomeModal()">
            <i class="fas fa-plus" aria-hidden="true"></i> Add Extra Income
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

<!-- ─── OVERVIEW STATS ─── -->
<section class="kpi-grid-4" aria-label="Income summary">
    <div class="stat-card stat-income">
        <div class="stat-card-top">
            <span class="stat-label">Monthly Salary</span>
            <div class="stat-icon" aria-hidden="true"><i class="fas fa-wallet"></i></div>
        </div>
        <div class="stat-content">
            <div class="stat-value"><?= formatINR($salary) ?></div>
            <div class="stat-meta">Credited on day <?= (int)$settings['salary_date'] ?></div>
        </div>
    </div>

    <div class="stat-card stat-balance">
        <div class="stat-card-top">
            <span class="stat-label">Extra Income</span>
            <div class="stat-icon" aria-hidden="true"><i class="fas fa-hand-holding-usd"></i></div>
        </div>
        <div class="stat-content">
            <div class="stat-value"><?= formatINR($additionalIncomeTotal) ?></div>
            <div class="stat-meta"><?= $totalRecords ?> entry(ies) in <?= getMonthName($month) ?></div>
        </div>
    </div>

    <div class="stat-card stat-savings">
        <div class="stat-card-top">
            <span class="stat-label">Gross Income</span>
            <div class="stat-icon" aria-hidden="true"><i class="fas fa-money-check-alt"></i></div>
        </div>
        <div class="stat-content">
            <div class="stat-value"><?= formatINR($totalIncome) ?></div>
            <div class="stat-meta">Salary + additional income</div>
        </div>
    </div>

    <div class="stat-card stat-friends">
        <div class="stat-card-top">
            <span class="stat-label">Daily Earn Rate</span>
            <div class="stat-icon" aria-hidden="true"><i class="fas fa-calendar-check"></i></div>
        </div>
        <div class="stat-content">
            <div class="stat-value"><?= formatINR($dailyRate) ?></div>
            <div class="stat-meta">Across <?= $workingDays ?> working days</div>
        </div>
    </div>
</section>

<!-- ─── FILTER ROW ─── -->
<div class="filter-bar">
    <form method="GET" action="" class="filter-form">
        <label for="incomeFilterMonth" class="sr-only">Month</label>
        <select id="incomeFilterMonth" name="month" class="filter-select">
            <?php for ($m = 1; $m <= 12; $m++): ?>
            <option value="<?= $m ?>" <?= $month == $m ? 'selected' : '' ?>><?= getMonthName($m) ?></option>
            <?php endfor; ?>
        </select>

        <label for="incomeFilterYear" class="sr-only">Year</label>
        <select id="incomeFilterYear" name="year" class="filter-select">
            <?php for ($y = (int)date('Y') - 2; $y <= (int)date('Y') + 1; $y++): ?>
            <option value="<?= $y ?>" <?= $year == $y ? 'selected' : '' ?>><?= $y ?></option>
            <?php endfor; ?>
        </select>

        <button type="submit" class="btn-primary-custom btn-sm-custom">
            <i class="fas fa-filter" aria-hidden="true"></i> Switch Period
        </button>
    </form>

    <div class="filter-meta">
        Viewing <strong><?= getMonthName($month) ?> <?= $year ?></strong>
    </div>
</div>

<!-- ─── SALARY DETAILS CARD ─── -->
<div class="breakdown-card">
    <div class="chart-header">
        <div>
            <h3><i class="fas fa-briefcase text-info" aria-hidden="true"></i> Primary Employment Income</h3>
            <p>Recurring monthly salary configuration</p>
        </div>
        <div class="action-group">
            <span class="badge-custom status-completed">Active</span>
            <button type="button" class="btn-secondary-custom btn-sm-custom" onclick="openEditSalaryModal(<?= (float)$salary ?>, <?= (int)$settings['salary_date'] ?>)">
                <i class="fas fa-edit" aria-hidden="true"></i> Edit Salary
            </button>
        </div>
    </div>
    <div class="breakdown-body">
        <div class="breakdown-row">
            <span class="bk-label"><i class="fas fa-building text-info" aria-hidden="true"></i> Base Monthly Take-Home</span>
            <span class="bk-value text-success"><?= formatINR($salary) ?></span>
        </div>
        <div class="breakdown-row">
            <span class="bk-label"><i class="fas fa-calendar-alt text-warning" aria-hidden="true"></i> Expected Credit Day</span>
            <span class="bk-value">Day <?= (int)$settings['salary_date'] ?> of each month</span>
        </div>
        <div class="breakdown-row">
            <span class="bk-label"><i class="fas fa-business-time text-primary-accent" aria-hidden="true"></i> Working Days</span>
            <span class="bk-value"><?= $workingDays ?> days (excludes Sundays &amp; 2nd/4th Sat)</span>
        </div>
        <div class="breakdown-row">
            <span class="bk-label"><i class="fas fa-calculator text-info" aria-hidden="true"></i> Daily Pay Rate</span>
            <span class="bk-value"><?= formatINR($dailyRate) ?> / working day</span>
        </div>
    </div>
</div>

<!-- ─── EXTRA INCOME LOG ─── -->
<div class="table-card">
    <div class="card-header-bar card-header-bordered">
        <h3 class="section-heading">
            <i class="fas fa-coins text-success" aria-hidden="true"></i> Additional Income — <?= getMonthName($month) ?> <?= $year ?>
        </h3>
    </div>
    <div class="table-responsive-wrap">
        <table class="custom-table">
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Type</th>
                    <th>Description</th>
                    <th class="text-right">Amount</th>
                    <th class="text-right">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($incomes)): ?>
                <tr>
                    <td colspan="5">
                        <div class="empty-state">
                            <i class="fas fa-wallet" aria-hidden="true"></i>
                            <p>No additional income logged for <?= getMonthName($month) ?> <?= $year ?>.</p>
                        </div>
                    </td>
                </tr>
                <?php else: foreach ($incomes as $inc): ?>
                <tr>
                    <td class="tabular-nums" style="white-space: nowrap; font-weight: 500;"><?= date('d M Y', strtotime($inc['income_date'])) ?></td>
                    <td>
                        <span class="badge-custom status-active" style="text-transform: capitalize;">
                            <?= e($inc['income_type']) ?>
                        </span>
                    </td>
                    <td class="text-muted"><?= e($inc['description'] ?: '—') ?></td>
                    <td class="text-right tabular-nums text-success" style="font-weight: 700; white-space: nowrap;">
                        +<?= formatINR((float)$inc['amount']) ?>
                    </td>
                    <td class="text-right">
                        <div class="table-actions justify-end">
                            <button type="button" class="btn-table-action edit" title="Edit income" aria-label="Edit income entry"
                                    onclick='openEditIncomeModal(<?= htmlspecialchars(json_encode($inc), ENT_QUOTES, "UTF-8") ?>)'>
                                <i class="fas fa-edit" aria-hidden="true"></i>
                            </button>
                            <form method="POST" action="" style="display: inline;" onsubmit="return confirm('Delete this income entry?');">
                                <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                                <input type="hidden" name="action" value="delete_income">
                                <input type="hidden" name="income_id" value="<?= (int)$inc['id'] ?>">
                                <button type="submit" class="btn-table-action delete" title="Delete income" aria-label="Delete income entry">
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
        <span>Page <?= $page ?> of <?= $totalPages ?> (<?= $totalRecords ?> total)</span>
        <div class="pagination-links">
            <a href="?month=<?= $month ?>&amp;year=<?= $year ?>&amp;page=<?= max(1, $page - 1) ?>" class="page-btn <?= $page <= 1 ? 'disabled' : '' ?>">Prev</a>
            <a href="?month=<?= $month ?>&amp;year=<?= $year ?>&amp;page=<?= min($totalPages, $page + 1) ?>" class="page-btn <?= $page >= $totalPages ? 'disabled' : '' ?>">Next</a>
        </div>
    </div>
    <?php endif; ?>
</div>

<script>
function openAddIncomeModal() {
    const html = `
        <form method="POST" action="">
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="action" value="add_income">

            <div class="form-group-custom">
                <label for="addIncType">Income Source / Type <span class="required-mark">*</span></label>
                <select id="addIncType" name="income_type" required>
                    <option value="freelance">Freelance Work</option>
                    <option value="bonus">Bonus / Incentive</option>
                    <option value="interest">Interest / Dividends</option>
                    <option value="refund">Refund / Cashback</option>
                    <option value="gift">Gift</option>
                    <option value="other">Other Income</option>
                </select>
            </div>

            <div class="form-grid-2">
                <div class="form-group-custom">
                    <label for="addIncAmt">Amount (₹) <span class="required-mark">*</span></label>
                    <div class="input-icon-wrap">
                        <i class="fas fa-rupee-sign" aria-hidden="true"></i>
                        <input id="addIncAmt" type="number" step="0.01" min="0.01" name="amount" placeholder="0.00" required>
                    </div>
                </div>
                <div class="form-group-custom">
                    <label for="addIncDate">Date Received <span class="required-mark">*</span></label>
                    <input id="addIncDate" type="date" name="income_date" value="<?= date('Y-m-d') ?>" required>
                </div>
            </div>

            <div class="form-group-custom">
                <label for="addIncDesc">Description / Notes</label>
                <textarea id="addIncDesc" name="description" rows="2" placeholder="e.g. Client project, festival bonus"></textarea>
            </div>

            <button type="submit" class="btn-primary-custom btn-full">
                <i class="fas fa-plus" aria-hidden="true"></i> Save Income
            </button>
        </form>
    `;
    window.openModal('Add Additional Income', html);
}

function openEditIncomeModal(inc) {
    if (!inc) return;
    const types = ['freelance', 'bonus', 'interest', 'refund', 'gift', 'other'];
    const typeOptions = types.map(t => `<option value="${t}" ${inc.income_type === t ? 'selected' : ''}>${t.charAt(0).toUpperCase() + t.slice(1)}</option>`).join('');

    const html = `
        <form method="POST" action="">
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="action" value="edit_income">
            <input type="hidden" name="income_id" value="${parseInt(inc.id, 10) || 0}">

            <div class="form-group-custom">
                <label for="editIncType">Income Source / Type <span class="required-mark">*</span></label>
                <select id="editIncType" name="income_type" required>${typeOptions}</select>
            </div>

            <div class="form-grid-2">
                <div class="form-group-custom">
                    <label for="editIncAmt">Amount (₹) <span class="required-mark">*</span></label>
                    <div class="input-icon-wrap">
                        <i class="fas fa-rupee-sign" aria-hidden="true"></i>
                        <input id="editIncAmt" type="number" step="0.01" min="0.01" name="amount" value="${escapeHtml(inc.amount)}" required>
                    </div>
                </div>
                <div class="form-group-custom">
                    <label for="editIncDate">Date Received <span class="required-mark">*</span></label>
                    <input id="editIncDate" type="date" name="income_date" value="${escapeHtml(inc.income_date)}" required>
                </div>
            </div>

            <div class="form-group-custom">
                <label for="editIncDesc">Description / Notes</label>
                <textarea id="editIncDesc" name="description" rows="2">${escapeHtml(inc.description || '')}</textarea>
            </div>

            <button type="submit" class="btn-primary-custom btn-full">
                <i class="fas fa-save" aria-hidden="true"></i> Update Income
            </button>
        </form>
    `;
    window.openModal('Edit Income Entry', html);
}

function openEditSalaryModal(currentSalary, currentSalaryDate) {
    const html = `
        <form method="POST" action="">
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="action" value="edit_salary">

            <div class="form-group-custom">
                <label for="editSalAmt">Base Monthly Take-Home Salary (₹) <span class="required-mark">*</span></label>
                <div class="input-icon-wrap">
                    <i class="fas fa-rupee-sign" aria-hidden="true"></i>
                    <input id="editSalAmt" type="number" step="0.01" min="1" name="salary" value="${parseFloat(currentSalary) || 0}" required>
                </div>
            </div>

            <div class="form-group-custom">
                <label for="editSalDay">Expected Credit Day (1 - 31) <span class="required-mark">*</span></label>
                <input id="editSalDay" type="number" min="1" max="31" name="salary_date" value="${parseInt(currentSalaryDate, 10) || 1}" required>
            </div>

            <button type="submit" class="btn-primary-custom btn-full">
                <i class="fas fa-save" aria-hidden="true"></i> Save Salary Settings
            </button>
        </form>
    `;
    window.openModal('Edit Primary Salary', html);
}
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
