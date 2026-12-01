<?php
/**
 * Authentication & Persistent Multi-Device Session Engine
 *
 * Uses short-lived PHP sessions paired with DB-backed opaque selector+validator
 * persistent device tokens (`user_sessions`) supporting simultaneous multi-device
 * login, atomic token rotation with concurrency grace window, throttled activity
 * tracking, and per-device revocation.
 */

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/database.php';

$GLOBALS['__auth_user_cache'] = [];
$GLOBALS['__auth_db_unavailable'] = false;

/**
 * Detect whether current request arrived over HTTPS.
 * Forwarded proto headers are only trusted behind configured proxies or in production.
 */
function isHttps(): bool {
    if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') {
        return true;
    }
    if (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443) {
        return true;
    }
    if (TRUST_PROXY || APP_ENV === 'production') {
        $fwdProto = (string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '');
        if ($fwdProto !== '') {
            $first = strtolower(trim(explode(',', $fwdProto)[0]));
            if ($first === 'https') {
                return true;
            }
        }
    }
    return false;
}

/**
 * Start secure PHP session (session-only cookie when not remembered).
 */
function startSecureSession(int $cookieLifetime = SESSION_LIFETIME): void {
    if (session_status() === PHP_SESSION_NONE) {
        session_name(SESSION_NAME);
        session_set_cookie_params([
            'lifetime' => $cookieLifetime,
            'path'     => '/',
            'secure'   => isHttps(),
            'httponly' => true,
            'samesite' => 'Lax'
        ]);
        session_start();
    }
}

/**
 * Parse lightweight device metadata from User-Agent without external APIs or fingerprinting.
 */
function parseDeviceInfo(?string $ua): array {
    $ua = trim((string)($ua ?? ''));
    $browser = 'Browser';
    if (stripos($ua, 'Edg/') !== false || stripos($ua, 'Edge/') !== false) $browser = 'Edge';
    elseif (stripos($ua, 'OPR/') !== false || stripos($ua, 'Opera') !== false) $browser = 'Opera';
    elseif (stripos($ua, 'SamsungBrowser') !== false) $browser = 'Samsung Internet';
    elseif (stripos($ua, 'Chrome/') !== false && stripos($ua, 'Chromium') === false) $browser = 'Chrome';
    elseif (stripos($ua, 'Firefox/') !== false) $browser = 'Firefox';
    elseif (stripos($ua, 'Safari/') !== false && stripos($ua, 'Chrome') === false) $browser = 'Safari';
    elseif (stripos($ua, 'curl') !== false) $browser = 'CLI / cURL';

    $os = 'Unknown OS';
    $type = 'desktop';
    if (stripos($ua, 'iPhone') !== false) { $os = 'iOS'; $type = 'mobile'; }
    elseif (stripos($ua, 'iPad') !== false) { $os = 'iPadOS'; $type = 'tablet'; }
    elseif (stripos($ua, 'Android') !== false) {
        $os = 'Android';
        $type = (stripos($ua, 'Mobile') !== false) ? 'mobile' : 'tablet';
    }
    elseif (stripos($ua, 'Windows') !== false) { $os = 'Windows'; $type = 'desktop'; }
    elseif (stripos($ua, 'Macintosh') !== false || stripos($ua, 'Mac OS') !== false) { $os = 'macOS'; $type = 'desktop'; }
    elseif (stripos($ua, 'CrOS') !== false) { $os = 'ChromeOS'; $type = 'desktop'; }
    elseif (stripos($ua, 'Linux') !== false) { $os = 'Linux'; $type = 'desktop'; }
    elseif ($ua === '') { $type = 'other'; }

    return [
        'browser_name' => $browser,
        'os_name'      => $os,
        'device_type'  => $type,
        'device_name'  => $browser . ' on ' . $os,
        'user_agent'   => substr($ua, 0, 500)
    ];
}

/**
 * Write opaque authentication cookie (`selector.validator`).
 * Contains zero user ID, email, or personal information.
 */
