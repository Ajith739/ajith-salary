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

if (!empty($_SESSION['settings_flash'])) {
    $flash = $_SESSION['settings_flash'];
    unset($_SESSION['settings_flash']);
    if (($flash['type'] ?? '') === 'success') {
        $successMsg = (string)($flash['message'] ?? '');
    } elseif (($flash['type'] ?? '') === 'error') {
        $errorMsg = (string)($flash['message'] ?? '');
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRF()) {
        $errorMsg = 'Security token expired. Please try again.';
    } else {
        $section = $_POST['section'] ?? '';

        if ($section === 'salary_travel') {
            $rawSalary = $_POST['salary'] ?? '';
            $rawSalaryDate = $_POST['salary_date'] ?? '';
            $rawTravel = $_POST['daily_travel_cost'] ?? '';

            if (!is_numeric($rawSalary) || (float)$rawSalary < 0) {
                $errorMsg = 'Monthly salary must be a valid non-negative number.';
            } elseif (!is_numeric($rawSalaryDate) || (int)$rawSalaryDate < 1 || (int)$rawSalaryDate > 31) {
                $errorMsg = 'Salary pay day must be between 1 and 31.';
            } elseif (!is_numeric($rawTravel) || (float)$rawTravel < 0) {
                $errorMsg = 'Daily travel cost must be a valid non-negative number.';
            } else {
                $salary = round((float)$rawSalary, 2);
                $salaryDate = (int)$rawSalaryDate;
                $dailyTravel = round((float)$rawTravel, 2);
                $sundayHoliday = isset($_POST['sunday_holiday']) ? 1 : 0;
                $secondSatHoliday = isset($_POST['second_saturday_holiday']) ? 1 : 0;
                $fourthSatHoliday = isset($_POST['fourth_saturday_holiday']) ? 1 : 0;

                $stmt = $db->prepare(
                    'UPDATE financial_settings SET
                        salary = ?, salary_date = ?, daily_travel_cost = ?,
                        sunday_holiday = ?, second_saturday_holiday = ?, fourth_saturday_holiday = ?, updated_at = NOW()
                     WHERE user_id = ?'
                );
                $stmt->execute([$salary, $salaryDate, $dailyTravel, $sundayHoliday, $secondSatHoliday, $fourthSatHoliday, $userId]);
                invalidateUserSettingsCache($userId);
                generateMonthlyFinancialRecord($userId, (int)date('Y'), (int)date('n'));

                $_SESSION['settings_flash'] = ['type' => 'success', 'message' => 'Salary, travel allowance, and holiday rules updated.'];
                header('Location: settings.php');
                exit;
            }

        } elseif ($section === 'recharge_settings') {
            $rawRecAmt = $_POST['recharge_amount'] ?? '';
            $rawRecDays = $_POST['recharge_interval_days'] ?? '';
            $rechargeProvider = sanitize((string)($_POST['recharge_provider'] ?? ''));
            $rawNextDate = trim((string)($_POST['next_recharge_date'] ?? ''));

            if (!is_numeric($rawRecAmt) || (float)$rawRecAmt < 0) {
                $errorMsg = 'Recharge plan cost must be a valid non-negative number.';
            } elseif (!is_numeric($rawRecDays) || (int)$rawRecDays < 0 || (int)$rawRecDays > 3650) {
                $errorMsg = 'Validity cycle days must be between 0 and 3650.';
            } elseif ($rawNextDate !== '' && !isValidDate($rawNextDate)) {
                $errorMsg = 'Next due date must be a valid YYYY-MM-DD date.';
            } else {
                $rechargeAmount = round((float)$rawRecAmt, 2);
                $rechargeInterval = (int)$rawRecDays;
                $nextRechargeDate = $rawNextDate !== '' ? $rawNextDate : null;

                $stmt = $db->prepare(
                    'UPDATE financial_settings SET
                        recharge_amount = ?, recharge_interval_days = ?, recharge_provider = ?,
                        next_recharge_date = ?, updated_at = NOW()
                     WHERE user_id = ?'
                );
                $stmt->execute([$rechargeAmount, $rechargeInterval, $rechargeProvider, $nextRechargeDate, $userId]);
                invalidateUserSettingsCache($userId);
                generateMonthlyFinancialRecord($userId, (int)date('Y'), (int)date('n'));

                $_SESSION['settings_flash'] = ['type' => 'success', 'message' => 'Mobile recharge settings updated.'];
                header('Location: settings.php');
                exit;
            }

        } elseif ($section === 'wallet_balances') {
            $rawCash = $_POST['current_cash'] ?? '';
            $rawBank = $_POST['bank_balance'] ?? '';
            $rawUpi = $_POST['upi_balance'] ?? '';

            if (!is_numeric($rawCash) || !is_numeric($rawBank) || !is_numeric($rawUpi)) {
                $errorMsg = 'Please enter valid numeric amounts for all balances.';
            } else {
                $cash = round((float)$rawCash, 2);
                $bank = round((float)$rawBank, 2);
                $upi = round((float)$rawUpi, 2);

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

                    $_SESSION['settings_flash'] = ['type' => 'success', 'message' => 'Account balances saved successfully.'];
                    header('Location: settings.php');
                    exit;
                } catch (Throwable $e) {
                    if ($db->inTransaction()) $db->rollBack();
                    $errorMsg = 'Failed to save balances. Please try again.';
                }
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

                // Revoke all other device sessions and rotate current session token
                $keepId = !empty($_SESSION['auth_session_id']) ? (int)$_SESSION['auth_session_id'] : null;
                revokeOtherUserSessions($userId, $keepId);
                rotateCurrentSessionOnSecurityEvent();

                $_SESSION['settings_flash'] = ['type' => 'success', 'message' => 'Password updated and other device sessions revoked.'];
                header('Location: settings.php');
                exit;
            }

        } elseif ($section === 'revoke_session') {
            $targetId = (int)($_POST['session_id'] ?? 0);
            $currentId = (int)($_SESSION['auth_session_id'] ?? 0);
            if ($targetId > 0 && $targetId !== $currentId) {
                revokeSessionById($userId, $targetId);
                $_SESSION['settings_flash'] = ['type' => 'success', 'message' => 'Device session revoked.'];
            }
            header('Location: settings.php');
            exit;

        } elseif ($section === 'revoke_other_sessions') {
            $verifyPass = $_POST['verify_password'] ?? '';
            $stmt = $db->prepare('SELECT password_hash FROM users WHERE id = ? LIMIT 1');
            $stmt->execute([$userId]);
            $storedHash = (string)$stmt->fetchColumn();

            if (!password_verify($verifyPass, $storedHash)) {
                $errorMsg = 'Password verification failed. Other sessions were not revoked.';
            } else {
                $currentId = !empty($_SESSION['auth_session_id']) ? (int)$_SESSION['auth_session_id'] : null;
                $count = revokeOtherUserSessions($userId, $currentId);
                $_SESSION['settings_flash'] = ['type' => 'success', 'message' => "Signed out {$count} other device session(s)."];
                header('Location: settings.php');
                exit;
            }

        } elseif ($section === 'revoke_all_sessions') {
            $verifyPass = $_POST['verify_password'] ?? '';
            $stmt = $db->prepare('SELECT password_hash FROM users WHERE id = ? LIMIT 1');
            $stmt->execute([$userId]);
            $storedHash = (string)$stmt->fetchColumn();

            if (!password_verify($verifyPass, $storedHash)) {
                $errorMsg = 'Password verification failed. Sessions were not revoked.';
            } else {
                revokeAllUserSessions($userId);
                logoutUser();
                header('Location: login.php?logged_out=1');
                exit;
            }
        }
    }
}

