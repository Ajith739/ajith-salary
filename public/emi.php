<?php
/**
 * EMI — Interactive EMI Calculator & Active Loan Manager
 */
define('PAGE_TITLE', 'EMI');
define('PAGE_ID', 'emi');

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/finance.php';

startSecureSession();
requireAuth();

$userId = getCurrentUserId();
$db = getDB();
$settings = getUserSettings($userId);
$salary = (float)$settings['salary'];

$successMsg = '';
$errorMsg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRF()) {
        $errorMsg = 'Security token expired. Please try again.';
    } else {
        $action = $_POST['action'] ?? '';

        if ($action === 'add_loan') {
            $name = sanitize($_POST['loan_name'] ?? '');
            $principal = (float)($_POST['principal'] ?? 0);
            $rate = max(0.0, (float)($_POST['annual_interest_rate'] ?? 0));
            $tenure = (int)($_POST['tenure_months'] ?? 0);
            $startDate = trim($_POST['start_date'] ?? date('Y-m-d'));
            $notes = sanitize($_POST['notes'] ?? '');

            if (!consumeIdempotencyKey($_POST['idempotency_key'] ?? null)) {
                $successMsg = 'This loan was already added.';
            } elseif (empty($name) || $principal <= 0 || $tenure <= 0 || !isValidDate($startDate)) {
                $errorMsg = 'Please enter valid loan parameters.';
            } else {
                $emiData = calculateEMI($principal, $rate, $tenure);
                $stmt = $db->prepare(
                    'INSERT INTO loans
                     (user_id, loan_name, principal, annual_interest_rate, tenure_months, start_date, emi_amount, total_interest, total_payable, active, notes)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?)'
                );
                $stmt->execute([
                    $userId, $name, $principal, $rate, $tenure, $startDate,
                    $emiData['emi'], $emiData['total_interest'], $emiData['total_payable'], $notes
                ]);

                generateMonthlyFinancialRecord($userId, (int)date('Y'), (int)date('n'));
                $successMsg = "Loan '{$name}' added with monthly EMI of " . formatINR($emiData['emi']) . '.';
            }
        } elseif ($action === 'edit_loan') {
            $loanId = (int)($_POST['loan_id'] ?? 0);
            $name = sanitize($_POST['loan_name'] ?? '');
            $principal = (float)($_POST['principal'] ?? 0);
            $rate = max(0.0, (float)($_POST['annual_interest_rate'] ?? 0));
            $tenure = (int)($_POST['tenure_months'] ?? 0);
            $startDate = trim($_POST['start_date'] ?? date('Y-m-d'));
            $active = (isset($_POST['active']) && (int)$_POST['active'] === 0) ? 0 : 1;
            $notes = sanitize($_POST['notes'] ?? '');

            if ($loanId <= 0 || empty($name) || $principal <= 0 || $tenure <= 0 || !isValidDate($startDate)) {
                $errorMsg = 'Please enter valid loan parameters.';
            } else {
                $emiData = calculateEMI($principal, $rate, $tenure);
                $stmt = $db->prepare(
                    'UPDATE loans SET
                     loan_name = ?, principal = ?, annual_interest_rate = ?, tenure_months = ?,
                     start_date = ?, emi_amount = ?, total_interest = ?, total_payable = ?, active = ?, notes = ?
                     WHERE id = ? AND user_id = ?'
                );
                $stmt->execute([
                    $name, $principal, $rate, $tenure, $startDate,
                    $emiData['emi'], $emiData['total_interest'], $emiData['total_payable'],
                    $active, $notes, $loanId, $userId
                ]);

                generateMonthlyFinancialRecord($userId, (int)date('Y'), (int)date('n'));
                $successMsg = "Loan '{$name}' updated successfully.";
            }
        } elseif ($action === 'delete_loan') {
            $loanId = (int)($_POST['loan_id'] ?? 0);
            $stmt = $db->prepare('DELETE FROM loans WHERE id = ? AND user_id = ?');
            $stmt->execute([$loanId, $userId]);

            generateMonthlyFinancialRecord($userId, (int)date('Y'), (int)date('n'));
            $successMsg = 'Loan deleted.';
        }
    }
}