function setOpaqueAuthCookie(string $selector, string $validator, int $expiresAtTs): void {
    $val = $selector . '.' . $validator;
    if (!headers_sent()) {
        setcookie('myfinance_auth', $val, [
            'expires'  => $expiresAtTs,
            'path'     => '/',
            'secure'   => isHttps(),
            'httponly' => true,
            'samesite' => 'Lax'
        ]);
    }
    $_COOKIE['myfinance_auth'] = $val;
}

/**
 * Clear persistent auth cookie with consistent attributes.
 */
function clearAuthCookie(): void {
    if (!headers_sent()) {
        setcookie('myfinance_auth', '', [
            'expires'  => time() - 86400,
            'path'     => '/',
            'secure'   => isHttps(),
            'httponly' => true,
            'samesite' => 'Lax'
        ]);
    }
    unset($_COOKIE['myfinance_auth']);
}

/**
 * Create a new DB-backed persistent device session and set opaque auth cookie.
 */
function createPersistentSession(int $userId): ?int {
    $db = getDB();
    $selector = bin2hex(random_bytes(12));   // 24 hex chars (96 bits)
    $validator = bin2hex(random_bytes(32));  // 64 hex chars (256 bits)
    $tokenHash = hash('sha256', $validator);

    $device = parseDeviceInfo($_SERVER['HTTP_USER_AGENT'] ?? '');
    $idleSeconds = min(AUTH_IDLE_EXPIRY_DAYS, AUTH_ABSOLUTE_EXPIRY_DAYS) * 86400;
    $absSeconds = AUTH_ABSOLUTE_EXPIRY_DAYS * 86400;
    $cookieSeconds = min(AUTH_REMEMBER_DAYS, AUTH_ABSOLUTE_EXPIRY_DAYS) * 86400;

    $stmt = $db->prepare(
        'INSERT INTO user_sessions
         (user_id, selector, token_hash, device_name, browser_name, os_name, device_type, user_agent,
          created_at, last_activity_at, last_rotated_at, idle_expires_at, expires_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW(), NOW(),
                 DATE_ADD(NOW(), INTERVAL ? SECOND), DATE_ADD(NOW(), INTERVAL ? SECOND))'
    );
    $stmt->execute([
        $userId,
        $selector,
        $tokenHash,
        $device['device_name'],
        $device['browser_name'],
        $device['os_name'],
        $device['device_type'],
        $device['user_agent'],
        $idleSeconds,
        $absSeconds
    ]);
    $sessionId = (int)$db->lastInsertId();

    setOpaqueAuthCookie($selector, $validator, time() + $cookieSeconds);
    $_SESSION['auth_session_id'] = $sessionId;
    $_SESSION['auth_selector'] = $selector;
    $_SESSION['auth_remembered'] = true;

    return $sessionId;
}

/**
 * Safely check if an active remembered session is still valid in DB (not revoked/expired).
 * Preserves auth state during transient DB outages without logging the user out.
 */
