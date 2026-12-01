<?php
/**
 * CSRF Token Management
 * Session Token + Double-Submit Cookie pattern for stateless/serverless compatibility.
 */

require_once __DIR__ . '/auth.php';

startSecureSession();

/**
 * Generate or retrieve CSRF token.
 */
function generateCSRFToken(): string {
    startSecureSession();

    if (!empty($_SESSION['csrf_token'])) {
        $token = $_SESSION['csrf_token'];
    } elseif (!empty($_COOKIE['myfinance_csrf']) && preg_match('/^[a-f0-9]{64}$/', $_COOKIE['myfinance_csrf'])) {
        $token = $_COOKIE['myfinance_csrf'];
    } else {
        $token = bin2hex(random_bytes(32));
    }

    $_SESSION['csrf_token'] = $token;

    if (empty($_COOKIE['myfinance_csrf']) || $_COOKIE['myfinance_csrf'] !== $token) {
        if (!headers_sent()) {
            setcookie('myfinance_csrf', $token, [
                'expires'  => time() + 86400,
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
 * Validate given CSRF token.
 */
function verify_csrf_token(?string $token): bool {
    if (!$token) {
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
