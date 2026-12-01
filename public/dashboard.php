<?php
/**
 * DASHBOARD — Main Financial Overview
 */
define('PAGE_TITLE', 'Dashboard');
define('PAGE_ID', 'dashboard');

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/finance.php';

startSecureSession();
requireAuth();

$userId = getCurrentUserId();
$settings = getUserSettings($userId);
$db = getDB();

$currentYear = (int)date('Y');
$currentMonth = (int)date('n');

$view = $_GET['view'] ?? (isset($_GET['year']) && !isset($_GET['month']) ? 'year' : 'month');
$isYearView = ($view === 'year');
$year = max(2000, min(2100, (int)($_GET['year'] ?? $currentYear)));
$month = max(1, min(12, (int)($_GET['month'] ?? $currentMonth)));

if ($isYearView) {
    $maxM = ($year === $currentYear) ? $currentMonth : ($year < $currentYear ? 12 : 0);
    $allYearPeriods = [];
    for ($m = 1; $m <= 12; $m++) {
        $allYearPeriods[] = ['year' => $year, 'month' => $m];
    }

    // Single batch read of all 12 months; only generate missing historical/current months if needed
    $yearRecords = getMonthlyFinancialsBatch($userId, $allYearPeriods, false);
    $missingPeriods = [];
    for ($m = 1; $m <= $maxM; $m++) {
        $k = $year . '-' . $m;
        if (empty($yearRecords[$k]['is_generated'])) {
            $missingPeriods[] = ['year' => $year, 'month' => $m];
        }
    }
    if (!empty($missingPeriods)) {
        $generated = getMonthlyFinancialsBatch($userId, $missingPeriods, true);
        foreach ($generated as $k => $rec) {
            $yearRecords[$k] = $rec;
        }
    }

    $displayMonthly = [
        'salary' => 0.0, 'additional_income' => 0.0, 'total_income' => 0.0,
        'travel_expense' => 0.0, 'recharge_expense' => 0.0, 'recurring_expense' => 0.0,
        'personal_expense' => 0.0, 'friend_money' => 0.0, 'emi_total' => 0.0,
        'total_expenses' => 0.0, 'savings' => 0.0, 'savings_rate' => 0.0, 'working_days' => 0
    ];
    $chartData = [];
    foreach ($yearRecords as $rec) {
        $displayMonthly['salary'] += $rec['salary'];
        $displayMonthly['additional_income'] += $rec['additional_income'];
        $displayMonthly['total_income'] += $rec['total_income'];
        $displayMonthly['travel_expense'] += $rec['travel_expense'];
        $displayMonthly['recharge_expense'] += $rec['recharge_expense'];
        $displayMonthly['recurring_expense'] += $rec['recurring_expense'];
        $displayMonthly['personal_expense'] += $rec['personal_expense'];
        $displayMonthly['friend_money'] += $rec['friend_money'];
        $displayMonthly['emi_total'] += $rec['emi_total'];
        $displayMonthly['total_expenses'] += $rec['total_expenses'];
        $displayMonthly['savings'] += $rec['savings'];
        $displayMonthly['working_days'] += $rec['working_days'];

        $chartData[] = [
            'label' => getShortMonthName($rec['month']),
            'income' => $rec['total_income'],
            'expenses' => $rec['total_expenses'],
            'savings' => $rec['savings']
        ];
    }
    $displayMonthly['savings_rate'] = $displayMonthly['total_income'] > 0
        ? round(($displayMonthly['savings'] / $displayMonthly['total_income']) * 100, 1)
        : 0;
    $monthly = $displayMonthly;

    $yrRange = getYearDateRange($year);
    $stmt = $db->prepare(
        'SELECT category, SUM(amount) AS total FROM expenses
         WHERE user_id = ? AND expense_date >= ? AND expense_date < ?
         GROUP BY category ORDER BY total DESC'
    );
    $stmt->execute([$userId, $yrRange['start'], $yrRange['end']]);
    $expenseCategories = $stmt->fetchAll();
} else {
    $chartPeriods = [];
    for ($i = 5; $i >= 0; $i--) {
        $cm = $month - $i;
        $cy = $year;
        while ($cm < 1) {
            $cm += 12;
            $cy--;
        }
        $chartPeriods[] = ['year' => $cy, 'month' => $cm];
    }
    $chartRecords = getMonthlyFinancialsBatch($userId, $chartPeriods, true);
    $monthly = getMonthlyFinancialRecord($userId, $year, $month);
    $displayMonthly = $monthly;
    $chartData = [];
    foreach ($chartPeriods as $p) {
        $mf = $chartRecords[$p['year'] . '-' . $p['month']];
        $chartData[] = [
            'label' => getShortMonthName($p['month']) . ' ' . $p['year'],
            'income' => $mf['total_income'],
            'expenses' => $mf['total_expenses'],
            'savings' => $mf['savings']
        ];
    }

    $mRange = getMonthDateRange($year, $month);
    $stmt = $db->prepare(
        'SELECT category, SUM(amount) AS total FROM expenses
         WHERE user_id = ? AND expense_date >= ? AND expense_date < ?
         GROUP BY category ORDER BY total DESC'
    );
    $stmt->execute([$userId, $mRange['start'], $mRange['end']]);
    $expenseCategories = $stmt->fetchAll();
}