$stmt = $db->prepare(
    'SELECT id, loan_name, principal, annual_interest_rate, tenure_months, start_date, emi_amount, total_interest, total_payable, active, notes
     FROM loans WHERE user_id = ? ORDER BY active DESC, created_at DESC'
);
$stmt->execute([$userId]);
$loans = $stmt->fetchAll();

$totalActiveEMI = 0.0;
$totalPrincipalOutstanding = 0.0;
$activeCount = 0;
foreach ($loans as $l) {
    if ((int)$l['active'] === 1) {
        $activeCount++;
        $totalActiveEMI += (float)$l['emi_amount'];
        $totalPrincipalOutstanding += (float)$l['principal'];
    }
}

$emiBurdenPct = $salary > 0 ? round(($totalActiveEMI / $salary) * 100, 1) : 0;

include __DIR__ . '/../includes/header.php';
?>

<!-- ─── PAGE HEADER & ACTIONS ─── -->
<div class="page-header-actions">
    <div>
        <h2 class="page-heading">EMI &amp; Loan Manager</h2>
        <p class="page-lead">Reducing-balance EMI calculator, schedules, and active loans</p>
    </div>
    <div>
        <button type="button" class="btn-primary-custom" onclick="openAddLoanModal()">
            <i class="fas fa-plus" aria-hidden="true"></i> Add Active Loan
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
<section class="kpi-grid-4" aria-label="EMI overview">
    <div class="stat-card stat-emi">
        <div class="stat-card-top">
            <span class="stat-label">Monthly EMI Commitment</span>
            <div class="stat-icon" aria-hidden="true"><i class="fas fa-credit-card"></i></div>
        </div>
        <div class="stat-content">
            <div class="stat-value"><?= formatINR($totalActiveEMI) ?></div>
            <div class="stat-meta"><?= $activeCount ?> active loan(s)</div>
        </div>
    </div>

    <div class="stat-card stat-expense">
        <div class="stat-card-top">
            <span class="stat-label">EMI Burden of Salary</span>
            <div class="stat-icon" aria-hidden="true"><i class="fas fa-percentage"></i></div>
        </div>
        <div class="stat-content">
            <div class="stat-value"><?= $emiBurdenPct ?>%</div>
            <div class="stat-meta">Recommended: &lt; 30%</div>
        </div>
    </div>

    <div class="stat-card stat-friends">
        <div class="stat-card-top">
            <span class="stat-label">Total Principal</span>
            <div class="stat-icon" aria-hidden="true"><i class="fas fa-landmark"></i></div>
        </div>
        <div class="stat-content">
            <div class="stat-value"><?= formatINR($totalPrincipalOutstanding) ?></div>
            <div class="stat-meta">Active loan principals</div>
        </div>
    </div>

    <div class="stat-card stat-income">
        <div class="stat-card-top">
            <span class="stat-label">Salary After EMI</span>
            <div class="stat-icon" aria-hidden="true"><i class="fas fa-shield-alt"></i></div>
        </div>
        <div class="stat-content">
            <div class="stat-value"><?= formatINR(max(0, $salary - $totalActiveEMI)) ?></div>
            <div class="stat-meta">Remaining monthly take-home</div>
        </div>
    </div>
</section>

