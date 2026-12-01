<?php
/**
 * SETTINGS — Financial Configuration, Travel/Recharge Rules, Wallet Balances & Security
 */
define('PAGE_TITLE', 'Settings');
define('PAGE_ID', 'settings');

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/finance.php';

startSecureSession();
requireAuth();

$userId = getCurrentUserId();
$db = getDB();
$currentUser = getCurrentUser();

$successMsg = '';
$errorMsg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRF()) {
        $errorMsg = 'Security token expired. Please try again.';
    } else {
        $section = $_POST['section'] ?? '';

        if ($section === 'salary_travel') {
            $salary = (float)($_POST['salary'] ?? 0);
            $salaryDate = max(1, min(31, (int)($_POST['salary_date'] ?? 1)));
            $dailyTravel = max(0.0, (float)($_POST['daily_travel_cost'] ?? 40));
            $sundayHoliday = isset($_POST['sunday_holiday']) ? 1 : 0;
            $secondSatHoliday = isset($_POST['second_saturday_holiday']) ? 1 : 0;
            $fourthSatHoliday = isset($_POST['fourth_saturday_holiday']) ? 1 : 0;

            if ($salary <= 0) {
                $errorMsg = 'Monthly salary must be greater than zero.';
            } else {
                $stmt = $db->prepare(
                    'UPDATE financial_settings SET
                        salary = ?, salary_date = ?, daily_travel_cost = ?,
                        sunday_holiday = ?, second_saturday_holiday = ?, fourth_saturday_holiday = ?, updated_at = NOW()
                     WHERE user_id = ?'
                );
                $stmt->execute([$salary, $salaryDate, $dailyTravel, $sundayHoliday, $secondSatHoliday, $fourthSatHoliday, $userId]);
                invalidateUserSettingsCache($userId);
                generateMonthlyFinancialRecord($userId, (int)date('Y'), (int)date('n'));
                $successMsg = 'Salary, travel allowance, and holiday rules updated.';
            }

        } elseif ($section === 'recharge_settings') {
            $rechargeAmount = max(0.0, (float)($_POST['recharge_amount'] ?? 349));
            $rechargeInterval = max(1, (int)($_POST['recharge_interval_days'] ?? 90));
            $rechargeProvider = sanitize($_POST['recharge_provider'] ?? 'Jio');
            $nextRechargeDate = !empty($_POST['next_recharge_date']) && isValidDate(trim($_POST['next_recharge_date']))
                ? trim($_POST['next_recharge_date'])
                : null;

            $stmt = $db->prepare(
                'UPDATE financial_settings SET
                    recharge_amount = ?, recharge_interval_days = ?, recharge_provider = ?,
                    next_recharge_date = ?, updated_at = NOW()
                 WHERE user_id = ?'
            );
            $stmt->execute([$rechargeAmount, $rechargeInterval, $rechargeProvider, $nextRechargeDate, $userId]);
            invalidateUserSettingsCache($userId);
            generateMonthlyFinancialRecord($userId, (int)date('Y'), (int)date('n'));
            $successMsg = 'Mobile recharge settings updated.';

        } elseif ($section === 'wallet_balances') {
            $cash = (float)($_POST['current_cash'] ?? 0);
            $bank = (float)($_POST['bank_balance'] ?? 0);
            $upi = (float)($_POST['upi_balance'] ?? 0);

            $db->beginTransaction();
            try {
                $stmt = $db->prepare(
                    'UPDATE financial_settings SET current_cash = ?, bank_balance = ?, upi_balance = ?, updated_at = NOW() WHERE user_id = ?'
                );
                $stmt->execute([$cash, $bank, $upi, $userId]);

                $stmtWallet = $db->prepare('UPDATE wallet_accounts SET balance = ? WHERE user_id = ? AND type = ?');
                $stmtWallet->execute([$cash, $userId, 'cash']);
                $stmtWallet->execute([$bank, $userId, 'bank']);
                $stmtWallet->execute([$upi, $userId, 'upi']);

                $db->commit();
                invalidateUserSettingsCache($userId);
                $successMsg = 'Account balances saved successfully.';
            } catch (Throwable $e) {
                if ($db->inTransaction()) $db->rollBack();
                $errorMsg = 'Failed to save balances. Please try again.';
            }

        } elseif ($section === 'security') {
            $currentPass = $_POST['current_password'] ?? '';
            $newPass = $_POST['new_password'] ?? '';
            $confirmPass = $_POST['confirm_password'] ?? '';

            $stmt = $db->prepare('SELECT password_hash FROM users WHERE id = ? LIMIT 1');
            $stmt->execute([$userId]);
            $storedHash = (string)$stmt->fetchColumn();

            if (!password_verify($currentPass, $storedHash)) {
                $errorMsg = 'Incorrect current password.';
            } elseif (strlen($newPass) < 6) {
                $errorMsg = 'New password must be at least 6 characters.';
            } elseif ($newPass !== $confirmPass) {
                $errorMsg = 'New passwords do not match.';
            } else {
                $newHash = password_hash($newPass, PASSWORD_DEFAULT);
                $stmt = $db->prepare('UPDATE users SET password_hash = ? WHERE id = ?');
                $stmt->execute([$newHash, $userId]);
                $successMsg = 'Password updated successfully.';
            }
        }
    }
}