// Reuse cached summaries across widgets, health, and alerts
$friendSummary = getFriendMoneySummary($userId);
$goalProjections = getGoalProjections($userId);
$activeLoans = getActiveLoans($userId);

$currentMonthRecord = (!$isYearView && $year === $currentYear && $month === $currentMonth)
    ? $displayMonthly
    : null;
$health = calculateFinancialHealth($userId, $currentMonthRecord, $friendSummary);
$alerts = generateAlerts($userId);

$stmt = $db->prepare(
    'SELECT id, title, amount, expense_date, category FROM expenses
     WHERE user_id = ? ORDER BY expense_date DESC, created_at DESC LIMIT 5'
);
$stmt->execute([$userId]);
$recentExpenses = $stmt->fetchAll();

// Include computed fixed categories in donut chart
$expenseCatChart = $expenseCategories;
if ($displayMonthly['travel_expense'] > 0) {
    array_unshift($expenseCatChart, ['category' => 'Travel', 'total' => $displayMonthly['travel_expense']]);
}
if ($displayMonthly['recharge_expense'] > 0) {
    $expenseCatChart[] = ['category' => 'Recharge', 'total' => $displayMonthly['recharge_expense']];
}
if ($displayMonthly['emi_total'] > 0) {
    $expenseCatChart[] = ['category' => 'EMI', 'total' => $displayMonthly['emi_total']];
}

// Recharge & cash summary
$nextRecharge = $settings['next_recharge_date'] ? new DateTime($settings['next_recharge_date']) : null;
$rechargeDaysLeft = $nextRecharge ? max(0, (int)(new DateTime())->diff($nextRecharge)->format('%r%a')) : 0;
$rechargeMonthlyEquiv = getRechargeMonthlyEquivalent(
    (float)$settings['recharge_amount'],
    (int)$settings['recharge_interval_days']
);
$totalAvailable = (float)$settings['current_cash'] + (float)$settings['bank_balance'] + (float)$settings['upi_balance'];

$savingsRateVal = (float)$displayMonthly['savings_rate'];
$savingsRateStatus = $savingsRateVal >= 30 ? 'Healthy pace' : ($savingsRateVal >= 15 ? 'Moderate pace' : 'Needs attention');

include __DIR__ . '/../includes/header.php';
?>

