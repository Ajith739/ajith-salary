<?php
/**
 * Database Configuration — PDO Connection
 * Reads configuration exclusively from environment variables (.env for local dev).
 * Supports TLS/SSL certificate verification for cloud MySQL providers.
 */

require_once __DIR__ . '/app.php';

if (!defined('DB_HOST')) {
    $defaultHost = APP_ENV === 'production' ? '' : '127.0.0.1';
    define('DB_HOST', (string)envValue('DB_HOST', $defaultHost));
}
if (!defined('DB_PORT')) {
    define('DB_PORT', (int)envValue('DB_PORT', '3306'));
}
if (!defined('DB_NAME')) {
    $defaultDb = APP_ENV === 'production' ? '' : 'myfinance';
    define('DB_NAME', (string)envValue('DB_NAME', $defaultDb));
}
if (!defined('DB_USER')) {
    $defaultUser = APP_ENV === 'production' ? '' : 'root';
    define('DB_USER', (string)envValue('DB_USER', $defaultUser));
}
if (!defined('DB_PASS')) {
    $pw = envValue('DB_PASSWORD', null, true);
    if ($pw === null) {
        $pw = envValue('DB_PASS', '', true);
    }
    define('DB_PASS', (string)$pw);
}
if (!defined('DB_CHARSET')) {
    define('DB_CHARSET', 'utf8mb4');
}
if (!defined('DB_SSL')) {
    $sslVal = strtolower((string)envValue('DB_SSL', 'false'));
    define('DB_SSL', in_array($sslVal, ['1', 'true', 'yes', 'on'], true));
}
if (!defined('DB_SSL_CA')) {
    define('DB_SSL_CA', (string)envValue('DB_SSL_CA', ''));
}
if (!defined('DB_SSL_VERIFY')) {
    $verifyVal = strtolower((string)envValue('DB_SSL_VERIFY', 'true'));
    define('DB_SSL_VERIFY', !in_array($verifyVal, ['0', 'false', 'no', 'off'], true));
}

/**
 * Get PDO database connection (singleton per request).
 */
function getDB(bool $throwOnError = false): PDO {
    static $pdo = null;

    if ($pdo !== null) {
        return $pdo;
    }

    if (DB_HOST === '' || DB_NAME === '' || DB_USER === '') {
        error_log('Database configuration incomplete: missing DB_HOST, DB_NAME, or DB_USER.');
        if ($throwOnError || (defined('DB_THROW_ON_ERROR') && DB_THROW_ON_ERROR)) {
            throw new RuntimeException('Database configuration is incomplete.');
        }
        renderDatabaseErrorResponse('Database configuration is incomplete.');
    }

    $dsn = null;
    $isLocalhost = (DB_HOST === 'localhost' || DB_HOST === '127.0.0.1');

    if (APP_ENV !== 'production' && $isLocalhost) {
        $socketPaths = [
            '/Applications/XAMPP/xamppfiles/var/mysql/mysql.sock',
            '/tmp/mysql.sock',
            '/var/mysql/mysql.sock',
            '/var/run/mysqld/mysqld.sock'
        ];
        foreach ($socketPaths as $sp) {
            if (file_exists($sp)) {
                $dsn = sprintf('mysql:unix_socket=%s;dbname=%s;charset=%s', $sp, DB_NAME, DB_CHARSET);
                break;
            }
        }
    }

    if (!$dsn) {
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', DB_HOST, DB_PORT, DB_NAME, DB_CHARSET);
    }

    $options = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
        PDO::ATTR_TIMEOUT            => (int)(envValue('DB_TIMEOUT', '5')),
        PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci"
    ];

    if (DB_SSL) {
        if (DB_SSL_CA !== '' && defined('PDO::MYSQL_ATTR_SSL_CA')) {
            $caRaw = str_replace('\n', "\n", trim(DB_SSL_CA));
            if (strpos($caRaw, 'BEGIN CERTIFICATE') !== false) {
                $tmpCa = rtrim(sys_get_temp_dir(), '/\\') . '/myfinance-db-ca-' . substr(hash('sha256', $caRaw), 0, 12) . '.pem';
                if (!is_file($tmpCa)) {
                    @file_put_contents($tmpCa, $caRaw . "\n", LOCK_EX);
                }
                if (is_file($tmpCa)) {
                    $options[PDO::MYSQL_ATTR_SSL_CA] = $tmpCa;
                }
            } else {
                $caPath = $caRaw;
                if (!is_file($caPath) && is_file(ROOT_PATH . '/' . ltrim($caPath, '/'))) {
                    $caPath = ROOT_PATH . '/' . ltrim($caPath, '/');
                }
                $options[PDO::MYSQL_ATTR_SSL_CA] = $caPath;
            }
        }
        if (defined('PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT')) {
            $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = DB_SSL_VERIFY;
        }
    }

    try {
        $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
    } catch (PDOException $e) {
        error_log('Database connection failed [' . DB_HOST . ':' . DB_PORT . ']: ' . $e->getMessage());
        if ($throwOnError || (defined('DB_THROW_ON_ERROR') && DB_THROW_ON_ERROR)) {
            throw $e;
        }
        renderDatabaseErrorResponse(APP_DEBUG ? $e->getMessage() : null);
    }

    return $pdo;
}

/**
 * Render a safe database error response without exposing credentials or internal details in production.
 */
function renderDatabaseErrorResponse(?string $debugDetail = null): void {
    $isApi = (strpos($_SERVER['REQUEST_URI'] ?? '', '/api/') !== false)
        || (isset($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false);

    if (!headers_sent()) {
        http_response_code(503);
    }

    if ($isApi) {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
        }
        $payload = [
            'success' => false,
            'message' => 'Service temporarily unavailable. Please try again later.'
        ];
        if (APP_DEBUG && $debugDetail) {
            $payload['debug'] = $debugDetail;
        }
        die(json_encode($payload));
    }

    $debugHtml = '';
    if (APP_DEBUG && $debugDetail) {
        $debugHtml = '<div class="err-detail">' . htmlspecialchars($debugDetail, ENT_QUOTES, 'UTF-8') . '</div>';
    }

    die('<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Service Unavailable — MyFinance</title>
    <style>
        body { font-family: system-ui, -apple-system, sans-serif; background: #0b1120; color: #f1f5f9; display: flex; align-items: center; justify-content: center; min-height: 100vh; margin: 0; padding: 20px; box-sizing: border-box; }
        .card { background: #111827; padding: 32px; border-radius: 12px; max-width: 480px; width: 100%; border: 1px solid #283548; }
        h1 { color: #f87171; margin: 0 0 10px 0; font-size: 1.25rem; }
        p { color: #94a3b8; line-height: 1.6; font-size: 0.92rem; margin: 0 0 16px 0; }
        .err-detail { background: #0b1120; color: #fca5a5; padding: 12px; border-radius: 8px; font-family: monospace; font-size: 0.8rem; word-break: break-all; margin-top: 12px; border: 1px solid rgba(220,38,38,0.35); }
        a { display: inline-block; background: #4f46e5; color: #fff; text-decoration: none; padding: 10px 16px; border-radius: 8px; font-weight: 600; font-size: 0.875rem; }
    </style>
</head>
<body>
    <div class="card">
        <h1>Database Service Unavailable</h1>
        <p>Unable to reach the database at the moment. Please verify your environment configuration or try again shortly.</p>
        <a href="login.php">Retry</a>
        ' . $debugHtml . '
    </div>
</body>
</html>');
}