$settings = getUserSettings($userId);

include __DIR__ . '/../includes/header.php';
?>

<!-- ─── PAGE HEADER ─── -->
<div class="page-header-actions">
    <div>
        <h2 class="page-heading">Configuration &amp; Settings</h2>
        <p class="page-lead">Salary, commute allowance, mobile recharge, balances, and account security</p>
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

<div class="grid-2">
    <!-- ─── 1. SALARY, TRAVEL & WORK WEEK ─── -->
    <section class="table-card card-padded" aria-label="Salary and travel settings">
        <div class="card-header-bar" style="border-bottom: 1px solid var(--border-color); padding-bottom: 12px; margin-bottom: 18px;">
            <h3 class="section-heading">
                <i class="fas fa-wallet text-info" aria-hidden="true"></i> Salary, Travel &amp; Holidays
            </h3>
        </div>

        <form method="POST" action="">
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="section" value="salary_travel">

            <div class="form-grid-2">
                <div class="form-group-custom">
                    <label for="setSalary">Monthly Salary (₹) <span class="required-mark">*</span></label>
                    <div class="input-icon-wrap">
                        <i class="fas fa-rupee-sign" aria-hidden="true"></i>
                        <input id="setSalary" type="number" step="0.01" min="1" name="salary" value="<?= (float)$settings['salary'] ?>" required>
                    </div>
                </div>
                <div class="form-group-custom">
                    <label for="setSalaryDate">Salary Pay Day (1–31) <span class="required-mark">*</span></label>
                    <div class="input-icon-wrap">
                        <i class="fas fa-calendar-day" aria-hidden="true"></i>
                        <input id="setSalaryDate" type="number" min="1" max="31" name="salary_date" value="<?= (int)$settings['salary_date'] ?>" required>
                    </div>
                </div>
            </div>

            <div class="form-group-custom">
                <label for="setDailyTravel">Daily Commute / Travel Cost (₹) <span class="required-mark">*</span></label>
                <div class="input-icon-wrap">
                    <i class="fas fa-bus" aria-hidden="true"></i>
                    <input id="setDailyTravel" type="number" step="0.01" min="0" name="daily_travel_cost" value="<?= (float)$settings['daily_travel_cost'] ?>" required>
                </div>
                <span class="form-hint">Multiplied automatically by working days each month.</span>
            </div>

            <div class="breakdown-divider"></div>

            <div style="font-weight: 600; font-size: 13.5px; margin-bottom: 10px; color: var(--text-primary);">
                Holiday Calendar Rules
            </div>

            <div style="display: flex; flex-direction: column; gap: 6px; margin-bottom: 20px;">
                <label class="checkbox-row">
                    <input type="checkbox" name="sunday_holiday" <?= $settings['sunday_holiday'] ? 'checked' : '' ?>>
                    <span>All Sundays are holidays</span>
                </label>
                <label class="checkbox-row">
                    <input type="checkbox" name="second_saturday_holiday" <?= $settings['second_saturday_holiday'] ? 'checked' : '' ?>>
                    <span>2nd Saturday of each month is a holiday</span>
                </label>
                <label class="checkbox-row">
                    <input type="checkbox" name="fourth_saturday_holiday" <?= $settings['fourth_saturday_holiday'] ? 'checked' : '' ?>>
                    <span>4th Saturday of each month is a holiday</span>
                </label>
            </div>

            <button type="submit" class="btn-primary-custom btn-full">
                <i class="fas fa-save" aria-hidden="true"></i> Save Salary &amp; Travel Rules
            </button>
        </form>
    </section>

    <!-- ─── 2. MOBILE RECHARGE SETTINGS ─── -->
    <section class="table-card card-padded" aria-label="Mobile recharge settings">
        <div class="card-header-bar" style="border-bottom: 1px solid var(--border-color); padding-bottom: 12px; margin-bottom: 18px;">
            <h3 class="section-heading">
                <i class="fas fa-mobile-alt text-primary-accent" aria-hidden="true"></i> Mobile Recharge Plan
            </h3>
        </div>

        <form method="POST" action="">
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="section" value="recharge_settings">

            <div class="form-grid-2">
                <div class="form-group-custom">
                    <label for="setRecAmt">Plan Cost (₹)</label>
                    <div class="input-icon-wrap">
                        <i class="fas fa-rupee-sign" aria-hidden="true"></i>
                        <input id="setRecAmt" type="number" step="0.01" min="0" name="recharge_amount" value="<?= (float)$settings['recharge_amount'] ?>">
                    </div>
                </div>
                <div class="form-group-custom">
                    <label for="setRecDays">Validity Cycle (Days)</label>
                    <div class="input-icon-wrap">
                        <i class="fas fa-history" aria-hidden="true"></i>
                        <input id="setRecDays" type="number" min="1" max="365" name="recharge_interval_days" value="<?= (int)$settings['recharge_interval_days'] ?>">
                    </div>
                </div>
            </div>

            <div class="form-grid-2">
                <div class="form-group-custom">
                    <label for="setRecProvider">Provider</label>
                    <input id="setRecProvider" type="text" name="recharge_provider" value="<?= e($settings['recharge_provider']) ?>">
                </div>
                <div class="form-group-custom">
                    <label for="setRecNextDate">Next Due Date</label>
                    <input id="setRecNextDate" type="date" name="next_recharge_date" value="<?= e($settings['next_recharge_date']) ?>">
                </div>
            </div>

            <button type="submit" class="btn-secondary-custom btn-full">
                <i class="fas fa-save" aria-hidden="true"></i> Save Recharge Plan
            </button>
        </form>
    </section>

    <!-- ─── 3. LIQUID BALANCES ─── -->
    <section class="table-card card-padded" aria-label="Wallet and account balances">
        <div class="card-header-bar" style="border-bottom: 1px solid var(--border-color); padding-bottom: 12px; margin-bottom: 18px;">
            <h3 class="section-heading">
                <i class="fas fa-coins text-warning" aria-hidden="true"></i> Financial Balances
            </h3>
        </div>

        <form method="POST" action="">
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="section" value="wallet_balances">

            <div class="form-group-custom">
                <label for="setCash">Cash in Hand (₹)</label>
                <div class="input-icon-wrap">
                    <i class="fas fa-money-bill-wave text-success" aria-hidden="true"></i>
                    <input id="setCash" type="number" step="0.01" name="current_cash" value="<?= (float)$settings['current_cash'] ?>" required>
                </div>
            </div>

            <div class="form-group-custom">
                <label for="setBank">Bank Account Balance (₹)</label>
                <div class="input-icon-wrap">
                    <i class="fas fa-university text-info" aria-hidden="true"></i>
                    <input id="setBank" type="number" step="0.01" name="bank_balance" value="<?= (float)$settings['bank_balance'] ?>" required>
                </div>
            </div>

            <div class="form-group-custom">
                <label for="setUpi">UPI / Digital Wallets (₹)</label>
                <div class="input-icon-wrap">
                    <i class="fas fa-mobile-alt text-primary-accent" aria-hidden="true"></i>
                    <input id="setUpi" type="number" step="0.01" name="upi_balance" value="<?= (float)$settings['upi_balance'] ?>" required>
                </div>
            </div>

            <button type="submit" class="btn-secondary-custom btn-full">
                <i class="fas fa-check" aria-hidden="true"></i> Update Account Balances
            </button>
        </form>
    </section>

    <!-- ─── 4. ACCOUNT & SECURITY ─── -->
    <section class="table-card card-padded" aria-label="Account and password security">
        <div class="card-header-bar" style="border-bottom: 1px solid var(--border-color); padding-bottom: 12px; margin-bottom: 18px;">
            <h3 class="section-heading">
                <i class="fas fa-lock text-danger" aria-hidden="true"></i> Account &amp; Password Security
            </h3>
        </div>

        <div class="sub-surface-box" style="margin-bottom: 16px; display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap;">
            <div>
                <div style="font-weight: 600; font-size: 14px;"><?= e($currentUser['name'] ?? 'User') ?></div>
                <div class="text-muted" style="font-size: 12.5px;"><?= e($currentUser['email'] ?? '') ?></div>
            </div>
            <span class="badge-custom status-completed">Verified</span>
        </div>

        <form method="POST" action="">
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="section" value="security">

            <div class="form-group-custom">
                <label for="secCurrentPass">Current Password <span class="required-mark">*</span></label>
                <input id="secCurrentPass" type="password" name="current_password" required autocomplete="current-password">
            </div>

            <div class="form-grid-2">
                <div class="form-group-custom">
                    <label for="secNewPass">New Password <span class="required-mark">*</span></label>
                    <input id="secNewPass" type="password" name="new_password" required minlength="6" autocomplete="new-password">
                </div>
                <div class="form-group-custom">
                    <label for="secConfPass">Confirm Password <span class="required-mark">*</span></label>
                    <input id="secConfPass" type="password" name="confirm_password" required minlength="6" autocomplete="new-password">
                </div>
            </div>

            <button type="submit" class="btn-danger-custom btn-full">
                <i class="fas fa-key" aria-hidden="true"></i> Update Password
            </button>
        </form>
    </section>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
