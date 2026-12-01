<?php
/**
 * REPORTS — Financial Statements & CSV / Print Export
 */
define('PAGE_TITLE', 'Reports');
define('PAGE_ID', 'reports');

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/finance.php';

startSecureSession();
requireAuth();

$userId = getCurrentUserId();
$db = getDB();

$year = max(2000, min(2100, (int)($_GET['year'] ?? date('Y'))));
$month = max(1, min(12, (int)($_GET['month'] ?? date('n'))));
$range = getMonthDateRange($year, $month);

// Handle CSV Export with index-friendly range & formula-injection safety
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    $stmt = $db->prepare(
        'SELECT expense_date, title, category, payment_method, amount, notes
         FROM expenses
         WHERE user_id = ? AND expense_date >= ? AND expense_date < ?
         ORDER BY expense_date ASC'
    );
    $stmt->execute([$userId, $range['start'], $range['end']]);
    $exportRows = $stmt->fetchAll();

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=MyFinance_Expenses_' . $year . '_' . sprintf('%02d', $month) . '.csv');

    $output = fopen('php://output', 'w');
    fputcsv($output, ['Date', 'Title', 'Category', 'Payment Method', 'Amount (INR)', 'Notes']);

    foreach ($exportRows as $row) {
        fputcsv($output, [
            $row['expense_date'],
            sanitizeCsvCell($row['title']),
            sanitizeCsvCell($row['category']),
            strtoupper((string)$row['payment_method']),
            $row['amount'],
            sanitizeCsvCell($row['notes'])
        ]);
    }
    fclose($output);
    exit;
}

$monthly = getMonthlyFinancialRecord($userId, $year, $month);
$settings = getUserSettings($userId);

$stmt = $db->prepare(
    'SELECT category, SUM(amount) AS total FROM expenses
     WHERE user_id = ? AND expense_date >= ? AND expense_date < ?
     GROUP BY category ORDER BY total DESC'
);
$stmt->execute([$userId, $range['start'], $range['end']]);
$categoryExpenses = $stmt->fetchAll();

include __DIR__ . '/../includes/header.php';
?>

<!-- ─── PAGE HEADER & ACTIONS ─── -->
<div class="page-header-actions">
    <div>
        <h2 class="page-heading">Monthly Financial Statement</h2>
        <p class="page-lead">Income, fixed obligations, variable spending, and exportable reports</p>
    </div>
    <div class="action-group no-print">
        <a href="?export=csv&amp;year=<?= $year ?>&amp;month=<?= $month ?>" class="btn-secondary-custom">
            <i class="fas fa-file-csv" aria-hidden="true"></i> Export CSV
        </a>
        <button type="button" class="btn-primary-custom" onclick="window.print()">
            <i class="fas fa-print" aria-hidden="true"></i> Print Statement
        </button>
    </div>
</div>

<!-- ─── PERIOD SELECTOR ─── -->
<div class="filter-bar no-print">
    <form method="GET" action="" class="filter-form">
        <label for="repMonth" class="sr-only">Month</label>
        <select id="repMonth" name="month" class="filter-select">
            <?php for ($m = 1; $m <= 12; $m++): ?>
            <option value="<?= $m ?>" <?= $month == $m ? 'selected' : '' ?>><?= getMonthName($m) ?></option>
            <?php endfor; ?>
        </select>

        <label for="repYear" class="sr-only">Year</label>
        <select id="repYear" name="year" class="filter-select">
            <?php for ($y = (int)date('Y') - 2; $y <= (int)date('Y') + 1; $y++): ?>
            <option value="<?= $y ?>" <?= $year == $y ? 'selected' : '' ?>><?= $y ?></option>
            <?php endfor; ?>
        </select>

        <button type="submit" class="btn-primary-custom btn-sm-custom">
            <i class="fas fa-search" aria-hidden="true"></i> Generate
        </button>
    </form>

    <div class="filter-meta">
        Statement for <strong><?= getMonthName($month) ?> <?= $year ?></strong>
    </div>
</div>