<!-- ─── INTERACTIVE EMI CALCULATOR ─── -->
<section class="table-card card-padded" aria-label="Interactive EMI calculator">
    <div class="card-header-bar" style="border-bottom: 1px solid var(--border-color); padding-bottom: 14px; margin-bottom: 20px;">
        <h3 class="section-heading">
            <i class="fas fa-calculator text-primary-accent" aria-hidden="true"></i> Interactive Loan &amp; EMI Calculator
        </h3>
        <span class="badge-custom status-active">Reducing Balance Formula</span>
    </div>

    <div class="grid-2" style="align-items: center;">
        <div>
            <div class="form-group-custom">
                <div style="display: flex; justify-content: space-between; margin-bottom: 6px;">
                    <label for="principalSlider" style="margin: 0;">Loan Amount (Principal)</label>
                    <span id="principalDisplay" class="tabular-nums text-primary-accent" style="font-weight: 700;">₹1,00,000</span>
                </div>
                <input type="range" id="principalSlider" min="5000" max="2000000" step="5000" value="100000" style="width: 100%; accent-color: #4F46E5;">
                <div style="display: flex; justify-content: space-between; font-size: 11.5px; color: var(--text-muted); margin-top: 4px;">
                    <span>₹5k</span>
                    <span>₹20 Lakhs</span>
                </div>
            </div>

            <div class="form-group-custom">
                <div style="display: flex; justify-content: space-between; margin-bottom: 6px;">
                    <label for="rateSlider" style="margin: 0;">Annual Interest Rate (%)</label>
                    <span id="rateDisplay" class="tabular-nums text-warning" style="font-weight: 700;">12.5%</span>
                </div>
                <input type="range" id="rateSlider" min="0" max="30" step="0.25" value="12.5" style="width: 100%; accent-color: #D97706;">
                <div style="display: flex; justify-content: space-between; font-size: 11.5px; color: var(--text-muted); margin-top: 4px;">
                    <span>0% (No Cost)</span>
                    <span>30%</span>
                </div>
            </div>

            <div class="form-group-custom">
                <div style="display: flex; justify-content: space-between; margin-bottom: 6px;">
                    <label for="tenureSlider" style="margin: 0;">Tenure (Months)</label>
                    <span id="tenureDisplay" class="tabular-nums text-info" style="font-weight: 700;">12 Months (1.0 Yrs)</span>
                </div>
                <input type="range" id="tenureSlider" min="3" max="84" step="1" value="12" style="width: 100%; accent-color: #0284C7;">
                <div style="display: flex; justify-content: space-between; font-size: 11.5px; color: var(--text-muted); margin-top: 4px;">
                    <span>3 Months</span>
                    <span>84 Months (7 Yrs)</span>
                </div>
            </div>

            <button type="button" class="btn-secondary-custom btn-full" onclick="showLiveAmortizationSchedule()">
                <i class="fas fa-table" aria-hidden="true"></i> View Full Amortization Schedule
            </button>
        </div>

        <div class="sub-surface-box" style="padding: 24px; text-align: center;">
            <div style="font-size: 12px; font-weight: 600; text-transform: uppercase; letter-spacing: 0.04em; color: var(--text-muted); margin-bottom: 6px;">
                Estimated Monthly EMI
            </div>
            <div id="emiResult" class="tabular-nums text-primary-accent" style="font-size: clamp(28px, 3vw, 36px); font-weight: 700; line-height: 1.15; margin-bottom: 20px;">
                ₹8,908
            </div>

            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 16px; border-top: 1px solid var(--border-color); padding-top: 16px; text-align: left;">
                <div>
                    <span class="text-muted" style="font-size: 12px; display: block;">Total Interest</span>
                    <strong id="interestResult" class="tabular-nums text-warning" style="font-size: 16px;">₹6,900</strong>
                </div>
                <div style="text-align: right;">
                    <span class="text-muted" style="font-size: 12px; display: block;">Total Payable</span>
                    <strong id="payableResult" class="tabular-nums" style="font-size: 16px;">₹1,06,900</strong>
                </div>
            </div>

            <div style="margin-top: 16px;">
                <div style="display: flex; justify-content: space-between; font-size: 12px; margin-bottom: 6px;">
                    <span class="text-primary-accent">Principal (<span id="principalSharePct">93%</span>)</span>
                    <span class="text-warning">Interest (<span id="interestSharePct">7%</span>)</span>
                </div>
                <div style="height: 8px; border-radius: 999px; display: flex; overflow: hidden; background-color: var(--border-color);">
                    <div id="principalShareBar" style="width: 93%; background-color: #4F46E5;"></div>
                    <div id="interestShareBar" style="width: 7%; background-color: #D97706;"></div>
                </div>
            </div>
        </div>
    </div>
</section>

