<?php
/**
 * Login Page — Supports persistent multi-device "Keep me signed in on this device"
 */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/functions.php';

sendSecurityHeaders(true);
startSecureSession();

if (isLoggedIn()) {
    header('Location: dashboard.php');
    exit;
}

$error = '';
$info = isset($_GET['logged_out']) ? 'You have been signed out from this device.' : '';
$email = '';
$rememberChecked = AUTH_REMEMBER_DEFAULT;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $rememberChecked = isset($_POST['remember_device']);
    if (!validateCSRF()) {
        $error = 'Security token expired. Please try again.';
    } else {
        $email = trim($_POST['email'] ?? '');
        $password = $_POST['password'] ?? '';

        if (empty($email) || empty($password)) {
            $error = 'Please fill in all fields.';
        } elseif (!isValidEmail($email)) {
            $error = 'Please enter a valid email address.';
        } else {
            try {
                $result = loginUser($email, $password, $rememberChecked);
                if ($result['success']) {
                    header('Location: dashboard.php');
                    exit;
                }
                $error = $result['message'];
            } catch (PDOException $e) {
                error_log(sprintf(
                    'MyFinance login DB failure [SQLSTATE=%s driver=%s]: %s',
                    (string)$e->getCode(),
                    (string)($e->errorInfo[1] ?? 'none'),
                    $e->getMessage()
                ));
                $error = 'Authentication service is temporarily unavailable due to a database issue. Please try again shortly.';
            } catch (Throwable $e) {
                error_log(sprintf(
                    'MyFinance login unexpected error [%s in %s:%d]: %s',
                    get_class($e),
                    basename($e->getFile()),
                    (int)$e->getLine(),
                    $e->getMessage()
                ));
                $error = 'Unable to sign in right now due to a temporary server issue. Please try again shortly.';
            }
        }
    }
}

$csrfToken = generateCSRFToken();
?>
<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Login — <?= APP_NAME ?></title>
    <script>
        (function() {
            try {
                var saved = localStorage.getItem('myfinance_theme');
                if (saved === 'dark' || saved === 'light') {
                    document.documentElement.setAttribute('data-theme', saved);
                }
            } catch (e) {}
        })();
    </script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
    <link href="<?= e(assetUrl('assets/css/style.css')) ?>" rel="stylesheet">
</head>
<body class="auth-page">
    <main class="auth-container">
        <div class="auth-card">
            <div class="auth-header">
                <div class="auth-logo" aria-hidden="true">
                    <i class="fas fa-chart-pie"></i>
                </div>
                <h1><?= APP_NAME ?></h1>
                <p>Sign in to your personal finance workspace</p>
            </div>

            <?php if ($info && !$error): ?>
            <div class="alert-custom alert-success" role="status">
                <i class="fas fa-check-circle" aria-hidden="true"></i>
                <span><?= e($info) ?></span>
            </div>
            <?php endif; ?>

            <?php if ($error): ?>
            <div class="alert-custom alert-danger" role="alert">
                <i class="fas fa-exclamation-circle" aria-hidden="true"></i>
                <span><?= e($error) ?></span>
            </div>
            <?php endif; ?>

            <form method="POST" action="" id="loginForm">
                <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">

                <div class="form-group-custom">
                    <label for="email">Email Address <span class="required-mark">*</span></label>
                    <div class="input-icon-wrap">
                        <i class="fas fa-envelope" aria-hidden="true"></i>
                        <input type="email" id="email" name="email"
                               value="<?= e($email) ?>"
                               placeholder="you@example.com" required
                               autocomplete="email">
                    </div>
                </div>

                <div class="form-group-custom">
                    <label for="password">Password <span class="required-mark">*</span></label>
                    <div class="input-icon-wrap has-trailing">
                        <i class="fas fa-lock" aria-hidden="true"></i>
                        <input type="password" id="password" name="password"
                               placeholder="Enter your password" required
                               autocomplete="current-password">
                        <button type="button" class="password-toggle" id="togglePwdBtn"
                                aria-label="Show password" aria-pressed="false" onclick="togglePassword()">
                            <i class="fas fa-eye" aria-hidden="true"></i>
                        </button>
                    </div>
                </div>

                <div class="form-group-custom">
                    <label class="checkbox-row" for="rememberDevice">
                        <input type="checkbox" id="rememberDevice" name="remember_device" value="1" <?= $rememberChecked ? 'checked' : '' ?>>
                        <span>Keep me signed in on this device</span>
                    </label>
                </div>

                <button type="submit" class="btn-primary-custom btn-full">
                    <i class="fas fa-sign-in-alt" aria-hidden="true"></i> Sign In
                </button>
            </form>

            <div class="auth-footer">
                <p>Don't have an account? <a href="register.php">Create Account</a></p>
            </div>

            <?php if (APP_ENV !== 'production'): ?>
            <div class="demo-credentials">
                <p><strong>Demo Account (Local):</strong></p>
                <p>Email: demo@myfinance.app · Password: demo123</p>
            </div>
            <?php endif; ?>
        </div>
    </main>

    <script>
        function togglePassword() {
            const p = document.getElementById('password');
            const btn = document.getElementById('togglePwdBtn');
            const icon = btn.querySelector('i');
            if (p.type === 'password') {
                p.type = 'text';
                icon.classList.replace('fa-eye', 'fa-eye-slash');
                btn.setAttribute('aria-label', 'Hide password');
                btn.setAttribute('aria-pressed', 'true');
            } else {
                p.type = 'password';
                icon.classList.replace('fa-eye-slash', 'fa-eye');
                btn.setAttribute('aria-label', 'Show password');
                btn.setAttribute('aria-pressed', 'false');
            }
        }
    </script>
</body>
</html>
