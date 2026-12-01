<?php
/**
 * Logout Endpoint — Protected POST + CSRF revocation of current device session
 */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/functions.php';

sendSecurityHeaders(true);
startSecureSession();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRF()) {
        http_response_code(403);
        exit('Invalid security token. Please go back and try signing out again.');
    }
    logoutUser();
    header('Location: login.php?logged_out=1');
    exit;
}

if (!isLoggedIn()) {
    header('Location: login.php');
    exit;
}

$csrfToken = generateCSRFToken();
?>
<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sign Out — <?= APP_NAME ?></title>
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
    <link href="<?= e(assetUrl('assets/css/style.css')) ?>" rel="stylesheet">
</head>
<body class="auth-page">
    <main class="auth-container">
        <div class="auth-card" style="text-align: center;">
            <div class="auth-header" style="margin-bottom: 18px;">
                <h1 style="font-size: 20px;">Sign out of this device?</h1>
                <p>Other signed-in devices will remain active.</p>
            </div>
            <form method="POST" action="logout.php" style="display: flex; gap: 12px; justify-content: center;">
                <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                <a href="dashboard.php" class="btn-secondary-custom" style="flex: 1;">Cancel</a>
                <button type="submit" class="btn-danger-custom" style="flex: 1;">Sign Out</button>
            </form>
        </div>
    </main>
</body>
</html>
