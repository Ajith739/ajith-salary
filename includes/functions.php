<?php
/**
 * General Utility Functions
 */

/**
 * Polyfill for cal_days_in_month when ext-calendar is not available.
 */
if (!function_exists('cal_days_in_month')) {
    if (!defined('CAL_GREGORIAN')) {
        define('CAL_GREGORIAN', 0);
    }
    function cal_days_in_month($calendar, $month, $year) {
        return (int)date('t', mktime(0, 0, 0, (int)$month, 1, (int)$year));
    }
}

/**
 * Format amount in Indian Rupee notation: ₹1,23,456 or ₹1,23,456.00
 */
function formatINR(float $amount, bool $showPaisa = false): string {
    $negative = $amount < 0;
    $amount = abs($amount);

    if ($showPaisa) {
        $totalPaise = (int)round($amount * 100);
        $whole = (int)floor($totalPaise / 100);
        $paise = $totalPaise % 100;
        $decimal = '.' . str_pad((string)$paise, 2, '0', STR_PAD_LEFT);
    } else {
        $whole = (int)floor($amount + 1e-9);
        $decimal = '';
    }

    $wholeStr = (string)$whole;
    $last3 = substr($wholeStr, -3);
    $rest = substr($wholeStr, 0, -3);

    if ($rest !== '' && $rest !== false) {
        $rest = preg_replace('/(\d)(?=(\d{2})+$)/', '$1,', $rest);
        $formatted = $rest . ',' . $last3;
    } else {
        $formatted = $last3;
    }

    return ($negative ? '-' : '') . '₹' . $formatted . $decimal;
}

/**
 * Format number in Indian notation without currency symbol.
 */
function formatIndianNumber(float $number): string {
    $negative = $number < 0;
    $whole = (int)floor(abs($number) + 1e-9);

    $wholeStr = (string)$whole;
    $last3 = substr($wholeStr, -3);
    $rest = substr($wholeStr, 0, -3);

    if ($rest !== '' && $rest !== false) {
        $rest = preg_replace('/(\d)(?=(\d{2})+$)/', '$1,', $rest);
        return ($negative ? '-' : '') . $rest . ',' . $last3;
    }
    return ($negative ? '-' : '') . $last3;
}

/**
 * Format a numeric value safely for HTML <input type="number"> attributes.
 * Preserves valid zero values ("0") and decimals without commas or scientific notation.
 */
function formatNumericInput($value, int $decimals = 2): string {
    if ($value === null || $value === '') {
        return '0';
    }
    $formatted = number_format((float)$value, $decimals, '.', '');
    if ($decimals > 0) {
        $formatted = rtrim(rtrim($formatted, '0'), '.');
    }
    return $formatted === '-0' ? '0' : $formatted;
}

/**
 * Sanitize string input for storage/HTML.
 */
function sanitize(string $input): string {
    return htmlspecialchars(trim($input), ENT_QUOTES, 'UTF-8');
}

/**
 * Escape output for HTML.
 */
function e(?string $value): string {
    return htmlspecialchars($value ?? '', ENT_QUOTES, 'UTF-8');
}

/**
 * Neutralize potential spreadsheet formula injection in CSV exports.
 */
function sanitizeCsvCell(?string $value): string {
    $str = (string)($value ?? '');
    if ($str !== '' && preg_match('/^[=+\-@\t\r]/', $str)) {
        return "'" . $str;
    }
    return $str;
}

/**
 * Validate email.
 */
function isValidEmail(string $email): bool {
    return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
}

/**
 * Validate non-negative numeric amount.
 */
function isValidAmount($amount): bool {
    return is_numeric($amount) && (float)$amount >= 0;
}

/**
 * Validate date string (Y-m-d).
 */
function isValidDate(string $date): bool {
    $d = DateTime::createFromFormat('Y-m-d', $date);
    return $d && $d->format('Y-m-d') === $date;
}

/**
 * Get index-friendly half-open date range [start, end) for a month.
 * Handles December-to-January transitions and leap years safely.
 */
function getMonthDateRange(int $year, int $month): array {
    $start = sprintf('%04d-%02d-01', $year, $month);
    $dt = new DateTimeImmutable($start, new DateTimeZone(APP_TIMEZONE));
    $endDt = $dt->modify('+1 month');
    return [
        'start' => $dt->format('Y-m-d'),
        'end'   => $endDt->format('Y-m-d'),
        'last_day' => $dt->format('Y-m-t')
    ];
}

