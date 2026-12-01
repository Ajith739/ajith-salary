<?php
/**
 * NET WORTH — Assets vs Liabilities Command Center
 */
define('PAGE_TITLE', 'Net Worth');
define('PAGE_ID', 'networth');

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/finance.php';

startSecureSession();
requireAuth();

$userId = getCurrentUserId();
$db = getDB();
$settings = getUserSettings($userId);

// 1. Assets
$cash = (float)$settings['current_cash'];
$bank = (float)$settings['bank_balance'];
$upi = (float)$settings['upi_balance'];

$stmt = $db->prepare('SELECT COALESCE(SUM(saved_amount), 0) FROM financial_goals WHERE user_id = ?');
$stmt->execute([$userId]);
$goalSavings = (float)$stmt->fetchColumn();

$friendSummary = getFriendMoneySummary($userId);
$friendReceivables = max(0.0, (float)$friendSummary['total_outstanding']);

$liquidTotal = $cash + $bank + $upi;
$totalAssets = $liquidTotal + $goalSavings + $friendReceivables;

// 2. Liabilities (uses cached active loans)
$activeLoans = getActiveLoans($userId);
$totalLiabilities = array_sum(array_column($activeLoans, 'total_payable'));

// 3. Net Worth
$netWorth = $totalAssets - $totalLiabilities;
$debtToAssetRatio = $totalAssets > 0 ? round(($totalLiabilities / $totalAssets) * 100, 1) : ($totalLiabilities > 0 ? 100.0 : 0.0);

include __DIR__ . '/../includes/header.php';
?>

<!-- ─── PAGE HEADER ─── -->
<div class="page-header-actions">
    <div>
        <h2 class="page-heading">Net Worth Overview</h2>
        <p class="page-lead">Liquid balances, goal reserves, friend receivables, and active liabilities</p>
    </div>
    <div>
        <a href="settings.php" class="btn-secondary-custom">
            <i class="fas fa-edit" aria-hidden="true"></i> Update Balances
        </a>
    </div>
</div>

<!-- ─── NET WORTH HIGHLIGHT HERO ─── -->
<section class="hero-stat-card" aria-label="Total net worth">
    <div>
        <span class="stat-label" style="text-transform: uppercase; letter-spacing: 0.04em;">
            Calculated Total Net Worth
        </span>
        <div class="tabular-nums <?= $netWorth >= 0 ? '' : 'text-danger' ?>" style="font-size: clamp(28px, 3vw, 36px); font-weight: 700; line-height: 1.15; margin-top: 4px;">
            <?= formatINR($netWorth) ?>
        </div>
        <div class="text-muted tabular-nums" style="font-size: 13px; margin-top: 6px;">
            Total Assets (<?= formatINR($totalAssets) ?>) &minus; Total Liabilities (<?= formatINR($totalLiabilities) ?>)
        </div>
    </div>
    <div>
        <span class="badge-custom <?= $debtToAssetRatio > 50 ? 'status-overdue' : 'status-completed' ?>" style="font-size: 13px; padding: 6px 14px;">
            Debt-to-Asset: <?= $debtToAssetRatio ?>%
        </span>
    </div>
</section>

<!-- ─── SUMMARY CARDS ─── -->
<section class="kpi-grid-4" aria-label="Assets and liabilities summary">
    <div class="stat-card stat-income">
        <div class="stat-card-top">
            <span class="stat-label">Total Assets</span>
            <div class="stat-icon" aria-hidden="true"><i class="fas fa-coins"></i></div>
        </div>
        <div class="stat-content">
            <div class="stat-value"><?= formatINR($totalAssets) ?></div>
            <div class="stat-meta">Liquid + Savings + Receivables</div>
        </div>
    </div>

    <div class="stat-card stat-expense">
        <div class="stat-card-top">
            <span class="stat-label">Total Liabilities</span>
            <div class="stat-icon" aria-hidden="true"><i class="fas fa-hand-holding-usd"></i></div>
        </div>
        <div class="stat-content">
            <div class="stat-value"><?= formatINR($totalLiabilities) ?></div>
            <div class="stat-meta"><?= count($activeLoans) ?> active loan(s)</div>
        </div>
    </div>

    <div class="stat-card stat-balance">
        <div class="stat-card-top">
            <span class="stat-label">Liquid Reserves</span>
            <div class="stat-icon" aria-hidden="true"><i class="fas fa-wallet"></i></div>
        </div>
        <div class="stat-content">
            <div class="stat-value"><?= formatINR($liquidTotal) ?></div>
            <div class="stat-meta">Cash + Bank + UPI</div>
        </div>
    </div>

    <div class="stat-card stat-friends">
        <div class="stat-card-top">
            <span class="stat-label">Friend Receivables</span>
            <div class="stat-icon" aria-hidden="true"><i class="fas fa-user-friends"></i></div>
        </div>
        <div class="stat-content">
            <div class="stat-value"><?= formatINR($friendReceivables) ?></div>
            <div class="stat-meta">Money owed to you</div>
        </div>
    </div>