$settings = getUserSettings($userId);
$activeSessions = getUserActiveSessions($userId);
$currentSessionId = (int)($_SESSION['auth_session_id'] ?? 0);
$currentDeviceInfo = parseDeviceInfo($_SERVER['HTTP_USER_AGENT'] ?? '');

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

<div class="settings-layout">
    <!-- ─── LEFT COLUMN ─── -->
    <div class="settings-col">
        <!-- 1. SALARY, TRAVEL & HOLIDAYS -->
        <section class="table-card card-padded" aria-label="Salary, travel and holiday settings">
            <div class="card-header-bar" style="border-bottom: 1px solid var(--border-color); padding-bottom: 12px; margin-bottom: 20px;">
                <h3 class="section-heading">
                    <i class="fas fa-wallet text-info" aria-hidden="true"></i> Salary, Travel &amp; Holidays
                </h3>
            </div>

            <form method="POST" action="settings.php">
                <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                <input type="hidden" name="section" value="salary_travel">

                <div class="form-grid-2">
                    <div class="form-group-custom">
                        <label for="setSalary">Monthly Salary (₹) <span class="required-mark">*</span></label>
                        <div class="input-icon-wrap">
                            <i class="fas fa-rupee-sign" aria-hidden="true"></i>
                            <input id="setSalary" type="number" step="0.01" min="0" name="salary"
                                   value="<?= e(formatNumericInput($settings['salary'] ?? 0)) ?>" required>
                        </div>
                    </div>
                    <div class="form-group-custom">
                        <label for="setSalaryDate">Salary Pay Day (1–31) <span class="required-mark">*</span></label>
                        <div class="input-icon-wrap">
                            <i class="fas fa-calendar-day" aria-hidden="true"></i>
                            <input id="setSalaryDate" type="number" step="1" min="1" max="31" name="salary_date"
                                   value="<?= (int)($settings['salary_date'] ?? 1) ?>" required>
                        </div>
                    </div>
                </div>

                <div class="form-group-custom">
                    <label for="setDailyTravel">Daily Commute / Travel Cost (₹) <span class="required-mark">*</span></label>
                    <div class="input-icon-wrap">
                        <i class="fas fa-bus" aria-hidden="true"></i>
                        <input id="setDailyTravel" type="number" step="0.01" min="0" name="daily_travel_cost"
                               value="<?= e(formatNumericInput($settings['daily_travel_cost'] ?? 0)) ?>" required>
                    </div>
                    <span class="form-hint">Multiplied automatically by working days each month.</span>
                </div>

                <div class="breakdown-divider"></div>

                <div style="font-weight: 600; font-size: 13.5px; margin-bottom: 10px; color: var(--text-primary);">
                    Holiday Calendar Rules
                </div>

                <div style="display: flex; flex-direction: column; gap: 6px; margin-bottom: 20px;">
                    <label class="checkbox-row">
                        <input type="checkbox" name="sunday_holiday" <?= !empty($settings['sunday_holiday']) ? 'checked' : '' ?>>
                        <span>All Sundays are holidays</span>
                    </label>
                    <label class="checkbox-row">
                        <input type="checkbox" name="second_saturday_holiday" <?= !empty($settings['second_saturday_holiday']) ? 'checked' : '' ?>>
                        <span>2nd Saturday of each month is a holiday</span>
                    </label>
                    <label class="checkbox-row">
                        <input type="checkbox" name="fourth_saturday_holiday" <?= !empty($settings['fourth_saturday_holiday']) ? 'checked' : '' ?>>
                        <span>4th Saturday of each month is a holiday</span>
                    </label>
                </div>

                <button type="submit" class="btn-primary-custom btn-full">
                    <i class="fas fa-save" aria-hidden="true"></i> Save Salary &amp; Travel Rules
                </button>
            </form>
        </section>

        <!-- 2. MOBILE RECHARGE PLAN -->
        <section class="table-card card-padded" aria-label="Mobile recharge settings">
            <div class="card-header-bar" style="border-bottom: 1px solid var(--border-color); padding-bottom: 12px; margin-bottom: 20px;">
                <h3 class="section-heading">
                    <i class="fas fa-mobile-alt text-primary-accent" aria-hidden="true"></i> Mobile Recharge Plan
                </h3>
            </div>

            <form method="POST" action="settings.php">
                <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                <input type="hidden" name="section" value="recharge_settings">

                <div class="form-grid-2">
                    <div class="form-group-custom">
                        <label for="setRecAmt">Plan Cost (₹)</label>
                        <div class="input-icon-wrap">
                            <i class="fas fa-rupee-sign" aria-hidden="true"></i>
                            <input id="setRecAmt" type="number" step="0.01" min="0" name="recharge_amount"
                                   value="<?= e(formatNumericInput($settings['recharge_amount'] ?? 0)) ?>" required>
                        </div>
                    </div>
                    <div class="form-group-custom">
                        <label for="setRecDays">Validity Cycle (Days)</label>
                        <div class="input-icon-wrap">
                            <i class="fas fa-history" aria-hidden="true"></i>
                            <input id="setRecDays" type="number" step="1" min="0" max="3650" name="recharge_interval_days"
                                   value="<?= (int)($settings['recharge_interval_days'] ?? 0) ?>" required>
                        </div>
                    </div>
                </div>

                <div class="form-grid-2">
                    <div class="form-group-custom">
                        <label for="setRecProvider">Provider</label>
                        <input id="setRecProvider" type="text" name="recharge_provider"
                               value="<?= e($settings['recharge_provider'] ?? '') ?>" placeholder="e.g. Jio, Airtel">
                    </div>
                    <div class="form-group-custom">
                        <label for="setRecNextDate">Next Due Date</label>
                        <input id="setRecNextDate" type="date" name="next_recharge_date"
                               value="<?= e($settings['next_recharge_date'] ?? '') ?>">
                    </div>
                </div>

                <button type="submit" class="btn-secondary-custom btn-full" style="margin-top: 4px;">
                    <i class="fas fa-save" aria-hidden="true"></i> Save Recharge Plan
                </button>
            </form>
        </section>
    </div>

    <!-- ─── RIGHT COLUMN ─── -->
    <div class="settings-col">
        <!-- 3. FINANCIAL BALANCES -->
        <section class="table-card card-padded" aria-label="Wallet and account balances">
            <div class="card-header-bar" style="border-bottom: 1px solid var(--border-color); padding-bottom: 12px; margin-bottom: 20px;">
                <h3 class="section-heading">
                    <i class="fas fa-coins text-warning" aria-hidden="true"></i> Financial Balances
                </h3>
            </div>

            <form method="POST" action="settings.php">
                <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                <input type="hidden" name="section" value="wallet_balances">

                <div class="form-group-custom">
                    <label for="setCash">Cash in Hand (₹)</label>
                    <div class="input-icon-wrap">
                        <i class="fas fa-money-bill-wave text-success" aria-hidden="true"></i>
                        <input id="setCash" type="number" step="0.01" name="current_cash"
                               value="<?= e(formatNumericInput($settings['current_cash'] ?? 0)) ?>" required>
                    </div>
                </div>

                <div class="form-group-custom">
                    <label for="setBank">Bank Account Balance (₹)</label>
                    <div class="input-icon-wrap">
                        <i class="fas fa-university text-info" aria-hidden="true"></i>
                        <input id="setBank" type="number" step="0.01" name="bank_balance"
                               value="<?= e(formatNumericInput($settings['bank_balance'] ?? 0)) ?>" required>
                    </div>
                </div>

                <div class="form-group-custom">
                    <label for="setUpi">UPI / Digital Wallets (₹)</label>
                    <div class="input-icon-wrap">
                        <i class="fas fa-mobile-alt text-primary-accent" aria-hidden="true"></i>
                        <input id="setUpi" type="number" step="0.01" name="upi_balance"
                               value="<?= e(formatNumericInput($settings['upi_balance'] ?? 0)) ?>" required>
                    </div>
                </div>

                <button type="submit" class="btn-secondary-custom btn-full">
                    <i class="fas fa-check" aria-hidden="true"></i> Update Account Balances
                </button>
            </form>
        </section>

        <!-- 4. ACCOUNT & PASSWORD SECURITY -->
        <section class="table-card card-padded" aria-label="Account and password security">
            <div class="card-header-bar" style="border-bottom: 1px solid var(--border-color); padding-bottom: 12px; margin-bottom: 20px;">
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

            <form method="POST" action="settings.php">
                <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                <input type="hidden" name="section" value="security">

                <div class="form-group-custom">
                    <label for="secCurrentPass">Current Password <span class="required-mark">*</span></label>
                    <div class="input-trailing-wrap">
                        <input id="secCurrentPass" type="password" name="current_password" required autocomplete="current-password">
                        <button type="button" class="password-toggle" aria-label="Toggle current password visibility" onclick="toggleFieldVisibility('secCurrentPass', this)">
                            <i class="fas fa-eye" aria-hidden="true"></i>
                        </button>
                    </div>
                </div>

                <div class="form-grid-2">
                    <div class="form-group-custom">
                        <label for="secNewPass">New Password <span class="required-mark">*</span></label>
                        <div class="input-trailing-wrap">
                            <input id="secNewPass" type="password" name="new_password" required minlength="6" autocomplete="new-password">
                            <button type="button" class="password-toggle" aria-label="Toggle new password visibility" onclick="toggleFieldVisibility('secNewPass', this)">
                                <i class="fas fa-eye" aria-hidden="true"></i>
                            </button>
                        </div>
                    </div>
                    <div class="form-group-custom">
                        <label for="secConfPass">Confirm Password <span class="required-mark">*</span></label>
                        <div class="input-trailing-wrap">
                            <input id="secConfPass" type="password" name="confirm_password" required minlength="6" autocomplete="new-password">
                            <button type="button" class="password-toggle" aria-label="Toggle confirm password visibility" onclick="toggleFieldVisibility('secConfPass', this)">
                                <i class="fas fa-eye" aria-hidden="true"></i>
                            </button>
                        </div>
                    </div>
                </div>

                <button type="submit" class="btn-danger-custom btn-full">
                    <i class="fas fa-key" aria-hidden="true"></i> Update Password
                </button>
            </form>

            <div class="breakdown-divider" style="margin: 20px 0;"></div>

            <!-- Active Sessions & Devices -->
            <div style="display: flex; justify-content: space-between; align-items: center; gap: 8px; margin-bottom: 12px; flex-wrap: wrap;">
                <h4 style="font-size: 14px; font-weight: 600; margin: 0; color: var(--text-primary);">
                    <i class="fas fa-laptop-house text-primary-accent" aria-hidden="true"></i> Active Sessions &amp; Devices
                </h4>
                <span class="badge-custom status-neutral"><?= count($activeSessions) + ($currentSessionId === 0 ? 1 : 0) ?> active</span>
            </div>

            <div style="display: flex; flex-direction: column; gap: 10px; margin-bottom: 14px;">
                <?php if ($currentSessionId === 0): ?>
                <div class="sub-surface-box" style="display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap;">
                    <div style="display: flex; align-items: center; gap: 10px; min-width: 0;">
                        <i class="fas fa-<?= $currentDeviceInfo['device_type'] === 'mobile' ? 'mobile-alt' : ($currentDeviceInfo['device_type'] === 'tablet' ? 'tablet-alt' : 'desktop') ?> text-primary-accent" aria-hidden="true"></i>
                        <div style="min-width: 0;">
                            <div style="font-size: 13px; font-weight: 600;">
                                <?= e($currentDeviceInfo['device_name']) ?>
                                <span class="badge-custom status-active" style="margin-left: 6px;">Current Device</span>
                            </div>
                            <div class="text-muted" style="font-size: 11.5px;">
                                <?= e(ucfirst($currentDeviceInfo['device_type'])) ?> · Temporary session (not remembered)
                            </div>
                        </div>
                    </div>
                    <span class="badge-custom status-completed">Active</span>
                </div>
                <?php endif; ?>

                <?php foreach ($activeSessions as $sess):
                    $isCurrent = ((int)$sess['id'] === $currentSessionId);
                    $devIcon = $sess['device_type'] === 'mobile' ? 'mobile-alt' : ($sess['device_type'] === 'tablet' ? 'tablet-alt' : 'desktop');
                ?>
                <div class="sub-surface-box" style="display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap;">
                    <div style="display: flex; align-items: center; gap: 10px; min-width: 0; flex: 1;">
                        <i class="fas fa-<?= e($devIcon) ?> <?= $isCurrent ? 'text-primary-accent' : 'text-muted' ?>" aria-hidden="true"></i>
                        <div style="min-width: 0;">
                            <div style="font-size: 13px; font-weight: 600;">
                                <?= e($sess['browser_name']) ?> on <?= e($sess['os_name']) ?>
                                <?php if ($isCurrent): ?>
                                <span class="badge-custom status-active" style="margin-left: 6px;">Current Device</span>
                                <?php endif; ?>
                            </div>
                            <div class="text-muted" style="font-size: 11.5px;">
                                <?= e(ucfirst($sess['device_type'])) ?> · Signed in <?= date('d M Y', strtotime($sess['created_at'])) ?> · Active <?= e(formatSecondsAgo((int)$sess['idle_seconds'])) ?>
                            </div>
                        </div>
                    </div>
                    <?php if ($isCurrent): ?>
                    <span class="badge-custom status-completed">Active</span>
                    <?php else: ?>
                    <form method="POST" action="settings.php" style="margin: 0;">
                        <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                        <input type="hidden" name="section" value="revoke_session">
                        <input type="hidden" name="session_id" value="<?= (int)$sess['id'] ?>">
                        <button type="submit" class="btn-outline-custom btn-sm-custom" title="Revoke this device">
                            Revoke
                        </button>
                    </form>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
            </div>

            <div style="display: flex; gap: 8px; flex-wrap: wrap;">
                <form method="POST" action="logout.php" style="flex: 1; min-width: 130px;">
                    <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                    <button type="submit" class="btn-secondary-custom btn-sm-custom btn-full">
                        <i class="fas fa-sign-out-alt" aria-hidden="true"></i> Log Out This Device
                    </button>
                </form>
                <?php if (count($activeSessions) > ($currentSessionId > 0 ? 1 : 0)): ?>
                <button type="button" class="btn-outline-custom btn-sm-custom" style="flex: 1; min-width: 140px;"
                        onclick="openSessionPasswordModal('revoke_other_sessions', 'Log Out Other Devices')">
                    Log Out Other Devices
                </button>
                <?php endif; ?>
                <button type="button" class="btn-danger-custom btn-sm-custom" style="flex: 1; min-width: 130px;"
                        onclick="openSessionPasswordModal('revoke_all_sessions', 'Log Out All Devices')">
                    Log Out All Devices
                </button>
            </div>
        </section>
    </div>