<!-- ─── PERIOD HEADER & FILTERS ─── -->
<div class="period-selector" id="periodSelector">
    <div class="period-tabs" role="tablist" aria-label="View granularity">
        <a href="?view=month&amp;year=<?= $currentYear ?>&amp;month=<?= $currentMonth ?>"
           class="period-tab <?= !$isYearView ? 'active' : '' ?>">
            Monthly View
        </a>
        <a href="?view=year&amp;year=<?= $year ?>"
           class="period-tab <?= $isYearView ? 'active' : '' ?>">
            Yearly View
        </a>
    </div>

    <div class="period-controls">
        <?php if ($isYearView): ?>
        <a href="?view=year&amp;year=<?= $year - 1 ?>" class="btn-icon" aria-label="Previous year" title="Previous year">
            <i class="fas fa-chevron-left" aria-hidden="true"></i>
        </a>
        <span class="period-current">Year <?= $year ?></span>
        <a href="?view=year&amp;year=<?= $year + 1 ?>" class="btn-icon" aria-label="Next year" title="Next year">
            <i class="fas fa-chevron-right" aria-hidden="true"></i>
        </a>
        <?php else: ?>
        <a href="?view=month&amp;year=<?= $month == 1 ? $year - 1 : $year ?>&amp;month=<?= $month == 1 ? 12 : $month - 1 ?>"
           class="btn-icon" aria-label="Previous month" title="Previous month">
            <i class="fas fa-chevron-left" aria-hidden="true"></i>
        </a>
        <span class="period-current"><?= getMonthName($month) ?> <?= $year ?></span>
        <a href="?view=month&amp;year=<?= $month == 12 ? $year + 1 : $year ?>&amp;month=<?= $month == 12 ? 1 : $month + 1 ?>"
           class="btn-icon" aria-label="Next month" title="Next month">
            <i class="fas fa-chevron-right" aria-hidden="true"></i>
        </a>
        <?php endif; ?>
    </div>
</div>

<!-- ─── ALERTS ─── -->
<?php if (!empty($alerts)): ?>
<section class="alerts-strip" id="alertsStrip" aria-label="Financial notifications">
    <?php foreach (array_slice($alerts, 0, 3) as $alert): ?>
    <div class="alert-item alert-<?= e($alert['type']) ?>">
        <i class="fas <?= e($alert['icon']) ?>" aria-hidden="true"></i>
        <span><?= e($alert['message']) ?></span>
        <?php if (!empty($alert['action'])): ?>
        <a href="<?= e($alert['action']) ?>" class="alert-action">View</a>
        <?php endif; ?>
    </div>
    <?php endforeach; ?>
</section>
<?php endif; ?>

<!-- ─── PRIMARY FINANCIAL SUMMARY CARDS ─── -->
<section class="kpi-grid-4" id="overviewGrid" aria-label="Primary financial metrics">
    <div class="stat-card stat-income">
        <div class="stat-card-top">
            <span class="stat-label"><?= $isYearView ? 'Total Annual Income' : 'Total Income' ?></span>
            <div class="stat-icon" aria-hidden="true"><i class="fas fa-wallet"></i></div>
        </div>
        <div class="stat-content">
            <div class="stat-value"><?= formatINR($displayMonthly['total_income']) ?></div>
            <div class="stat-meta">
                Salary <?= formatINR($displayMonthly['salary']) ?>
                <?php if ($displayMonthly['additional_income'] > 0): ?>
                + <?= formatINR($displayMonthly['additional_income']) ?> extra
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="stat-card stat-expense">
        <div class="stat-card-top">
            <span class="stat-label"><?= $isYearView ? 'Annual Expenses' : 'Total Expenses' ?></span>
            <div class="stat-icon" aria-hidden="true"><i class="fas fa-receipt"></i></div>
        </div>
        <div class="stat-content">
            <div class="stat-value"><?= formatINR($displayMonthly['total_expenses']) ?></div>
            <div class="stat-meta">
                <?= round(calcPercentage($displayMonthly['total_expenses'], $displayMonthly['total_income'])) ?>% of income · <?= $displayMonthly['working_days'] ?> work days
            </div>
        </div>
    </div>

    <div class="stat-card stat-savings">
        <div class="stat-card-top">
            <span class="stat-label"><?= $isYearView ? 'Annual Savings' : 'Total Savings' ?></span>
            <div class="stat-icon" aria-hidden="true"><i class="fas fa-piggy-bank"></i></div>
        </div>
        <div class="stat-content">
            <div class="stat-value <?= $displayMonthly['savings'] < 0 ? 'text-danger' : '' ?>">
                <?= formatINR($displayMonthly['savings']) ?>
            </div>
            <div class="stat-meta">Net surplus after all outflows</div>
        </div>
    </div>

    <div class="stat-card stat-balance">
        <div class="stat-card-top">
            <span class="stat-label">Savings Rate</span>
            <div class="stat-icon" aria-hidden="true"><i class="fas fa-percentage"></i></div>
        </div>
        <div class="stat-content">
            <div class="stat-value"><?= $displayMonthly['savings_rate'] ?>%</div>
            <div class="stat-meta"><?= e($savingsRateStatus) ?></div>
        </div>
    </div>