</section>

<!-- ─── ASSETS & LIABILITIES BREAKDOWN ROW ─── -->
<section class="grid-2" aria-label="Assets and liabilities breakdown">
    <div class="breakdown-card">
        <div class="chart-header" style="border-bottom: 1px solid var(--border-color); padding-bottom: 12px;">
            <h3><i class="fas fa-plus-circle text-success" aria-hidden="true"></i> Assets Portfolio</h3>
            <strong class="text-success tabular-nums"><?= formatINR($totalAssets) ?></strong>
        </div>
        <div class="breakdown-body">
            <div class="breakdown-row">
                <span class="bk-label"><i class="fas fa-money-bill-wave text-success" aria-hidden="true"></i> Cash in Hand</span>
                <span class="bk-value <?= $cash < 0 ? 'text-danger' : '' ?>"><?= formatINR($cash) ?></span>
            </div>
            <div class="breakdown-row">
                <span class="bk-label"><i class="fas fa-university text-info" aria-hidden="true"></i> Bank Balance</span>
                <span class="bk-value <?= $bank < 0 ? 'text-danger' : '' ?>"><?= formatINR($bank) ?></span>
            </div>
            <div class="breakdown-row">
                <span class="bk-label"><i class="fas fa-mobile-alt text-primary-accent" aria-hidden="true"></i> UPI Accounts</span>
                <span class="bk-value <?= $upi < 0 ? 'text-danger' : '' ?>"><?= formatINR($upi) ?></span>
            </div>
            <div class="breakdown-row">
                <span class="bk-label"><i class="fas fa-bullseye text-primary-accent" aria-hidden="true"></i> Goal Reserves</span>
                <span class="bk-value"><?= formatINR($goalSavings) ?></span>
            </div>
            <div class="breakdown-row">
                <span class="bk-label"><i class="fas fa-user-friends text-warning" aria-hidden="true"></i> Money Lent to Friends</span>
                <span class="bk-value"><?= formatINR($friendReceivables) ?></span>
            </div>
        </div>
    </div>

    <div class="breakdown-card">
        <div class="chart-header" style="border-bottom: 1px solid var(--border-color); padding-bottom: 12px;">
            <h3><i class="fas fa-minus-circle text-danger" aria-hidden="true"></i> Active Liabilities</h3>
            <strong class="text-danger tabular-nums"><?= formatINR($totalLiabilities) ?></strong>
        </div>
        <div class="breakdown-body">
            <?php if (empty($activeLoans)): ?>
            <div class="empty-state">
                <i class="fas fa-check-circle text-success" aria-hidden="true"></i>
                <p>No active loan liabilities recorded.</p>
            </div>
            <?php else: foreach ($activeLoans as $loan): ?>
            <div class="breakdown-row">
                <span class="bk-label">
                    <i class="fas fa-credit-card text-danger" aria-hidden="true"></i>
                    <?= e($loan['loan_name']) ?> (EMI: <?= formatINR((float)$loan['emi_amount']) ?>)
                </span>
                <span class="bk-value text-danger">-<?= formatINR((float)$loan['total_payable']) ?></span>
            </div>
            <?php endforeach; endif; ?>
        </div>
    </div>
</section>

<?php include __DIR__ . '/../includes/footer.php'; ?>