/**
 * Get index-friendly half-open date range [start, end) for a full year.
 */
function getYearDateRange(int $year): array {
    return [
        'start' => sprintf('%04d-01-01', $year),
        'end'   => sprintf('%04d-01-01', $year + 1)
    ];
}

/**
 * Get month name from number.
 */
function getMonthName(int $month): string {
    return date('F', mktime(0, 0, 0, $month, 1));
}

/**
 * Get short month name.
 */
function getShortMonthName(int $month): string {
    return date('M', mktime(0, 0, 0, $month, 1));
}

/**
 * Request-scoped cache for user settings.
 */
$GLOBALS['__user_settings_cache'] = [];

function invalidateUserSettingsCache(int $userId): void {
    unset($GLOBALS['__user_settings_cache'][$userId]);
}

/**
 * Get user's financial settings (cached per request).
 */
function getUserSettings(int $userId): array {
    if (isset($GLOBALS['__user_settings_cache'][$userId])) {
        return $GLOBALS['__user_settings_cache'][$userId];
    }

    $db = getDB();
    $stmt = $db->prepare('SELECT * FROM financial_settings WHERE user_id = ? LIMIT 1');
    $stmt->execute([$userId]);
    $settings = $stmt->fetch();

    if (!$settings) {
        $stmt = $db->prepare('INSERT INTO financial_settings (user_id) VALUES (?)');
        $stmt->execute([$userId]);
        $stmt = $db->prepare('SELECT * FROM financial_settings WHERE user_id = ? LIMIT 1');
        $stmt->execute([$userId]);
        $settings = $stmt->fetch();
    }

    $GLOBALS['__user_settings_cache'][$userId] = $settings ?: [];
    return $GLOBALS['__user_settings_cache'][$userId];
}

/**
 * Versioned asset URL using file modification time for cache busting.
 */
function assetUrl(string $relativePath): string {
    $clean = ltrim($relativePath, '/');
    $full = PUBLIC_PATH . '/' . $clean;
    $ver = is_file($full) ? (string)filemtime($full) : APP_VERSION;
    return $clean . '?v=' . $ver;
}

/**
 * Send JSON response.
 */
function jsonResponse(array $data, int $statusCode = 200): void {
    if (!headers_sent()) {
        http_response_code($statusCode);
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store, no-cache, must-revalidate, private');
    }
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * Get relative time string.
 */
function timeAgo(string $datetime): string {
    $now = new DateTime();
    $past = new DateTime($datetime);
    $diff = $now->diff($past);

    if ($diff->y > 0) return $diff->y . ' year' . ($diff->y > 1 ? 's' : '') . ' ago';
    if ($diff->m > 0) return $diff->m . ' month' . ($diff->m > 1 ? 's' : '') . ' ago';
    if ($diff->d > 0) return $diff->d . ' day' . ($diff->d > 1 ? 's' : '') . ' ago';
    if ($diff->h > 0) return $diff->h . ' hour' . ($diff->h > 1 ? 's' : '') . ' ago';
    if ($diff->i > 0) return $diff->i . ' min' . ($diff->i > 1 ? 's' : '') . ' ago';
    return 'just now';
}

/**
 * Format elapsed seconds into human-readable relative age (timezone-independent).
 */
function formatSecondsAgo(int $seconds): string {
    if ($seconds < 60) return 'just now';
    if ($seconds < 3600) {
        $m = (int)floor($seconds / 60);
        return $m . ' min ago';
    }
    if ($seconds < 86400) {
        $h = (int)floor($seconds / 3600);
        return $h . ' hour' . ($h > 1 ? 's' : '') . ' ago';
    }
    $d = (int)floor($seconds / 86400);
    return $d . ' day' . ($d > 1 ? 's' : '') . ' ago';
}

/**
 * Calculate percentage safely.
 */
function calcPercentage(float $part, float $total): float {
    if ($total == 0) return 0;
    return round(($part / $total) * 100, 2);
}

/**
 * Get current financial year.
 */
function getCurrentFinancialYear(): string {
    $month = (int)date('n');
    $year = (int)date('Y');
    if ($month >= 4) {
        return $year . '-' . ($year + 1);
    }
    return ($year - 1) . '-' . $year;
}