<!-- ─── ACTIVE LOANS LIST ─── -->
<div class="table-card">
    <div class="card-header-bar card-header-bordered">
        <h3 class="section-heading">
            <i class="fas fa-list-alt text-primary-accent" aria-hidden="true"></i> Loans &amp; EMIs
        </h3>
    </div>
    <div class="table-responsive-wrap">
        <table class="custom-table">
            <thead>
                <tr>
                    <th>Loan Name</th>
                    <th class="text-right">Principal</th>
                    <th class="text-right">Rate</th>
                    <th class="text-center">Tenure</th>
                    <th class="text-right">Monthly EMI</th>
                    <th class="text-center">Start Date</th>
                    <th class="text-right">Total Payable</th>
                    <th class="text-center">Status</th>
                    <th class="text-right">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($loans)): ?>
                <tr>
                    <td colspan="9">
                        <div class="empty-state">
                            <i class="fas fa-calculator" aria-hidden="true"></i>
                            <p>No loans recorded. Use the calculator above or click "Add Active Loan".</p>
                        </div>
                    </td>
                </tr>
                <?php else: foreach ($loans as $loan): ?>
                <tr>
                    <td style="font-weight: 600;"><?= e($loan['loan_name']) ?></td>
                    <td class="text-right tabular-nums"><?= formatINR((float)$loan['principal']) ?></td>
                    <td class="text-right tabular-nums"><?= (float)$loan['annual_interest_rate'] ?>%</td>
                    <td class="text-center tabular-nums"><?= (int)$loan['tenure_months'] ?> mo</td>
                    <td class="text-right tabular-nums text-danger" style="font-weight: 700;"><?= formatINR((float)$loan['emi_amount']) ?></td>
                    <td class="text-center tabular-nums" style="white-space: nowrap;"><?= date('d M Y', strtotime($loan['start_date'])) ?></td>
                    <td class="text-right tabular-nums"><?= formatINR((float)$loan['total_payable']) ?></td>
                    <td class="text-center">
                        <span class="badge-custom <?= (int)$loan['active'] === 1 ? 'status-active' : 'status-completed' ?>">
                            <?= (int)$loan['active'] === 1 ? 'Active' : 'Closed' ?>
                        </span>
                    </td>
                    <td class="text-right">
                        <div class="table-actions justify-end">
                            <button type="button" class="btn-table-action edit" title="Edit loan" aria-label="Edit loan"
                                    onclick='openEditLoanModal(<?= htmlspecialchars(json_encode($loan), ENT_QUOTES, "UTF-8") ?>)'>
                                <i class="fas fa-edit" aria-hidden="true"></i>
                            </button>
                            <button type="button" class="btn-table-action view" title="View schedule" aria-label="View amortization schedule"
                                    onclick='viewLoanSchedule(<?= htmlspecialchars(json_encode($loan), ENT_QUOTES, "UTF-8") ?>)'>
                                <i class="fas fa-calendar-check" aria-hidden="true"></i>
                            </button>
                            <form method="POST" action="" style="display: inline;" onsubmit="return confirm('Delete this loan?');">
                                <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                                <input type="hidden" name="action" value="delete_loan">
                                <input type="hidden" name="loan_id" value="<?= (int)$loan['id'] ?>">
                                <button type="submit" class="btn-table-action delete" title="Delete loan" aria-label="Delete loan">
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
function formatINRClient(val) {
    val = Math.round(val);
    const s = val.toString();
    const last3 = s.substring(s.length - 3);
    const other = s.substring(0, s.length - 3);
    const formatted = other !== '' ? other.replace(/\B(?=(\d{2})+(?!\d))/g, ',') + ',' + last3 : last3;
    return '₹' + formatted;
}

function calcEMI(p, rAnnual, n) {
    if (p <= 0 || n <= 0) return { emi: 0, interest: 0, total: 0 };
    if (rAnnual <= 0) return { emi: p / n, interest: 0, total: p };
    const r = (rAnnual / 100) / 12;
    const pow = Math.pow(1 + r, n);
    const emi = p * r * pow / (pow - 1);
    const total = emi * n;
    const interest = total - p;
    return { emi, interest, total };
}