</section>

<!-- ─── SECONDARY SNAPSHOT CARDS ─── -->
<section class="kpi-grid-3" aria-label="Liquid balances and commitments">
    <div class="stat-card stat-balance">
        <div class="stat-card-top">
            <span class="stat-label">Liquid Balance</span>
            <div class="stat-icon" aria-hidden="true"><i class="fas fa-money-bill-wave"></i></div>
        </div>
        <div class="stat-content">
            <div class="stat-value stat-value-sm"><?= formatINR($totalAvailable) ?></div>
            <div class="stat-meta">Cash + Bank + UPI accounts</div>
        </div>
    </div>

    <div class="stat-card stat-friends">
        <div class="stat-card-top">
            <span class="stat-label">Friend Receivables</span>
            <div class="stat-icon" aria-hidden="true"><i class="fas fa-user-friends"></i></div>
        </div>
        <div class="stat-content">
            <div class="stat-value stat-value-sm"><?= formatINR($friendSummary['total_outstanding']) ?></div>
            <div class="stat-meta"><?= count($friendSummary['friends']) ?> tracked friend(s)</div>
        </div>
    </div>

    <div class="stat-card stat-emi">
        <div class="stat-card-top">
            <span class="stat-label"><?= $isYearView ? 'Annual EMI Total' : 'EMI Commitment' ?></span>
            <div class="stat-icon" aria-hidden="true"><i class="fas fa-credit-card"></i></div>
        </div>
        <div class="stat-content">
            <div class="stat-value stat-value-sm"><?= formatINR($displayMonthly['emi_total']) ?></div>
            <div class="stat-meta"><?= count($activeLoans) ?> active loan(s)</div>
        </div>
    </div>
</section>

<!-- ─── CHARTS ROW ─── -->
<section class="charts-grid" aria-label="Financial charts">
    <div class="chart-card">
        <div class="chart-header">
            <div>
                <h3><i class="fas fa-chart-area text-primary-accent" aria-hidden="true"></i> <?= $isYearView ? 'Annual Cash Flow (' . $year . ')' : '6-Month Cash Flow' ?></h3>
                <p>Income, expenses, and net savings trend</p>
            </div>
        </div>
        <div class="chart-body">
            <canvas id="cashFlowChart"></canvas>
        </div>
    </div>

    <div class="chart-card">
        <div class="chart-header">
            <div>
                <h3><i class="fas fa-chart-pie text-info" aria-hidden="true"></i> <?= $isYearView ? 'Annual Expense Breakdown' : 'Expense Breakdown' ?></h3>
                <p>Spending distribution by category</p>
            </div>
        </div>
        <div class="chart-body">
            <canvas id="expenseDonutChart"></canvas>
        </div>
    </div>
</section>