function verifyActiveSessionRecord(): bool {
    if (empty($_SESSION['auth_session_id'])) {
        return true; // Non-remembered session-only login
    }

    static $verifiedThisRequest = false;
    if ($verifiedThisRequest) {
        return true;
    }

    $sessionId = (int)$_SESSION['auth_session_id'];
    $userId = (int)($_SESSION['user_id'] ?? 0);

    try {
        $db = getDB(true);
        $stmt = $db->prepare(
            'SELECT id, selector, revoked_at,
                    (expires_at <= NOW() OR idle_expires_at <= NOW()) AS is_expired,
                    TIMESTAMPDIFF(SECOND, last_activity_at, NOW()) AS idle_secs,
                    TIMESTAMPDIFF(SECOND, last_rotated_at, NOW()) AS rotate_secs
             FROM user_sessions
             WHERE id = ? AND user_id = ? LIMIT 1'
        );
        $stmt->execute([$sessionId, $userId]);
        $row = $stmt->fetch();

        if (!$row || $row['revoked_at'] !== null || (int)$row['is_expired'] === 1) {
            $_SESSION = [];
            clearAuthCookie();
            return false;
        }

        $verifiedThisRequest = true;

        // Rotate validator periodically if cookie is present
        $rotateThreshold = AUTH_TOKEN_ROTATION_DAYS * 86400;
        if ((int)$row['rotate_secs'] >= $rotateThreshold && !empty($_COOKIE['myfinance_auth'])) {
            rotatePersistentSessionToken($sessionId, (string)$row['selector']);
        } elseif ((int)$row['idle_secs'] >= AUTH_ACTIVITY_THROTTLE_SECONDS) {
            touchPersistentSessionActivity($sessionId);
        }

        return true;
    } catch (Throwable $e) {
        $GLOBALS['__auth_db_unavailable'] = true;
        error_log('Session verification deferred due to DB error: ' . $e->getMessage());
        return false;
    }
}

/**
 * Update last_activity_at and slide idle_expires_at (throttled to reduce DB writes).
 */
function touchPersistentSessionActivity(int $sessionId): void {
    try {
        $db = getDB(true);
        $idleSeconds = min(AUTH_IDLE_EXPIRY_DAYS, AUTH_ABSOLUTE_EXPIRY_DAYS) * 86400;
        $stmt = $db->prepare(
            'UPDATE user_sessions
             SET last_activity_at = NOW(),
                 idle_expires_at = LEAST(expires_at, DATE_ADD(NOW(), INTERVAL ? SECOND))
             WHERE id = ? AND revoked_at IS NULL'
        );
        $stmt->execute([$idleSeconds, $sessionId]);
    } catch (Throwable $e) {
        error_log('Session activity touch skipped: ' . $e->getMessage());
    }
}

/**
 * Atomically rotate persistent token validator with a 30-second previous_token_hash grace window
 * to prevent race conditions across concurrent tabs/requests.
 */
function rotatePersistentSessionToken(int $sessionId, string $selector): void {
    try {
        $db = getDB(true);
    } catch (Throwable $e) {
        $GLOBALS['__auth_db_unavailable'] = true;
        error_log('Token rotation skipped due to DB error: ' . $e->getMessage());
        return;
    }
    $newValidator = bin2hex(random_bytes(32));
    $newHash = hash('sha256', $newValidator);
    $idleSeconds = min(AUTH_IDLE_EXPIRY_DAYS, AUTH_ABSOLUTE_EXPIRY_DAYS) * 86400;
    $rotateThreshold = AUTH_TOKEN_ROTATION_DAYS * 86400;
    $cookieSeconds = min(AUTH_REMEMBER_DAYS, AUTH_ABSOLUTE_EXPIRY_DAYS) * 86400;

    $startedTx = false;
    try {
        if (!$db->inTransaction()) {
            $db->beginTransaction();
            $startedTx = true;
        }

        $lockStmt = $db->prepare(
            'SELECT token_hash, TIMESTAMPDIFF(SECOND, last_rotated_at, NOW()) AS rotate_secs, revoked_at
             FROM user_sessions WHERE id = ? FOR UPDATE'
        );
        $lockStmt->execute([$sessionId]);
        $locked = $lockStmt->fetch();

        if (!$locked || $locked['revoked_at'] !== null || (int)$locked['rotate_secs'] < $rotateThreshold) {
            if ($startedTx && $db->inTransaction()) $db->rollBack();
            return;
        }

        $upd = $db->prepare(
            'UPDATE user_sessions
             SET previous_token_hash = token_hash,
                 token_hash = ?,
                 last_rotated_at = NOW(),
                 last_activity_at = NOW(),
                 idle_expires_at = LEAST(expires_at, DATE_ADD(NOW(), INTERVAL ? SECOND))
             WHERE id = ?'
        );
        $upd->execute([$newHash, $idleSeconds, $sessionId]);

        if ($startedTx) $db->commit();

        setOpaqueAuthCookie($selector, $newValidator, time() + $cookieSeconds);
    } catch (Throwable $e) {
        if ($startedTx && $db->inTransaction()) $db->rollBack();
        error_log('Token rotation skipped: ' . $e->getMessage());
    }
}

