<?php
/**
 * Registration Page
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
$name = '';
$email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRF()) {
        $error = 'Security token expired. Please try again.';
    } else {
        $name = sanitize($_POST['name'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $password = $_POST['password'] ?? '';
        $confirm = $_POST['confirm_password'] ?? '';

        if (empty($name) || empty($email) || empty($password)) {
            $error = 'All fields are required.';
        } elseif (!isValidEmail($email)) {
            $error = 'Please enter a valid email address.';
        } elseif (strlen($password) < 6) {
            $error = 'Password must be at least 6 characters.';
        } elseif ($password !== $confirm) {
            $error = 'Passwords do not match.';
        } else {
            try {
                $result = registerUser($name, $email, $password);
                if ($result['success']) {
                    loginUser($email, $password, AUTH_REMEMBER_DEFAULT);
                    header('Location: dashboard.php');
                    exit;
                }
                $error = $result['message'];
            } catch (PDOException $e) {
                error_log(sprintf(
                    'MyFinance register DB failure [SQLSTATE=%s driver=%s]: %s',
                    (string)$e->getCode(),
                    (string)($e->errorInfo[1] ?? 'none'),
                    $e->getMessage()
                ));
                $error = 'Registration service is temporarily unavailable due to a database issue. Please try again shortly.';
            } catch (Throwable $e) {
                error_log(sprintf(
                    'MyFinance register unexpected error [%s in %s:%d]: %s',
                    get_class($e),
                    basename($e->getFile()),
                    (int)$e->getLine(),
                    $e->getMessage()
                ));
                $error = 'Unable to create your account right now. Please try again shortly.';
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
    <title>Register — <?= APP_NAME ?></title>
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
                <div class="auth-logo" aria-hidden="true"><i class="fas fa-chart-pie"></i></div>
                <h1>Create Account</h1>
                <p>Start managing your personal finances</p>
            </div>

            <?php if ($error): ?>
            <div class="alert-custom alert-danger" role="alert">
                <i class="fas fa-exclamation-circle" aria-hidden="true"></i>
                <span><?= e($error) ?></span>
            </div>
            <?php endif; ?>

            <form method="POST" action="">
                <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">

                <div class="form-group-custom">
                    <label for="name">Full Name <span class="required-mark">*</span></label>
                    <div class="input-icon-wrap">
                        <i class="fas fa-user" aria-hidden="true"></i>
                        <input type="text" id="name" name="name" value="<?= e($name) ?>" placeholder="Your full name" required autocomplete="name">
                    </div>
                </div>

                <div class="form-group-custom">
                    <label for="email">Email Address <span class="required-mark">*</span></label>
                    <div class="input-icon-wrap">
                        <i class="fas fa-envelope" aria-hidden="true"></i>
                        <input type="email" id="email" name="email" value="<?= e($email) ?>" placeholder="you@example.com" required autocomplete="email">
                    </div>
                </div>

                <div class="form-group-custom">
                    <label for="password">Password <span class="required-mark">*</span></label>
                    <div class="input-icon-wrap has-trailing">
                        <i class="fas fa-lock" aria-hidden="true"></i>
                        <input type="password" id="password" name="password" placeholder="Min. 6 characters" required minlength="6" autocomplete="new-password">
                        <button type="button" class="password-toggle" id="togglePwdBtn"
                                aria-label="Show password" aria-pressed="false" onclick="toggleRegPassword()">
                            <i class="fas fa-eye" aria-hidden="true"></i>
                        </button>
                    </div>
                </div>

                <div class="form-group-custom">
                    <label for="confirm_password">Confirm Password <span class="required-mark">*</span></label>
                    <div class="input-icon-wrap">
                        <i class="fas fa-lock" aria-hidden="true"></i>
                        <input type="password" id="confirm_password" name="confirm_password" placeholder="Repeat password" required minlength="6" autocomplete="new-password">
                    </div>
                </div>

                <button type="submit" class="btn-primary-custom btn-full">
                    <i class="fas fa-user-plus" aria-hidden="true"></i> Create Account
                </button>
            </form>

            <div class="auth-footer">
                <p>Already have an account? <a href="login.php">Sign In</a></p>
            </div>
        </div>
    </main>

    <script>
        function toggleRegPassword() {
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
