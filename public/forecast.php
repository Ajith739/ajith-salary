<?php
/**
 * FORECAST — 12-Month Forward Financial Projections
 */
define('PAGE_TITLE', 'Forecast');
define('PAGE_ID', 'forecast');

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/finance.php';

startSecureSession();
requireAuth();

$userId = getCurrentUserId();
$settings = getUserSettings($userId);

$currentMonthData = getMonthlyFinancialRecord($userId, (int)date('Y'), (int)date('n'));
$forecast = generateForecast($userId, 12, $currentMonthData);
$goals = getGoalProjections($userId);

$finalProjectedBalance = !empty($forecast) ? $forecast[count($forecast) - 1]['balance'] : 0.0;
$annualProjectedSavings = array_sum(array_column($forecast, 'savings'));

$monthlyExpenseBurn = max(1.0, (float)$currentMonthData['total_expenses']);
$currentLiquid = (float)$settings['current_cash'] + (float)$settings['bank_balance'] + (float)$settings['upi_balance'];
$emergencyMonthsCovered = round($currentLiquid / $monthlyExpenseBurn, 1);
$emergencyTargetMonths = max(1, (int)($settings['emergency_fund_months'] ?? 6));
$emergencyFundTarget = $monthlyExpenseBurn * $emergencyTargetMonths;

include __DIR__ . '/../includes/header.php';
?>

<!-- ─── PAGE HEADER ─── -->
<div class="page-header-actions">
    <div>
        <h2 class="page-heading">12-Month Financial Forecast</h2>
        <p class="page-lead">Projected balances based on current salary, working days, recurring bills, and EMIs</p>
    </div>
    <span class="badge-custom status-active">Projection Estimate</span>
</div>

<!-- ─── SUMMARY CARDS ─── -->
<section class="kpi-grid-4" aria-label="Forecast metrics">
    <div class="stat-card stat-savings">
        <div class="stat-card-top">
            <span class="stat-label">Projected Balance (12m)</span>
            <div class="stat-icon" aria-hidden="true"><i class="fas fa-chart-line"></i></div>
        </div>
        <div class="stat-content">
            <div class="stat-value"><?= formatINR($finalProjectedBalance) ?></div>
            <div class="stat-meta">Cumulative estimated balance</div>
        </div>
    </div>

    <div class="stat-card stat-income">
        <div class="stat-card-top">
            <span class="stat-label">Projected Net Savings</span>
            <div class="stat-icon" aria-hidden="true"><i class="fas fa-piggy-bank"></i></div>
        </div>
        <div class="stat-content">
            <div class="stat-value"><?= formatINR($annualProjectedSavings) ?></div>
            <div class="stat-meta">Next 12 months combined</div>
        </div>
    </div>

    <div class="stat-card stat-balance">
        <div class="stat-card-top">
            <span class="stat-label">Emergency Runway</span>
            <div class="stat-icon" aria-hidden="true"><i class="fas fa-shield-alt"></i></div>
        </div>
        <div class="stat-content">
            <div class="stat-value"><?= $emergencyMonthsCovered ?> Mo</div>
            <div class="stat-meta">Target: <?= $emergencyTargetMonths ?> mo (<?= formatINR($emergencyFundTarget) ?>)</div>
        </div>
    </div>

    <div class="stat-card stat-friends">
        <div class="stat-card-top">
            <span class="stat-label">Current Monthly Burn</span>
            <div class="stat-icon" aria-hidden="true"><i class="fas fa-fire"></i></div>
        </div>
        <div class="stat-content">
            <div class="stat-value"><?= formatINR($currentMonthData['total_expenses']) ?></div>
            <div class="stat-meta">Actual baseline outflow</div>
        </div>
    </div>
</section>

<!-- ─── FORECAST BALANCE CHART ─── -->
<div class="chart-card">
    <div class="chart-header">
        <div>
            <h3><i class="fas fa-chart-area text-primary-accent" aria-hidden="true"></i> Projected Balance Trajectory</h3>
            <p>Estimated monthly savings vs cumulative projected balance</p>
        </div>
        <span class="badge-custom status-neutral">Forecast Values</span>
    </div>
    <div class="chart-body chart-body-lg">
        <canvas id="forecastChart"></canvas>
    </div>