<!-- ─── FINANCIAL HEALTH + BREAKDOWN ─── -->
<section class="grid-2" aria-label="Health score and monthly breakdown">
    <div class="health-card">
        <div class="health-header">
            <h3><i class="fas fa-heartbeat text-danger" aria-hidden="true"></i> Financial Health</h3>
            <span class="health-score-badge" style="background: <?= e($health['status_color']) ?>18; color: <?= e($health['status_color']) ?>;">
                <?= e($health['status']) ?> (<?= (int)$health['score'] ?>/100)
            </span>
        </div>
        <div class="health-body">
            <div class="health-gauge">
                <div class="gauge-circle">
                    <svg viewBox="0 0 120 120" aria-hidden="true">
                        <circle class="gauge-track" cx="60" cy="60" r="52" fill="none" stroke-width="10"/>
                        <circle cx="60" cy="60" r="52" fill="none" stroke="<?= e($health['status_color']) ?>"
                                stroke-width="10" stroke-linecap="round"
                                stroke-dasharray="<?= 2 * M_PI * 52 ?>"
                                stroke-dashoffset="<?= 2 * M_PI * 52 * (1 - $health['score'] / 100) ?>"
                                transform="rotate(-90 60 60)"/>
                    </svg>
                    <div class="gauge-value"><?= (int)$health['score'] ?></div>
                    <div class="gauge-label">/ 100</div>
                </div>
            </div>
            <div class="health-factors">
                <?php foreach ($health['factors'] as $factor): ?>
                <div class="factor-row">
                    <div class="factor-info">
                        <span class="factor-label"><?= e($factor['label']) ?></span>
                        <span class="factor-value"><?= e($factor['value']) ?></span>
                    </div>
                    <div class="factor-bar">
                        <div class="factor-fill" style="width: <?= min(100, ($factor['score'] / $factor['max']) * 100) ?>%; background-color: <?= e($health['status_color']) ?>;"></div>
                    </div>
                    <span class="factor-score"><?= $factor['score'] ?>/<?= $factor['max'] ?></span>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>

    <div class="breakdown-card">
        <div class="chart-header">
            <div>
                <h3><i class="fas fa-list-alt text-primary-accent" aria-hidden="true"></i> <?= $isYearView ? 'Annual Breakdown — ' . $year : 'Monthly Breakdown — ' . getMonthName($month) . ' ' . $year ?></h3>
                <p>Itemized income and outflow summary</p>
            </div>
        </div>
        <div class="breakdown-body">
            <div class="breakdown-row">
                <span class="bk-label"><i class="fas fa-arrow-down text-success" aria-hidden="true"></i> <?= $isYearView ? 'Annual Salary' : 'Salary' ?></span>
                <span class="bk-value text-success"><?= formatINR($displayMonthly['salary']) ?></span>
            </div>
            <div class="breakdown-row">
                <span class="bk-label"><i class="fas fa-plus text-info" aria-hidden="true"></i> Additional Income</span>
                <span class="bk-value text-info"><?= formatINR($displayMonthly['additional_income']) ?></span>
            </div>
            <div class="breakdown-row">
                <span class="bk-label"><i class="fas fa-bus text-warning" aria-hidden="true"></i> Travel (<?= $displayMonthly['working_days'] ?> days<?= !$isYearView ? ' × ' . formatINR((float)$settings['daily_travel_cost']) : '' ?>)</span>
                <span class="bk-value text-danger">-<?= formatINR($displayMonthly['travel_expense']) ?></span>
            </div>
            <div class="breakdown-row">
                <span class="bk-label"><i class="fas fa-mobile-alt text-primary-accent" aria-hidden="true"></i> Mobile Recharge</span>
                <span class="bk-value text-danger">-<?= formatINR($displayMonthly['recharge_expense']) ?></span>
            </div>
            <div class="breakdown-row">
                <span class="bk-label"><i class="fas fa-redo text-info" aria-hidden="true"></i> Recurring Bills</span>
                <span class="bk-value text-danger">-<?= formatINR($displayMonthly['recurring_expense']) ?></span>
            </div>
            <div class="breakdown-row">
                <span class="bk-label"><i class="fas fa-shopping-bag text-danger" aria-hidden="true"></i> Personal Spending</span>
                <span class="bk-value text-danger">-<?= formatINR($displayMonthly['personal_expense']) ?></span>
            </div>
            <div class="breakdown-row">
                <span class="bk-label"><i class="fas fa-user-friends text-warning" aria-hidden="true"></i> Lent to Friends</span>
                <span class="bk-value text-danger">-<?= formatINR($displayMonthly['friend_money']) ?></span>
            </div>
            <div class="breakdown-row">
                <span class="bk-label"><i class="fas fa-credit-card text-danger" aria-hidden="true"></i> EMI Payments</span>
                <span class="bk-value text-danger">-<?= formatINR($displayMonthly['emi_total']) ?></span>
            </div>
            <div class="breakdown-row total">
                <span class="bk-label"><i class="fas fa-piggy-bank text-success" aria-hidden="true"></i> <?= $isYearView ? 'Estimated Annual Savings' : 'Estimated Net Savings' ?></span>
                <span class="bk-value <?= $displayMonthly['savings'] >= 0 ? 'text-success' : 'text-danger' ?>"><?= formatINR($displayMonthly['savings']) ?></span>
            </div>
        </div>
    </div>