<!-- ─── PRINTABLE STATEMENT CARD ─── -->
<div class="table-card card-padded">
    <div style="display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 16px; border-bottom: 2px solid var(--border-color); padding-bottom: 18px; margin-bottom: 24px;">
        <div>
            <h2 style="font-size: 20px; font-weight: 700; margin: 0;"><?= APP_NAME ?> Financial Report</h2>
            <p class="text-muted" style="font-size: 13px; margin: 4px 0 0 0;">Generated on <?= date('d F Y') ?></p>
        </div>
        <div style="text-align: right;">
            <div class="text-primary-accent" style="font-size: 17px; font-weight: 700;"><?= getMonthName($month) ?> <?= $year ?></div>
            <div class="text-muted" style="font-size: 12.5px;"><?= (int)$monthly['working_days'] ?> working days recorded</div>
        </div>
    </div>

    <!-- 1. Income Section -->
    <section style="margin-bottom: 24px;" aria-label="Gross income">
        <h3 class="section-heading text-success" style="margin-bottom: 10px;">
            <i class="fas fa-plus-circle" aria-hidden="true"></i> 1. Gross Income
        </h3>
        <div class="table-responsive-wrap" style="border: 1px solid var(--border-color); border-radius: 8px;">
            <table class="custom-table">
                <tbody>
                    <tr>
                        <td>Primary Salary Take-Home</td>
                        <td class="text-right tabular-nums text-success" style="font-weight: 600;"><?= formatINR($monthly['salary']) ?></td>
                    </tr>
                    <tr>
                        <td>Additional Income (Freelance / Bonus / Refunds)</td>
                        <td class="text-right tabular-nums text-success" style="font-weight: 600;"><?= formatINR($monthly['additional_income']) ?></td>
                    </tr>
                    <tr style="background-color: var(--success-soft); font-weight: 700;">
                        <td>Total Income</td>
                        <td class="text-right tabular-nums text-success"><?= formatINR($monthly['total_income']) ?></td>
                    </tr>
                </tbody>
            </table>
        </div>
    </section>

    <!-- 2. Fixed Obligations -->
    <section style="margin-bottom: 24px;" aria-label="Fixed and recurring commitments">
        <h3 class="section-heading text-warning" style="margin-bottom: 10px;">
            <i class="fas fa-shield-alt" aria-hidden="true"></i> 2. Fixed &amp; Recurring Commitments
        </h3>
        <div class="table-responsive-wrap" style="border: 1px solid var(--border-color); border-radius: 8px;">
            <table class="custom-table">
                <tbody>
                    <tr>
                        <td>Workplace Commute (<?= (int)$monthly['working_days'] ?> days × <?= formatINR((float)$settings['daily_travel_cost']) ?>)</td>
                        <td class="text-right tabular-nums text-danger" style="font-weight: 600;">-<?= formatINR($monthly['travel_expense']) ?></td>
                    </tr>
                    <tr>
                        <td>Mobile Recharge Plan Allocation</td>
                        <td class="text-right tabular-nums text-danger" style="font-weight: 600;">-<?= formatINR($monthly['recharge_expense']) ?></td>
                    </tr>
                    <tr>
                        <td>Active Subscriptions &amp; Recurring Bills</td>
                        <td class="text-right tabular-nums text-danger" style="font-weight: 600;">-<?= formatINR($monthly['recurring_expense']) ?></td>
                    </tr>
                    <tr>
                        <td>Active Loan EMI Installments</td>
                        <td class="text-right tabular-nums text-danger" style="font-weight: 600;">-<?= formatINR($monthly['emi_total']) ?></td>
                    </tr>
                </tbody>
            </table>
        </div>
    </section>

    <!-- 3. Variable Discretionary Expenses -->
    <section style="margin-bottom: 24px;" aria-label="Variable expenses and friend loans">
        <h3 class="section-heading text-danger" style="margin-bottom: 10px;">
            <i class="fas fa-shopping-cart" aria-hidden="true"></i> 3. Variable Expenses &amp; Friend Loans
        </h3>
        <div class="table-responsive-wrap" style="border: 1px solid var(--border-color); border-radius: 8px;">
            <table class="custom-table">
                <tbody>
                    <?php if (empty($categoryExpenses)): ?>
                    <tr>
                        <td colspan="2" class="text-center text-muted">No categorized personal expenses recorded for this month.</td>
                    </tr>
                    <?php else: foreach ($categoryExpenses as $c): ?>
                    <tr>
                        <td><?= e($c['category']) ?></td>
                        <td class="text-right tabular-nums text-danger" style="font-weight: 600;">-<?= formatINR((float)$c['total']) ?></td>
                    </tr>
                    <?php endforeach; endif; ?>
                    <tr>
                        <td>Money Lent to Friends</td>
                        <td class="text-right tabular-nums text-danger" style="font-weight: 600;">-<?= formatINR($monthly['friend_money']) ?></td>
                    </tr>
                    <tr style="background-color: var(--danger-soft); font-weight: 700;">
                        <td>Total Outflow (Fixed + Variable)</td>
                        <td class="text-right tabular-nums text-danger">-<?= formatINR($monthly['total_expenses']) ?></td>
                    </tr>
                </tbody>
            </table>
        </div>
    </section>

    <!-- 4. Summary & Net Savings -->
    <div class="sub-surface-box" style="padding: 20px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 16px;">
        <div>
            <span class="text-muted" style="font-size: 12px; font-weight: 600; text-transform: uppercase; letter-spacing: 0.04em; display: block;">
                Net Monthly Savings
            </span>
            <div class="tabular-nums <?= $monthly['savings'] >= 0 ? 'text-success' : 'text-danger' ?>" style="font-size: 28px; font-weight: 700; line-height: 1.2;">
                <?= formatINR($monthly['savings']) ?>
            </div>
        </div>
        <div style="text-align: right;">
            <span class="text-muted" style="font-size: 12px; display: block;">Savings Rate</span>
            <div class="tabular-nums text-primary-accent" style="font-size: 22px; font-weight: 700;">
                <?= $monthly['savings_rate'] ?>%
            </div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