/**
 * Verify opaque cookie against `user_sessions` and restore PHP session automatically.
 * Does NOT clear the cookie on transient DB outages.
 */
function restoreAuthFromCookie(): bool {
    if (empty($_COOKIE['myfinance_auth'])) {
        return false;
    }

    $parts = explode('.', (string)$_COOKIE['myfinance_auth'], 2);
    if (count($parts) !== 2) {
        clearAuthCookie();
        return false;
    }

    [$selector, $validator] = $parts;
    if (!preg_match('/^[a-f0-9]{24}$/', $selector) || !preg_match('/^[a-f0-9]{64}$/', $validator)) {
        clearAuthCookie();
        return false;
    }

    try {
        $db = getDB(true);
        $stmt = $db->prepare(
            'SELECT s.id, s.user_id, s.selector, s.token_hash, s.previous_token_hash, s.revoked_at,
                    (s.expires_at <= NOW() OR s.idle_expires_at <= NOW()) AS is_expired,
                    TIMESTAMPDIFF(SECOND, s.last_rotated_at, NOW()) AS rotate_secs,
                    TIMESTAMPDIFF(SECOND, s.last_activity_at, NOW()) AS idle_secs,
                    u.name, u.email, u.theme, u.created_at
             FROM user_sessions s
             INNER JOIN users u ON u.id = s.user_id
             WHERE s.selector = ? LIMIT 1'
        );
        $stmt->execute([$selector]);
        $row = $stmt->fetch();

        if (!$row) {
            clearAuthCookie();
            return false;
        }

        if ($row['revoked_at'] !== null || (int)$row['is_expired'] === 1) {
            clearAuthCookie();
            return false;
        }

        $calcHash = hash('sha256', $validator);
        $matchedCurrent = hash_equals((string)$row['token_hash'], $calcHash);
        $matchedPreviousInGrace = false;

        if (!$matchedCurrent && !empty($row['previous_token_hash'])) {
            if (hash_equals((string)$row['previous_token_hash'], $calcHash)) {
                if ((int)$row['rotate_secs'] <= 30) {
                    $matchedPreviousInGrace = true;
                } else {
                    // Replay of superseded token outside grace window: revoke this device session
                    $rev = $db->prepare('UPDATE user_sessions SET revoked_at = NOW() WHERE id = ?');
                    $rev->execute([(int)$row['id']]);
                }
            }
        }

        if (!$matchedCurrent && !$matchedPreviousInGrace) {
            clearAuthCookie();
            return false;
        }

        // Valid persistent session — regenerate PHP session ID to prevent fixation
        startSecureSession();
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }

        $theme = in_array(($row['theme'] ?? 'light'), ['light', 'dark'], true) ? $row['theme'] : 'light';
        $userId = (int)$row['user_id'];
        $sessionId = (int)$row['id'];

        $_SESSION['user_id'] = $userId;
        $_SESSION['user_name'] = (string)$row['name'];
        $_SESSION['user_email'] = (string)$row['email'];
        $_SESSION['user_theme'] = $theme;
        $_SESSION['auth_session_id'] = $sessionId;
        $_SESSION['auth_selector'] = $selector;
        $_SESSION['auth_remembered'] = true;
        $_SESSION['login_time'] = time();

        // Populate per-request user cache so header.php avoids an extra DB query
        $GLOBALS['__auth_user_cache'][$userId] = [
            'id'         => $userId,
            'name'       => (string)$row['name'],
            'email'      => (string)$row['email'],
            'theme'      => $theme,
            'created_at' => $row['created_at']
        ];

        // Rotate token or throttle activity update
        $rotateThreshold = AUTH_TOKEN_ROTATION_DAYS * 86400;
        if ($matchedCurrent && (int)$row['rotate_secs'] >= $rotateThreshold) {
            rotatePersistentSessionToken($sessionId, $selector);
        } elseif ((int)$row['idle_secs'] >= AUTH_ACTIVITY_THROTTLE_SECONDS) {
            touchPersistentSessionActivity($sessionId);
        }

        return true;
    } catch (Throwable $e) {
        $GLOBALS['__auth_db_unavailable'] = true;
        error_log('Persistent auth restore failed due to DB error: ' . $e->getMessage());
        return false;
    }
}

