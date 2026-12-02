<?php
/**
 * Application Configuration Constants & Bootstrap
 */

if (!defined('ROOT_PATH')) {
    define('ROOT_PATH', dirname(__DIR__));
}

/**
 * Load environment variables from .env if present (without overwriting existing env vars).
 */
if (!function_exists('loadEnvFile')) {
    function loadEnvFile(string $path): void {
        if (!is_file($path) || !is_readable($path)) {
            return;
        }
        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return;
        }
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }
            $eqPos = strpos($trimmed, '=');
            if ($eqPos === false) {
                continue;
            }
            $key = trim(substr($trimmed, 0, $eqPos));
            $val = trim(substr($trimmed, $eqPos + 1));
            if ($key === '') {
                continue;
            }
            if ((str_starts_with($val, '"') && str_ends_with($val, '"')) ||
                (str_starts_with($val, "'") && str_ends_with($val, "'"))) {
                $val = substr($val, 1, -1);
            }
            if (getenv($key) === false && !array_key_exists($key, $_ENV)) {
                putenv("{$key}={$val}");
                $_ENV[$key] = $val;
            }
        }
    }
}

loadEnvFile(ROOT_PATH . '/.env.local');
loadEnvFile(ROOT_PATH . '/.env');

if (!function_exists('envValue')) {
    function envValue(string $key, ?string $default = null, bool $allowEmpty = false): ?string {
        $val = getenv($key);
        if ($val !== false && ($allowEmpty || $val !== '')) {
            return $val;
        }
        if (array_key_exists($key, $_ENV) && ($allowEmpty || $_ENV[$key] !== '')) {
            return (string)$_ENV[$key];
        }
        if (array_key_exists($key, $_SERVER) && ($allowEmpty || $_SERVER[$key] !== '')) {
            return (string)$_SERVER[$key];
        }
        return $default;
    }
}

define('APP_NAME', 'MyFinance');
define('APP_VERSION', '2.0.0');
define('APP_ENV', strtolower((string)envValue('APP_ENV', 'production')));
define('APP_DEBUG', in_array(strtolower((string)envValue('APP_DEBUG', 'false')), ['1', 'true', 'yes', 'on'], true) && APP_ENV !== 'production');
define('APP_URL', (string)envValue('APP_URL', ''));
define('APP_CURRENCY', '₹');
define('APP_TIMEZONE', 'Asia/Kolkata');

// Session settings
define('SESSION_LIFETIME', 86400); // 24 hours
define('SESSION_NAME', 'myfinance_session');

// Persistent multi-device authentication settings
define('AUTH_REMEMBER_DEFAULT', !in_array(strtolower((string)envValue('AUTH_REMEMBER_DEFAULT', 'true')), ['0', 'false', 'no', 'off'], true));
define('AUTH_REMEMBER_DAYS', max(1, (int)envValue('AUTH_REMEMBER_DAYS', '180')));
define('AUTH_IDLE_EXPIRY_DAYS', max(1, (int)envValue('AUTH_IDLE_EXPIRY_DAYS', '90')));
define('AUTH_ABSOLUTE_EXPIRY_DAYS', max(1, (int)envValue('AUTH_ABSOLUTE_EXPIRY_DAYS', '365')));
define('AUTH_TOKEN_ROTATION_DAYS', max(1, (int)envValue('AUTH_TOKEN_ROTATION_DAYS', '7')));
define('AUTH_ACTIVITY_THROTTLE_SECONDS', max(60, (int)envValue('AUTH_ACTIVITY_THROTTLE_SECONDS', '900')));
define('TRUST_PROXY', in_array(strtolower((string)envValue('TRUST_PROXY', '')), ['1', 'true', 'yes', 'on'], true)
    || envValue('VERCEL') !== null
    || envValue('VERCEL_ENV') !== null
    || envValue('VERCEL_URL') !== null);

// Security Secret Key (must be set via APP_SECRET env var in production)
$_appSecret = envValue('APP_SECRET');
if (!$_appSecret) {
    if (APP_ENV === 'production') {
        error_log('Security Warning: APP_SECRET environment variable is not set.');
    }
    $_appSecret = hash('sha256', (envValue('DB_PASSWORD', '') ?? '') . '|' . (envValue('DB_HOST', '') ?? '') . '|' . ROOT_PATH);
}
define('APP_SECRET', $_appSecret);
unset($_appSecret);

// Paths
define('CONFIG_PATH', ROOT_PATH . '/config');
define('INCLUDES_PATH', ROOT_PATH . '/includes');
define('PUBLIC_PATH', ROOT_PATH . '/public');
define('ASSETS_PATH', PUBLIC_PATH . '/assets');

// Set timezone
date_default_timezone_set(APP_TIMEZONE);

// Error reporting
ini_set('display_errors', APP_DEBUG ? '1' : '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

/**
 * Send standard security and cache-control headers.
 */
function sendSecurityHeaders(bool $noCache = true): void {
    if (headers_sent()) {
        return;
    }
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    if ($noCache) {
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private');
        header('Pragma: no-cache');
        header('Expires: 0');
    }
}

// Production-safe global exception handler
set_exception_handler(function (Throwable $e) {
    error_log('Uncaught Exception: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    $isApi = (strpos($_SERVER['REQUEST_URI'] ?? '', '/api/') !== false)
        || (isset($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false);

    if (!headers_sent()) {
        http_response_code(500);
    }

    if ($isApi) {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
        }
        $payload = ['success' => false, 'message' => 'An unexpected server error occurred. Please try again.'];
        if (APP_DEBUG) {
            $payload['debug'] = $e->getMessage();
        }
        echo json_encode($payload);
        exit;
    }

    $detailHtml = '';
    if (APP_DEBUG) {
        $detailHtml = '<p style="color:#cbd5e1;font-size:0.875rem;"><strong>Detail:</strong> <code>'
            . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . '</code> ('
            . htmlspecialchars(basename($e->getFile()), ENT_QUOTES, 'UTF-8') . ':' . (int)$e->getLine() . ')</p>';
    }

    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>Service Unavailable — MyFinance</title>'
        . '<meta name="viewport" content="width=device-width, initial-scale=1.0">'
        . '<style>body{font-family:system-ui,-apple-system,sans-serif;background:#0b1120;color:#f1f5f9;padding:24px;display:flex;justify-content:center;align-items:center;min-height:100vh;margin:0;box-sizing:border-box;}'
        . '.card{background:#111827;padding:32px;border-radius:12px;border:1px solid #283548;max-width:480px;width:100%;}'
        . 'h1{font-size:1.25rem;margin:0 0 8px 0;color:#f87171;}p{color:#94a3b8;font-size:0.9rem;line-height:1.5;margin:0 0 16px 0;}'
        . 'code{background:#1e293b;color:#93c5fd;padding:2px 6px;border-radius:4px;font-size:0.82rem;word-break:break-all;}'
        . 'a{display:inline-block;background:#4f46e5;color:#fff;text-decoration:none;padding:10px 16px;border-radius:8px;font-weight:600;font-size:0.875rem;}</style></head>'
        . '<body><div class="card"><h1>Something went wrong</h1>'
        . '<p>We encountered a temporary error while processing your request. Please try again in a moment.</p>'
        . $detailHtml
        . '<a href="dashboard.php">Return to Dashboard</a></div></body></html>';
    exit;
});
