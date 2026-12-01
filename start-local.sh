#!/usr/bin/env bash
set -euo pipefail

echo "============================================"
echo "  MyFinance - Local Development Server"
echo "============================================"
echo ""

# 1. Locate PHP binary
PHP_BIN=""
if command -v php >/dev/null 2>&1; then
    PHP_BIN="$(command -v php)"
elif [ -x "/Applications/XAMPP/xamppfiles/bin/php" ]; then
    PHP_BIN="/Applications/XAMPP/xamppfiles/bin/php"
elif [ -x "/opt/lampp/bin/php" ]; then
    PHP_BIN="/opt/lampp/bin/php"
fi

if [ -z "$PHP_BIN" ]; then
    echo "[ERROR] PHP was not found in PATH or XAMPP."
    echo "Install PHP 8.1+ (with pdo_mysql) and ensure it is in PATH."
    exit 1
fi
echo "[OK] Using PHP: $PHP_BIN"

# 2. Verify pdo_mysql extension
if ! "$PHP_BIN" -m | grep -qi "pdo_mysql"; then
    echo "[ERROR] PHP pdo_mysql extension is not enabled."
    echo "Enable extension=pdo_mysql in your php.ini and try again."
    exit 1
fi
echo "[OK] PHP pdo_mysql extension is enabled."

# 3. Check .env / .env.local
if [ ! -f ".env" ] && [ ! -f ".env.local" ]; then
    echo "[WARN] No .env or .env.local file found."
    if [ -f ".env.local.example" ]; then
        cp ".env.local.example" ".env"
        echo "[OK] Created .env from .env.local.example."
        echo "     Edit .env if your local MySQL host/user/password differ."
    else
        echo "[ERROR] Missing .env and .env.local.example."
        exit 1
    fi
else
    echo "[OK] Environment configuration found."
fi

# 4. Verify public directory
if [ ! -f "public/index.php" ]; then
    echo "[ERROR] public/index.php not found. Run from the project root."
    exit 1
fi

echo ""
echo "Starting PHP development server at http://localhost:8000"
echo "Press Ctrl+C to stop."
echo ""
exec "$PHP_BIN" -S localhost:8000 -t public