/**
 * Check if user is logged in (via active PHP session or valid persistent token).
 */
function isLoggedIn(): bool {
    startSecureSession();
    if (!empty($_SESSION['user_id'])) {
        return verifyActiveSessionRecord();
    }
    return restoreAuthFromCookie();
}

/**
 * Check whether authentication check failed solely due to a transient DB outage.
 */
function isAuthDbUnavailable(): bool {
    return !empty($GLOBALS['__auth_db_unavailable']);
}

/**
 * Require authentication — handles transient DB errors with 503 instead of destructive logout.
 */
function requireAuth(): void {
    sendSecurityHeaders(true);
    if (!isLoggedIn()) {
        if (isAuthDbUnavailable()) {
            renderDatabaseErrorResponse(null);
        }
        header('Location: login.php');
        exit;
    }
}

/**
 * Require authentication for JSON API endpoints.
 */
function requireApiAuth(): int {
    sendSecurityHeaders(true);
    startSecureSession();
    if (!isLoggedIn()) {
        if (isAuthDbUnavailable()) {
            jsonResponse(['success' => false, 'message' => 'Service temporarily unavailable. Please retry shortly.'], 503);
        }
        jsonResponse(['success' => false, 'message' => 'Unauthorized'], 401);
    }
    return getCurrentUserId();
}

/**
 * Get current user ID.
 */
function getCurrentUserId(): int {
    if (!empty($_SESSION['user_id'])) {
        return (int)$_SESSION['user_id'];
    }
    if (!isLoggedIn()) {
        return 0;
    }
    return (int)($_SESSION['user_id'] ?? 0);
}

/**
 * Get current user data (cached per request).
 */
function getCurrentUser(): ?array {
    if (!isLoggedIn()) {
        return null;
    }
    $userId = getCurrentUserId();
    if ($userId <= 0) {
        return null;
    }
    if (array_key_exists($userId, $GLOBALS['__auth_user_cache'])) {
        return $GLOBALS['__auth_user_cache'][$userId];
    }

    $db = getDB();
    $stmt = $db->prepare('SELECT id, name, email, theme, created_at FROM users WHERE id = ? LIMIT 1');
    $stmt->execute([$userId]);
    $user = $stmt->fetch() ?: null;
    if ($user && !empty($user['theme'])) {
        $_SESSION['user_theme'] = $user['theme'];
    }
    $GLOBALS['__auth_user_cache'][$userId] = $user;
    return $user;
}

/**
 * Register a new user.
 */
