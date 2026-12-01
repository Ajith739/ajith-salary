<?php
/**
 * ANALYTICS — Deep Financial Analytics & Category Insights
 */
define('PAGE_TITLE', 'Analytics');
define('PAGE_ID', 'analytics');

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/finance.php';

startSecureSession();
requireAuth();

$userId = getCurrentUserId();
$db = getDB();

$currentMonth = (int)date('n');
$currentYear = (int)date('Y');

$periods = [];
for ($i = 11; $i >= 0; $i--) {
    $m = $currentMonth - $i;
    $y = $currentYear;
    while ($m < 1) {
        $m += 12;
        $y--;
    }
    $periods[] = ['year' => $y, 'month' => $m];
}

// Single batch lookup + batch generation for missing months
$monthlyBatch = getMonthlyFinancialsBatch($userId, $periods, true);

$trendData = [];
$cumulativeSavingsData = [];
$runningSavings = 0.0;
$sumSavingsRate = 0.0;

foreach ($periods as $p) {
    $mf = $monthlyBatch[$p['year'] . '-' . $p['month']];
    $label = getShortMonthName($p['month']) . ' ' . substr((string)$p['year'], 2);
    $sav = (float)$mf['savings'];
    $runningSavings += $sav;
    $sumSavingsRate += (float)$mf['savings_rate'];

    $trendData[] = [
        'label' => $label,
        'income' => (float)$mf['total_income'],
        'expenses' => (float)$mf['total_expenses'],
        'savings' => $sav,
        'savings_rate' => (float)$mf['savings_rate']
    ];
    $cumulativeSavingsData[] = [
        'label' => $label,
        'monthly_savings' => $sav,
        'cumulative_savings' => $runningSavings
    ];
}

$latestCumulative = !empty($cumulativeSavingsData) ? end($cumulativeSavingsData)['cumulative_savings'] : 0.0;
$avgMonthlySavings = count($trendData) > 0 ? round($runningSavings / count($trendData), 2) : 0.0;
$avgSavingsRate = count($trendData) > 0 ? round($sumSavingsRate / count($trendData), 1) : 0.0;

// Category Breakdown
$stmt = $db->prepare(
    'SELECT category, SUM(amount) AS total FROM expenses
     WHERE user_id = ? GROUP BY category ORDER BY total DESC'
);
$stmt->execute([$userId]);
$categoryBreakdown = $stmt->fetchAll();

// Payment Method Breakdown
$stmt = $db->prepare(
    'SELECT payment_method, SUM(amount) AS total FROM expenses
     WHERE user_id = ? GROUP BY payment_method ORDER BY total DESC'
);
$stmt->execute([$userId]);
$paymentMethods = $stmt->fetchAll();

// Top 5 Largest Expenses
$stmt = $db->prepare(
    'SELECT id, expense_date, title, category, payment_method, amount, notes
     FROM expenses WHERE user_id = ? ORDER BY amount DESC LIMIT 5'
);
$stmt->execute([$userId]);
$largestExpenses = $stmt->fetchAll();

$totalAllTimeExpenses = array_sum(array_column($categoryBreakdown, 'total'));
$maxExpense = !empty($largestExpenses) ? (float)$largestExpenses[0]['amount'] : 0.0;

include __DIR__ . '/../includes/header.php';
?>

<!-- ─── PAGE HEADER ─── -->
<div class="page-header-actions">
    <div>
        <h2 class="page-heading">Financial Analytics &amp; Trends</h2>
        <p class="page-lead">12-month cash flow, cumulative savings, and spending patterns</p>
    </div>
</div>

<!-- ─── STATS CARDS ─── -->
<section class="kpi-grid-4" aria-label="Analytics highlights">
    <div class="stat-card stat-expense">
        <div class="stat-card-top">
            <span class="stat-label">All-Time Spending</span>
            <div class="stat-icon" aria-hidden="true"><i class="fas fa-receipt"></i></div>
        </div>
        <div class="stat-content">
            <div class="stat-value"><?= formatINR($totalAllTimeExpenses) ?></div>
            <div class="stat-meta">Recorded personal expenses</div>
        </div>
    </div>

    <div class="stat-card stat-savings">
        <div class="stat-card-top">
            <span class="stat-label">Avg Savings Rate</span>
            <div class="stat-icon" aria-hidden="true"><i class="fas fa-percentage"></i></div>
        </div>
        <div class="stat-content">
            <div class="stat-value"><?= $avgSavingsRate ?>%</div>
            <div class="stat-meta">Across last 12 months</div>
        </div>
    </div>

    <div class="stat-card stat-friends">
        <div class="stat-card-top">
            <span class="stat-label">Largest Expense</span>
            <div class="stat-icon" aria-hidden="true"><i class="fas fa-trophy"></i></div>
        </div>
        <div class="stat-content">
            <div class="stat-value"><?= formatINR($maxExpense) ?></div>
            <div class="stat-meta"><?= !empty($largestExpenses) ? e($largestExpenses[0]['title']) : 'None recorded' ?></div>
        </div>
    </div>

    <div class="stat-card stat-income">
        <div class="stat-card-top">
            <span class="stat-label">Top Category</span>
            <div class="stat-icon" aria-hidden="true"><i class="fas fa-tags"></i></div>
        </div>
        <div class="stat-content">
            <div class="stat-value stat-value-sm"><?= !empty($categoryBreakdown) ? e($categoryBreakdown[0]['category']) : 'None' ?></div>
            <div class="stat-meta"><?= !empty($categoryBreakdown) ? formatINR((float)$categoryBreakdown[0]['total']) : '₹0' ?> total</div>
        </div>
    </div>
</section>

