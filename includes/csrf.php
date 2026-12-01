<?php
/**
 * CSRF Token Management
 * Uses HMAC-signed double-submit tokens bound to APP_SECRET + active session,
 * preventing token mismatches across multiple tabs, session restoration, and
 * serverless container restarts.
 */

require_once __DIR__ . '/auth.php';

startSecureSession();

/**
 * Create a new HMAC-signed CSRF token (`random32hex.hmac32hex`).
 */
function createSignedCsrfToken(): string {
    $raw = bin2hex(random_bytes(16));
    $sig = substr(hash_hmac('sha256', $raw, APP_SECRET), 0, 32);
    return $raw . '.' . $sig;
}

/**
 * Validate structural integrity and HMAC signature of a CSRF token.
 */
function isValidCsrfTokenSignature(?string $token): bool {
    if (!$token || !is_string($token)) {
        return false;
    }
    $parts = explode('.', $token, 2);
    if (count($parts) !== 2) {
        return false;
    }
    [$raw, $sig] = $parts;
    if (!preg_match('/^[a-f0-9]{32}$/', $raw) || !preg_match('/^[a-f0-9]{32}$/', $sig)) {
        return false;
    }
    $expectedSig = substr(hash_hmac('sha256', $raw, APP_SECRET), 0, 32);
    return hash_equals($expectedSig, $sig);
}

/**
 * Generate or retrieve CSRF token without unnecessarily rotating across tabs.
 */
function generateCSRFToken(): string {
    startSecureSession();

    $token = null;
    if (!empty($_SESSION['csrf_token']) && isValidCsrfTokenSignature($_SESSION['csrf_token'])) {
        $token = $_SESSION['csrf_token'];
    } elseif (!empty($_COOKIE['myfinance_csrf']) && isValidCsrfTokenSignature($_COOKIE['myfinance_csrf'])) {
        $token = $_COOKIE['myfinance_csrf'];
    } else {
        $token = createSignedCsrfToken();
    }

    $_SESSION['csrf_token'] = $token;

    if (empty($_COOKIE['myfinance_csrf']) || $_COOKIE['myfinance_csrf'] !== $token) {
        if (!headers_sent()) {
            setcookie('myfinance_csrf', $token, [
                'expires'  => time() + (SESSION_LIFETIME * 30),
                'path'     => '/',
                'secure'   => isHttps(),
                'httponly' => false,
                'samesite' => 'Lax'
            ]);
        }
        $_COOKIE['myfinance_csrf'] = $token;
    }

    return $token;
}

/**
 * Get CSRF token (alias).
 */
function csrf_token(): string {
    return generateCSRFToken();
}

/**
 * Get CSRF hidden input field.
 */
function csrf_field(): string {
    return '<input type="hidden" name="csrf_token" value="' .
        htmlspecialchars(generateCSRFToken(), ENT_QUOTES, 'UTF-8') .
        '">';
}

/**
 * Validate given CSRF token against session and HMAC-signed double-submit cookie.
 */
function verify_csrf_token(?string $token): bool {
    if (!isValidCsrfTokenSignature($token)) {
        return false;
    }

    startSecureSession();

    if (!empty($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], $token)) {
        return true;
    }

    if (!empty($_COOKIE['myfinance_csrf']) && hash_equals($_COOKIE['myfinance_csrf'], $token)) {
        $_SESSION['csrf_token'] = $token;
        return true;
    }

    return false;
}

/**
 * Validate CSRF token from POST, JSON payload, or HTTP header.
 */
function validateCSRF(?array $jsonBody = null): bool {
    $token = $_POST['csrf_token']
        ?? $_SERVER['HTTP_X_CSRF_TOKEN']
        ?? ($jsonBody['csrf_token'] ?? '');
    if (empty($token) || !is_string($token)) {
        return false;
    }
    return verify_csrf_token($token);
}

/**
 * Require valid CSRF token for API requests or terminate with 403 JSON.
 */
function requireCSRF(?array $jsonBody = null): void {
    if (!validateCSRF($jsonBody)) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        die(json_encode([
            'success' => false,
            'message' => 'Security token expired. Please refresh the page and try again.'
        ]));
    }
}

/**
 * Generate a per-action idempotency token to guard against duplicate POST submissions.
 */
function generateIdempotencyKey(): string {
    return bin2hex(random_bytes(12));
}

/**
 * Consume an idempotency key once. Returns false if the exact key was already processed.
 * Empty/omitted keys return true to preserve compatibility with existing form/API callers.
 */
function consumeIdempotencyKey(?string $key): bool {
    if ($key === null || trim($key) === '') {
        return true;
    }
    $key = trim($key);
    if (!preg_match('/^[a-zA-Z0-9_-]{8,64}$/', $key)) {
        return false;
    }

    startSecureSession();
    if (!isset($_SESSION['consumed_idempotency_keys']) || !is_array($_SESSION['consumed_idempotency_keys'])) {
        $_SESSION['consumed_idempotency_keys'] = [];
    }

    if (isset($_SESSION['consumed_idempotency_keys'][$key])) {
        return false;
    }

    $_SESSION['consumed_idempotency_keys'][$key] = time();
    if (count($_SESSION['consumed_idempotency_keys']) > 50) {
        $_SESSION['consumed_idempotency_keys'] = array_slice($_SESSION['consumed_idempotency_keys'], -50, 50, true);
    }
    return true;
}