</div>

<script>
function toggleFieldVisibility(inputId, btn) {
    const input = document.getElementById(inputId);
    if (!input || !btn) return;
    const icon = btn.querySelector('i');
    if (input.type === 'password') {
        input.type = 'text';
        if (icon) icon.classList.replace('fa-eye', 'fa-eye-slash');
    } else {
        input.type = 'password';
        if (icon) icon.classList.replace('fa-eye-slash', 'fa-eye');
    }
}

function openSessionPasswordModal(sectionAction, title) {
    const note = sectionAction === 'revoke_all_sessions'
        ? 'This will revoke every active device session, including your current browser.'
        : 'This will sign out all other devices while keeping this browser signed in.';
    const html = `
        <form method="POST" action="settings.php">
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="section" value="${escapeHtml(sectionAction)}">
            <p class="text-muted" style="margin-bottom: 14px;">${escapeHtml(note)}</p>
            <div class="form-group-custom">
                <label for="sessVerifyPass">Confirm Current Password <span class="required-mark">*</span></label>
                <input id="sessVerifyPass" type="password" name="verify_password" required autocomplete="current-password">
            </div>
            <button type="submit" class="btn-danger-custom btn-full">
                <i class="fas fa-shield-alt" aria-hidden="true"></i> ${escapeHtml(title)}
            </button>
        </form>
    `;
    window.openModal(title, html);
}
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