(function() {
    const pSlider = document.getElementById('principalSlider');
    const rSlider = document.getElementById('rateSlider');
    const tSlider = document.getElementById('tenureSlider');

    function updateCalculator() {
        if (!pSlider || !rSlider || !tSlider) return;
        const p = parseFloat(pSlider.value);
        const r = parseFloat(rSlider.value);
        const t = parseInt(tSlider.value, 10);

        document.getElementById('principalDisplay').textContent = formatINRClient(p);
        document.getElementById('rateDisplay').textContent = r + '%';
        const yrs = (t / 12).toFixed(1);
        document.getElementById('tenureDisplay').textContent = `${t} Months (${yrs} Yrs)`;

        const res = calcEMI(p, r, t);
        document.getElementById('emiResult').textContent = formatINRClient(res.emi);
        document.getElementById('interestResult').textContent = formatINRClient(res.interest);
        document.getElementById('payableResult').textContent = formatINRClient(res.total);

        const pPct = res.total > 0 ? Math.round((p / res.total) * 100) : 100;
        const iPct = 100 - pPct;

        document.getElementById('principalSharePct').textContent = pPct + '%';
        document.getElementById('interestSharePct').textContent = iPct + '%';
        document.getElementById('principalShareBar').style.width = pPct + '%';
        document.getElementById('interestShareBar').style.width = iPct + '%';
    }

    if (pSlider && rSlider && tSlider) {
        [pSlider, rSlider, tSlider].forEach(slider => slider.addEventListener('input', updateCalculator));
        updateCalculator();
    }

    window.showLiveAmortizationSchedule = function() {
        if (!pSlider || !rSlider || !tSlider) return;
        renderScheduleModal(
            parseFloat(pSlider.value),
            parseFloat(rSlider.value),
            parseInt(tSlider.value, 10),
            'Calculated Loan Schedule'
        );
    };
})();

function viewLoanSchedule(loan) {
    renderScheduleModal(
        parseFloat(loan.principal),
        parseFloat(loan.annual_interest_rate),
        parseInt(loan.tenure_months, 10),
        (loan.loan_name || 'Loan') + ' — Amortization Schedule'
    );
}

function renderScheduleModal(principal, annualRate, tenureMonths, title) {
    const r = (annualRate / 100) / 12;
    const res = calcEMI(principal, annualRate, tenureMonths);
    const emi = res.emi;
    let balance = principal;
    let rowsHtml = '';

    for (let i = 1; i <= tenureMonths; i++) {
        const interestComp = balance * r;
        let principalComp = emi - interestComp;
        if (i === tenureMonths) {
            principalComp = balance;
        }
        balance -= principalComp;
        if (balance < 0) balance = 0;

        rowsHtml += `
            <tr>
                <td class="text-center tabular-nums">${i}</td>
                <td class="text-right tabular-nums">${formatINRClient(emi)}</td>
                <td class="text-right tabular-nums">${formatINRClient(principalComp)}</td>
                <td class="text-right tabular-nums">${formatINRClient(interestComp)}</td>
                <td class="text-right tabular-nums">${formatINRClient(balance)}</td>
            </tr>
        `;
    }

    const html = `
        <div class="table-responsive-wrap" style="max-height: 55vh; overflow-y: auto; border: 1px solid var(--border-color); border-radius: 8px;">
            <table class="custom-table" style="font-size: 12.5px;">
                <thead>
                    <tr>
                        <th class="text-center">Mo #</th>
                        <th class="text-right">EMI</th>
                        <th class="text-right">Principal</th>
                        <th class="text-right">Interest</th>
                        <th class="text-right">Remaining</th>
                    </tr>
                </thead>
                <tbody>${rowsHtml}</tbody>
            </table>
        </div>
    `;
    window.openModal(title, html);
}

function openAddLoanModal() {
    const html = `
        <form method="POST" action="">
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="action" value="add_loan">

            <div class="form-group-custom">
                <label for="addLoanName">Loan / EMI Name <span class="required-mark">*</span></label>
                <div class="input-icon-wrap">
                    <i class="fas fa-tag" aria-hidden="true"></i>
                    <input id="addLoanName" type="text" name="loan_name" placeholder="e.g. Phone EMI, Vehicle Loan" required>
                </div>
            </div>

            <div class="form-grid-2">
                <div class="form-group-custom">
                    <label for="addLoanPrin">Principal Amount (₹) <span class="required-mark">*</span></label>
                    <div class="input-icon-wrap">
                        <i class="fas fa-rupee-sign" aria-hidden="true"></i>
                        <input id="addLoanPrin" type="number" step="0.01" min="1" name="principal" placeholder="50000" required>
                    </div>
                </div>
                <div class="form-group-custom">
                    <label for="addLoanRate">Interest Rate (% p.a.) <span class="required-mark">*</span></label>
                    <div class="input-icon-wrap">
                        <i class="fas fa-percentage" aria-hidden="true"></i>
                        <input id="addLoanRate" type="number" step="0.01" min="0" name="annual_interest_rate" placeholder="12.0" required>
                    </div>
                </div>
            </div>

            <div class="form-grid-2">
                <div class="form-group-custom">
                    <label for="addLoanTen">Tenure (Months) <span class="required-mark">*</span></label>
                    <div class="input-icon-wrap">
                        <i class="fas fa-calendar-alt" aria-hidden="true"></i>
                        <input id="addLoanTen" type="number" min="1" max="360" name="tenure_months" placeholder="12" required>
                    </div>
                </div>
                <div class="form-group-custom">
                    <label for="addLoanStart">Start Date <span class="required-mark">*</span></label>
                    <input id="addLoanStart" type="date" name="start_date" value="<?= date('Y-m-d') ?>" required>
                </div>
            </div>

            <div class="form-group-custom">
                <label for="addLoanNotes">Notes (optional)</label>
                <textarea id="addLoanNotes" name="notes" rows="2" placeholder="Lender bank, account/loan ID..."></textarea>
            </div>

            <button type="submit" class="btn-primary-custom btn-full">
                <i class="fas fa-plus" aria-hidden="true"></i> Save Loan
            </button>
        </form>
    `;
    window.openModal('Add Active Loan / EMI', html);
}