function registerUser(string $name, string $email, string $password): array {
    $db = getDB();

    $stmt = $db->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
    $stmt->execute([$email]);
    if ($stmt->fetch()) {
        return ['success' => false, 'message' => 'Email already registered.'];
    }

    $hash = password_hash($password, PASSWORD_DEFAULT);

    $db->beginTransaction();
    try {
        $stmt = $db->prepare('INSERT INTO users (name, email, password_hash) VALUES (?, ?, ?)');
        $stmt->execute([$name, $email, $hash]);
        $userId = (int)$db->lastInsertId();

        $stmt = $db->prepare(
            "INSERT INTO financial_settings (user_id, salary, salary_date, daily_travel_cost,
             recharge_amount, recharge_interval_days, recharge_provider, next_recharge_date, current_cash)
             VALUES (?, 18000, 1, 40, 349, 90, 'Jio', DATE_ADD(CURDATE(), INTERVAL 45 DAY), 2000)"
        );
        $stmt->execute([$userId]);

        $wallets = [
            ['Cash in Hand', 'cash', 2000, 'fa-money-bill-wave', '#10b981'],
            ['Bank Account', 'bank', 0, 'fa-university', '#3b82f6'],
            ['UPI', 'upi', 0, 'fa-mobile-alt', '#8b5cf6']
        ];
        $stmt = $db->prepare(
            'INSERT INTO wallet_accounts (user_id, name, type, balance, icon, color) VALUES (?, ?, ?, ?, ?, ?)'
        );
        foreach ($wallets as $w) {
            $stmt->execute([$userId, $w[0], $w[1], $w[2], $w[3], $w[4]]);
        }

        $db->commit();
        return ['success' => true, 'user_id' => $userId];
    } catch (Exception $e) {
        $db->rollBack();
        error_log('Registration error: ' . $e->getMessage());
        return ['success' => false, 'message' => 'Registration failed. Please try again.'];
    }
}

/**
 * Login user with optional persistent remembered-device session.
 */
function loginUser(string $email, string $password, ?bool $remember = null): array {
    if ($remember === null) {
        $remember = AUTH_REMEMBER_DEFAULT;
    }

    $db = getDB();
    $stmt = $db->prepare('SELECT id, name, email, password_hash, theme FROM users WHERE email = ? LIMIT 1');
    $stmt->execute([$email]);
    $user = $stmt->fetch();

    if (!$user || !password_verify($password, $user['password_hash'])) {
        return ['success' => false, 'message' => 'Invalid email or password.'];
    }

    startSecureSession($remember ? SESSION_LIFETIME : 0);
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
    }

    $theme = in_array(($user['theme'] ?? 'light'), ['light', 'dark'], true) ? $user['theme'] : 'light';
    $userId = (int)$user['id'];

    $_SESSION['user_id'] = $userId;
    $_SESSION['user_name'] = (string)$user['name'];
    $_SESSION['user_email'] = (string)$user['email'];
    $_SESSION['user_theme'] = $theme;
    $_SESSION['login_time'] = time();

    if ($remember) {
        createPersistentSession($userId);
    } else {
        $_SESSION['auth_session_id'] = null;
        $_SESSION['auth_selector'] = null;
        $_SESSION['auth_remembered'] = false;
        clearAuthCookie();
    }

    return ['success' => true, 'user' => $user];
}

/**
 * List active persistent device sessions for a user.
 */
function getUserActiveSessions(int $userId): array {
    $db = getDB();
    $stmt = $db->prepare(
        'SELECT id, selector, device_name, browser_name, os_name, device_type,
                created_at, last_activity_at, expires_at, idle_expires_at,
                GREATEST(0, TIMESTAMPDIFF(SECOND, last_activity_at, NOW())) AS idle_seconds
         FROM user_sessions
         WHERE user_id = ? AND revoked_at IS NULL AND expires_at > NOW() AND idle_expires_at > NOW()
         ORDER BY last_activity_at DESC'
    );
    $stmt->execute([$userId]);
    return $stmt->fetchAll();
}

/**
 * Revoke a specific device session belonging to the user.
 */
function revokeSessionById(int $userId, int $sessionId): bool {
    $db = getDB();
    $stmt = $db->prepare('UPDATE user_sessions SET revoked_at = NOW() WHERE id = ? AND user_id = ? AND revoked_at IS NULL');
    $stmt->execute([$sessionId, $userId]);
    return $stmt->rowCount() > 0;
}

/**
 * Revoke all other device sessions for a user (optionally keeping one session ID).
 */
