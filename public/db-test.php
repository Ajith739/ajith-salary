<?php
/**
 * Database Connection & Environment Diagnostic Page
 * Restricted to local/debug environments and authenticated sessions only.
 */
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/auth.php';

sendSecurityHeaders(true);
startSecureSession();

if (APP_ENV === 'production' && !APP_DEBUG) {
    http_response_code(404);
    exit('Not found.');
}

if (!APP_DEBUG && !isLoggedIn()) {
    http_response_code(403);
    exit('Authentication required.');
}

$connected = false;
$error = '';
$serverInfo = '';
$tables = [];
$usersCount = 0;

try {
    $db = getDB();
    $connected = true;
    $serverInfo = (string)$db->getAttribute(PDO::ATTR_SERVER_VERSION);

    $stmt = $db->query("SHOW TABLES");
    $tables = $stmt->fetchAll(PDO::FETCH_COLUMN);

    if (in_array('users', $tables, true)) {
        $uStmt = $db->query("SELECT COUNT(*) FROM users");
        $usersCount = (int)$uStmt->fetchColumn();
    }
} catch (Throwable $e) {
    $error = APP_DEBUG ? $e->getMessage() : 'Connection failed. Check server logs.';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Database Diagnostic — <?= htmlspecialchars(APP_NAME, ENT_QUOTES, 'UTF-8') ?></title>
    <style>
        body { font-family: system-ui, -apple-system, sans-serif; background: #0b1120; color: #f1f5f9; margin: 0; padding: 32px 16px; display: flex; justify-content: center; }
        .diag-card { background: #111827; max-width: 640px; width: 100%; border-radius: 12px; border: 1px solid #283548; padding: 28px; }
        h1 { margin-top: 0; font-size: 1.25rem; display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; }
        .badge { font-size: 0.8rem; padding: 4px 10px; border-radius: 999px; font-weight: 600; }
        .badge-success { background: rgba(5, 150, 105, 0.2); color: #34d399; border: 1px solid #059669; }
        .badge-error { background: rgba(220, 38, 38, 0.2); color: #f87171; border: 1px solid #dc2626; }
        table { width: 100%; border-collapse: collapse; margin: 16px 0; font-size: 0.875rem; }
        th, td { text-align: left; padding: 10px 12px; border-bottom: 1px solid #283548; }
        th { color: #94a3b8; font-weight: 500; width: 35%; }
        td { color: #e2e8f0; }
        .btn { display: inline-block; background: #4f46e5; color: #fff; text-decoration: none; padding: 10px 16px; border-radius: 8px; font-weight: 600; margin-top: 12px; font-size: 0.875rem; }
        .tables-list { display: flex; flex-wrap: wrap; gap: 6px; }
        .tbl-tag { background: #1e293b; padding: 3px 8px; border-radius: 4px; font-size: 0.78rem; border: 1px solid #283548; color: #93c5fd; }
    </style>
</head>
<body>
    <div class="diag-card">
        <h1>
            <span><?= htmlspecialchars(APP_NAME, ENT_QUOTES, 'UTF-8') ?> Diagnostic (Local)</span>
            <?php if ($connected): ?>
                <span class="badge badge-success">Connected</span>
            <?php else: ?>
                <span class="badge badge-error">Connection Failed</span>
            <?php endif; ?>
        </h1>

        <table>
            <tr><th>Environment</th><td><?= htmlspecialchars(APP_ENV, ENT_QUOTES, 'UTF-8') ?></td></tr>
            <tr><th>SSL Mode</th><td><?= DB_SSL ? 'Enabled' : 'Disabled' ?></td></tr>
            <?php if ($connected): ?>
            <tr><th>MySQL Version</th><td><?= htmlspecialchars($serverInfo, ENT_QUOTES, 'UTF-8') ?></td></tr>
            <tr>
                <th>Tables (<?= count($tables) ?>)</th>
                <td>
                    <?php if (empty($tables)): ?>
                        <span style="color:#f87171;">None found. Import database/schema.sql.</span>
                    <?php else: ?>
                        <div class="tables-list">
                            <?php foreach ($tables as $tbl): ?>
                                <span class="tbl-tag"><?= htmlspecialchars($tbl, ENT_QUOTES, 'UTF-8') ?></span>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </td>
            </tr>
            <tr><th>Registered Users</th><td><?= $usersCount ?></td></tr>
            <?php endif; ?>
        </table>

        <?php if (!$connected): ?>
            <div style="background: rgba(220,38,38,0.1); border: 1px solid #dc2626; border-radius: 8px; padding: 12px; margin: 12px 0; font-size: 0.85rem; color: #fca5a5;">
                <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
            </div>
        <?php endif; ?>

        <a href="login.php" class="btn">Go to Login</a>
    </div>
</body>
</html>