</section>

<!-- ─── GOALS + FRIENDS + UPCOMING ─── -->
<section class="dashboard-grid-3" aria-label="Goals, friends, and upcoming items">
    <div class="widget-card">
        <div class="widget-header">
            <h3><i class="fas fa-bullseye text-primary-accent" aria-hidden="true"></i> Financial Goals</h3>
            <a href="goals.php" class="widget-link">View All <i class="fas fa-arrow-right" aria-hidden="true"></i></a>
        </div>
        <div class="widget-body">
            <?php if (empty($goalProjections)): ?>
            <div class="empty-state-mini">
                <i class="fas fa-bullseye" aria-hidden="true"></i>
                <p>No active goals yet</p>
            </div>
            <?php else: foreach (array_slice($goalProjections, 0, 3) as $goal): ?>
            <div class="goal-mini-card">
                <div class="goal-mini-header">
                    <div class="goal-mini-icon" style="background: <?= e($goal['color']) ?>18; color: <?= e($goal['color']) ?>;">
                        <i class="fas <?= e($goal['icon']) ?>" aria-hidden="true"></i>
                    </div>
                    <div class="goal-mini-info">
                        <div class="goal-mini-name"><?= e($goal['name']) ?></div>
                        <div class="goal-mini-amounts tabular-nums">
                            <?= formatINR($goal['saved_amount']) ?> / <?= formatINR($goal['target_amount']) ?>
                        </div>
                    </div>
                    <div class="goal-mini-pct"><?= $goal['percentage'] ?>%</div>
                </div>
                <div class="progress-bar-custom">
                    <div class="progress-fill" style="width: <?= min(100, $goal['percentage']) ?>%; background-color: <?= e($goal['color']) ?>;"></div>
                </div>
                <div class="goal-mini-footer">
                    <span>~<?= (int)$goal['months_required'] ?> mo left</span>
                    <span><?= e($goal['estimated_date']) ?></span>
                </div>
            </div>
            <?php endforeach; endif; ?>
        </div>
    </div>

    <div class="widget-card">
        <div class="widget-header">
            <h3><i class="fas fa-user-friends text-warning" aria-hidden="true"></i> Friend Money</h3>
            <a href="friends.php" class="widget-link">Manage <i class="fas fa-arrow-right" aria-hidden="true"></i></a>
        </div>
        <div class="widget-body">
            <?php
            $pendingFriends = array_filter($friendSummary['friends'], fn($f) => $f['remaining'] > 0);
            if (empty($pendingFriends)):
            ?>
            <div class="empty-state-mini">
                <i class="fas fa-handshake" aria-hidden="true"></i>
                <p>No pending friend balances</p>
            </div>
            <?php else: foreach (array_slice($pendingFriends, 0, 4) as $friend): ?>
            <div class="friend-mini-row">
                <div class="friend-avatar" aria-hidden="true"><?= e(strtoupper(substr($friend['name'], 0, 1))) ?></div>
                <div class="friend-info">
                    <div class="friend-name"><?= e($friend['name']) ?></div>
                    <span class="friend-status-badge status-<?= e($friend['status']) ?>">
                        <?= ucfirst(e($friend['status'])) ?>
                    </span>
                </div>
                <div class="friend-amount"><?= formatINR($friend['remaining']) ?></div>
            </div>
            <?php endforeach; endif; ?>
            <div class="friend-total-row">
                <span>Total Outstanding</span>
                <span class="text-warning tabular-nums"><?= formatINR($friendSummary['total_outstanding']) ?></span>
            </div>
        </div>
    </div>

    <div class="widget-card">
        <div class="widget-header">
            <h3><i class="fas fa-clock text-info" aria-hidden="true"></i> Upcoming &amp; Recent</h3>
        </div>
        <div class="widget-body">
            <div class="upcoming-item">
                <div class="upcoming-icon bg-green" aria-hidden="true"><i class="fas fa-mobile-alt"></i></div>
                <div class="upcoming-info">
                    <div class="upcoming-title">Mobile Recharge</div>
                    <div class="upcoming-detail">
                        <?= formatINR((float)$settings['recharge_amount']) ?> · <?= $rechargeDaysLeft ?> day(s) left
                    </div>
                    <div class="upcoming-meta">Monthly equiv: <?= formatINR($rechargeMonthlyEquiv) ?>/mo</div>
                </div>
            </div>

            <div class="upcoming-item">
                <div class="upcoming-icon bg-blue" aria-hidden="true"><i class="fas fa-wallet"></i></div>
                <div class="upcoming-info">
                    <div class="upcoming-title">Next Salary</div>
                    <div class="upcoming-detail">
                        <?= formatINR((float)$settings['salary']) ?> on <?= (int)$settings['salary_date'] ?> <?= getMonthName($month == 12 ? 1 : $month + 1) ?>
                    </div>
                </div>
            </div>

            <?php foreach (array_slice($activeLoans, 0, 2) as $loan): ?>
            <div class="upcoming-item">
                <div class="upcoming-icon bg-red" aria-hidden="true"><i class="fas fa-credit-card"></i></div>
                <div class="upcoming-info">
                    <div class="upcoming-title"><?= e($loan['loan_name']) ?></div>
                    <div class="upcoming-detail">EMI: <?= formatINR((float)$loan['emi_amount']) ?>/month</div>
                </div>
            </div>
            <?php endforeach; ?>

            <div class="upcoming-divider">Recent Expenses</div>
            <?php if (empty($recentExpenses)): ?>
            <div class="empty-state-mini" style="padding: 12px 0;">
                <p>No recent expenses logged</p>
            </div>
            <?php else: foreach (array_slice($recentExpenses, 0, 3) as $exp): ?>
            <div class="upcoming-item">
                <div class="upcoming-icon bg-gray" aria-hidden="true"><i class="fas fa-receipt"></i></div>
                <div class="upcoming-info">
                    <div class="upcoming-title"><?= e($exp['title']) ?></div>
                    <div class="upcoming-detail"><?= date('d M', strtotime($exp['expense_date'])) ?> · <?= e($exp['category']) ?></div>
                </div>
                <div class="upcoming-amount">-<?= formatINR((float)$exp['amount']) ?></div>
            </div>
            <?php endforeach; endif; ?>
        </div>
    </div>
</section>

<script>
window.DASHBOARD_DATA = {
    chartData: <?= json_encode($chartData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
    expenseCategories: <?= json_encode($expenseCatChart, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>
};
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