function revokeOtherUserSessions(int $userId, ?int $keepSessionId = null): int {
    $db = getDB();
    if ($keepSessionId !== null && $keepSessionId > 0) {
        $stmt = $db->prepare('UPDATE user_sessions SET revoked_at = NOW() WHERE user_id = ? AND id != ? AND revoked_at IS NULL');
        $stmt->execute([$userId, $keepSessionId]);
    } else {
        $stmt = $db->prepare('UPDATE user_sessions SET revoked_at = NOW() WHERE user_id = ? AND revoked_at IS NULL');
        $stmt->execute([$userId]);
    }
    return $stmt->rowCount();
}

/**
 * Revoke ALL device sessions for a user.
 */
function revokeAllUserSessions(int $userId): int {
    return revokeOtherUserSessions($userId, null);
}

/**
 * Rotate the current device's token immediately (e.g. after password change)
 * and clear previous_token_hash so pre-change tokens cannot be replayed.
 */
function rotateCurrentSessionOnSecurityEvent(): void {
    $sessionId = (int)($_SESSION['auth_session_id'] ?? 0);
    $selector = (string)($_SESSION['auth_selector'] ?? '');
    if ($sessionId <= 0 || $selector === '') {
        return;
    }
    try {
        $db = getDB();
        $newValidator = bin2hex(random_bytes(32));
        $newHash = hash('sha256', $newValidator);
        $idleSeconds = min(AUTH_IDLE_EXPIRY_DAYS, AUTH_ABSOLUTE_EXPIRY_DAYS) * 86400;
        $cookieSeconds = min(AUTH_REMEMBER_DAYS, AUTH_ABSOLUTE_EXPIRY_DAYS) * 86400;

        $stmt = $db->prepare(
            'UPDATE user_sessions
             SET previous_token_hash = NULL,
                 token_hash = ?,
                 last_rotated_at = NOW(),
                 last_activity_at = NOW(),
                 idle_expires_at = LEAST(expires_at, DATE_ADD(NOW(), INTERVAL ? SECOND))
             WHERE id = ? AND revoked_at IS NULL'
        );
        $stmt->execute([$newHash, $idleSeconds, $sessionId]);
        setOpaqueAuthCookie($selector, $newValidator, time() + $cookieSeconds);
    } catch (Throwable $e) {
        error_log('Security token rotation skipped: ' . $e->getMessage());
    }
}

/**
 * Logout current device: revoke DB persistent token, destroy PHP session, clear cookies.
 */
function logoutUser(): void {
    startSecureSession();

    $userId = (int)($_SESSION['user_id'] ?? 0);
    $sessionId = (int)($_SESSION['auth_session_id'] ?? 0);

    try {
        if ($sessionId > 0 && $userId > 0) {
            revokeSessionById($userId, $sessionId);
        } elseif (!empty($_COOKIE['myfinance_auth'])) {
            $parts = explode('.', (string)$_COOKIE['myfinance_auth'], 2);
            if (count($parts) === 2 && preg_match('/^[a-f0-9]{24}$/', $parts[0])) {
                $db = getDB();
                $stmt = $db->prepare('UPDATE user_sessions SET revoked_at = NOW() WHERE selector = ? AND revoked_at IS NULL');
                $stmt->execute([$parts[0]]);
            }
        }
    } catch (Throwable $e) {
        error_log('Logout DB revocation error: ' . $e->getMessage());
    }

    $_SESSION = [];
    if (ini_get('session.use_cookies') && !headers_sent()) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires'  => time() - 42000,
            'path'     => $p['path'] ?: '/',
            'domain'   => $p['domain'] ?? '',
            'secure'   => isHttps(),
            'httponly' => true,
            'samesite' => 'Lax'
        ]);
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }

    clearAuthCookie();

    // Clear CSRF cookie on logout
    if (!headers_sent()) {
        setcookie('myfinance_csrf', '', [
            'expires'  => time() - 86400,
            'path'     => '/',
            'secure'   => isHttps(),
            'httponly' => false,
            'samesite' => 'Lax'
        ]);
    }
    unset($_COOKIE['myfinance_csrf']);
}