<!-- ─── CUMULATIVE WEALTH ACCUMULATION GRAPH ─── -->
<div class="chart-card">
    <div class="chart-header">
        <div>
            <h3><i class="fas fa-layer-group text-success" aria-hidden="true"></i> Cumulative Savings Accumulation</h3>
            <p>Progressive running total of net savings over the past 12 months</p>
        </div>
        <div class="action-group">
            <div class="sub-surface-box" style="padding: 8px 14px; text-align: right;">
                <span class="text-muted" style="font-size: 11px; text-transform: uppercase; font-weight: 600; display: block;">Net Accumulated</span>
                <strong class="tabular-nums <?= $latestCumulative >= 0 ? 'text-success' : 'text-danger' ?>" style="font-size: 16px;">
                    <?= formatINR($latestCumulative) ?>
                </strong>
            </div>
            <div class="sub-surface-box d-none d-sm-block" style="padding: 8px 14px; text-align: right;">
                <span class="text-muted" style="font-size: 11px; text-transform: uppercase; font-weight: 600; display: block;">Avg / Month</span>
                <strong class="tabular-nums text-primary-accent" style="font-size: 16px;">
                    <?= formatINR($avgMonthlySavings) ?>
                </strong>
            </div>
        </div>
    </div>
    <div class="chart-body chart-body-lg">
        <canvas id="cumulativeSavingsChart"></canvas>
    </div>
</div>

<!-- ─── 12-MONTH TREND CHART ─── -->
<div class="chart-card">
    <div class="chart-header">
        <div>
            <h3><i class="fas fa-chart-area text-primary-accent" aria-hidden="true"></i> 12-Month Cash Flow Trajectory</h3>
            <p>Monthly comparison of income, total expenses, and savings</p>
        </div>
    </div>
    <div class="chart-body chart-body-lg">
        <canvas id="analyticsTrendChart"></canvas>
    </div>
</div>

<!-- ─── 2-COLUMN BREAKDOWN GRAPHS ─── -->
<section class="charts-grid-equal" aria-label="Category and payment channel breakdowns">
    <div class="chart-card">
        <div class="chart-header">
            <div>
                <h3><i class="fas fa-chart-pie text-info" aria-hidden="true"></i> Category Distribution</h3>
                <p>Share of personal spending by category</p>
            </div>
        </div>
        <div class="chart-body">
            <canvas id="analyticsCategoryChart"></canvas>
        </div>
    </div>

    <div class="chart-card">
        <div class="chart-header">
            <div>
                <h3><i class="fas fa-wallet text-warning" aria-hidden="true"></i> Payment Methods</h3>
                <p>Total outflow by payment channel</p>
            </div>
        </div>
        <div class="chart-body">
            <canvas id="paymentMethodsChart"></canvas>
        </div>
    </div>
</section>

<!-- ─── TOP 5 LARGEST EXPENSES ─── -->
<div class="table-card">
    <div class="card-header-bar card-header-bordered">
        <h3 class="section-heading">
            <i class="fas fa-fire text-danger" aria-hidden="true"></i> Top 5 Largest Recorded Expenses
        </h3>
    </div>
    <div class="table-responsive-wrap">
        <table class="custom-table">
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Expense Title</th>
                    <th>Category</th>
                    <th>Method</th>
                    <th class="text-right">Amount</th>
                    <th>Notes</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($largestExpenses)): ?>
                <tr>
                    <td colspan="6">
                        <div class="empty-state">
                            <i class="fas fa-chart-bar" aria-hidden="true"></i>
                            <p>No expenses logged yet.</p>
                        </div>
                    </td>
                </tr>
                <?php else: foreach ($largestExpenses as $exp): ?>
                <tr>
                    <td class="tabular-nums" style="white-space: nowrap;"><?= date('d M Y', strtotime($exp['expense_date'])) ?></td>
                    <td style="font-weight: 600;"><?= e($exp['title']) ?></td>
                    <td><span class="badge-custom status-active"><?= e($exp['category']) ?></span></td>
                    <td><span class="badge-custom status-neutral" style="text-transform: uppercase;"><?= e($exp['payment_method']) ?></span></td>
                    <td class="text-right tabular-nums text-danger" style="font-weight: 700; white-space: nowrap;">
                        <?= formatINR((float)$exp['amount']) ?>
                    </td>
                    <td class="text-muted"><?= e($exp['notes'] ?: '—') ?></td>
                </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<script>
(function() {
    function initAnalyticsCharts() {
        if (!window.FinanceCharts) return;

        const trend = <?= json_encode($trendData) ?>;
        const cumulativeSavings = <?= json_encode($cumulativeSavingsData) ?>;
        const categories = <?= json_encode($categoryBreakdown) ?>;
        const paymentMethods = <?= json_encode($paymentMethods) ?>;

        window.FinanceCharts.observeAndRender('cumulativeSavingsChart', () => {
            window.FinanceCharts.createCumulativeSavingsChart('cumulativeSavingsChart', cumulativeSavings);
        });

        window.FinanceCharts.observeAndRender('analyticsTrendChart', () => {
            window.FinanceCharts.createCashFlowChart('analyticsTrendChart', trend);
        });

        window.FinanceCharts.observeAndRender('analyticsCategoryChart', () => {
            window.FinanceCharts.createExpenseDonutChart('analyticsCategoryChart', categories);
        });

        window.FinanceCharts.observeAndRender('paymentMethodsChart', () => {
            window.FinanceCharts.createBarChart(
                'paymentMethodsChart',
                paymentMethods.map(p => (p.payment_method || '').toUpperCase()),
                paymentMethods.map(p => parseFloat(p.total) || 0),
                'Spent (₹)'
            );
        });
    }

    if (window.onPageReady) {
        window.onPageReady(initAnalyticsCharts);
    } else {
        document.addEventListener('DOMContentLoaded', initAnalyticsCharts);
    }
})();
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