</div>

<!-- ─── GOALS ROADMAP MILESTONES ─── -->
<section class="table-card card-padded" aria-label="Goal completion milestones">
    <div class="card-header-bar" style="border-bottom: 1px solid var(--border-color); padding-bottom: 12px; margin-bottom: 16px;">
        <h3 class="section-heading">
            <i class="fas fa-bullseye text-primary-accent" aria-hidden="true"></i> Projected Goal Milestones
        </h3>
        <a href="goals.php" class="widget-link">Manage Goals <i class="fas fa-arrow-right" aria-hidden="true"></i></a>
    </div>

    <?php if (empty($goals)): ?>
    <div class="empty-state">
        <i class="fas fa-bullseye" aria-hidden="true"></i>
        <p>No active goals found. Create a goal to track target completion dates.</p>
    </div>
    <?php else: ?>
    <div class="cards-auto-grid">
        <?php foreach ($goals as $goal): ?>
        <div class="sub-surface-box">
            <div style="display: flex; align-items: center; gap: 12px; margin-bottom: 10px;">
                <div class="goal-mini-icon" style="background: <?= e($goal['color']) ?>18; color: <?= e($goal['color']) ?>;" aria-hidden="true">
                    <i class="fas <?= e($goal['icon']) ?>"></i>
                </div>
                <div style="min-width: 0; flex: 1;">
                    <div style="font-size: 14px; font-weight: 700; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;"><?= e($goal['name']) ?></div>
                    <div class="text-muted tabular-nums" style="font-size: 12px;"><?= formatINR($goal['saved_amount']) ?> / <?= formatINR($goal['target_amount']) ?></div>
                </div>
            </div>
            <div style="display: flex; justify-content: space-between; font-size: 12.5px;">
                <span class="text-muted">Estimated Completion</span>
                <strong class="text-primary-accent"><?= e($goal['estimated_date']) ?></strong>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
</section>

<!-- ─── 12-MONTH PROJECTION SCHEDULE TABLE ─── -->
<div class="table-card">
    <div class="card-header-bar card-header-bordered">
        <h3 class="section-heading">
            <i class="fas fa-table text-primary-accent" aria-hidden="true"></i> Month-by-Month Projection Breakdown
        </h3>
    </div>
    <div class="table-responsive-wrap">
        <table class="custom-table">
            <thead>
                <tr>
                    <th>Month</th>
                    <th class="text-center">Working Days</th>
                    <th class="text-right">Est. Income</th>
                    <th class="text-right">Est. Expenses</th>
                    <th class="text-right">Est. Monthly Savings</th>
                    <th class="text-right">Projected Balance</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($forecast as $f): ?>
                <tr>
                    <td style="font-weight: 600; white-space: nowrap;"><?= e($f['month_name']) ?></td>
                    <td class="text-center tabular-nums"><?= (int)$f['working_days'] ?> Days</td>
                    <td class="text-right tabular-nums text-success" style="font-weight: 600;"><?= formatINR($f['income']) ?></td>
                    <td class="text-right tabular-nums text-danger" style="font-weight: 600;">-<?= formatINR($f['expenses']) ?></td>
                    <td class="text-right tabular-nums <?= $f['savings'] >= 0 ? 'text-primary-accent' : 'text-danger' ?>" style="font-weight: 700;">
                        <?= $f['savings'] >= 0 ? '+' : '' ?><?= formatINR($f['savings']) ?>
                    </td>
                    <td class="text-right tabular-nums" style="font-weight: 700;">
                        <?= formatINR($f['balance']) ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<script>
(function() {
    function initForecastChart() {
        if (!window.FinanceCharts) return;
        const forecast = <?= json_encode($forecast) ?>;
        window.FinanceCharts.observeAndRender('forecastChart', () => {
            window.FinanceCharts.createForecastChart('forecastChart', forecast);
        });
    }

    if (window.onPageReady) {
        window.onPageReady(initForecastChart);
    } else {
        document.addEventListener('DOMContentLoaded', initForecastChart);
    }
})();
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