function openEditLoanModal(loan) {
    if (!loan) return;
    const html = `
        <form method="POST" action="">
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="action" value="edit_loan">
            <input type="hidden" name="loan_id" value="${parseInt(loan.id, 10) || 0}">

            <div class="form-group-custom">
                <label for="editLoanName">Loan / EMI Title <span class="required-mark">*</span></label>
                <div class="input-icon-wrap">
                    <i class="fas fa-tag" aria-hidden="true"></i>
                    <input id="editLoanName" type="text" name="loan_name" value="${escapeHtml(loan.loan_name || '')}" required>
                </div>
            </div>

            <div class="form-grid-2">
                <div class="form-group-custom">
                    <label for="editLoanPrin">Principal Amount (₹) <span class="required-mark">*</span></label>
                    <div class="input-icon-wrap">
                        <i class="fas fa-rupee-sign" aria-hidden="true"></i>
                        <input id="editLoanPrin" type="number" step="0.01" min="1" name="principal" value="${escapeHtml(loan.principal)}" required>
                    </div>
                </div>
                <div class="form-group-custom">
                    <label for="editLoanRate">Interest Rate (% p.a.) <span class="required-mark">*</span></label>
                    <div class="input-icon-wrap">
                        <i class="fas fa-percentage" aria-hidden="true"></i>
                        <input id="editLoanRate" type="number" step="0.01" min="0" name="annual_interest_rate" value="${escapeHtml(loan.annual_interest_rate)}" required>
                    </div>
                </div>
            </div>

            <div class="form-grid-2">
                <div class="form-group-custom">
                    <label for="editLoanTen">Tenure (Months) <span class="required-mark">*</span></label>
                    <div class="input-icon-wrap">
                        <i class="fas fa-calendar-alt" aria-hidden="true"></i>
                        <input id="editLoanTen" type="number" min="1" max="360" name="tenure_months" value="${escapeHtml(loan.tenure_months)}" required>
                    </div>
                </div>
                <div class="form-group-custom">
                    <label for="editLoanStart">Start Date <span class="required-mark">*</span></label>
                    <input id="editLoanStart" type="date" name="start_date" value="${escapeHtml(loan.start_date)}" required>
                </div>
            </div>

            <div class="form-group-custom">
                <label for="editLoanStatus">Status <span class="required-mark">*</span></label>
                <select id="editLoanStatus" name="active">
                    <option value="1" ${loan.active == 1 ? 'selected' : ''}>Active (Ongoing EMI)</option>
                    <option value="0" ${loan.active == 0 ? 'selected' : ''}>Closed / Completed</option>
                </select>
            </div>

            <div class="form-group-custom">
                <label for="editLoanNotes">Notes (optional)</label>
                <textarea id="editLoanNotes" name="notes" rows="2">${escapeHtml(loan.notes || '')}</textarea>
            </div>

            <button type="submit" class="btn-primary-custom btn-full">
                <i class="fas fa-save" aria-hidden="true"></i> Update Loan
            </button>
        </form>
    `;
    window.openModal('Edit Loan / EMI', html);
}
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
