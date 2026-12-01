<?php
/**
 * Entry point — redirect to dashboard or login (503 on transient DB failure)
 */
require_once __DIR__ . '/../includes/auth.php';
sendSecurityHeaders(true);
startSecureSession();

if (isLoggedIn()) {
    header('Location: dashboard.php');
} elseif (isAuthDbUnavailable()) {
    renderDatabaseErrorResponse(null);
} else {
    header('Location: login.php');
}
exit;
