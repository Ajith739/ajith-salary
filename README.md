# MyFinance — Personal Financial Management Application

A fast, responsive, production-ready personal finance web application built with **PHP 8+**, **MySQL / MariaDB (PDO)**, **HTML5**, **CSS3**, **Vanilla JavaScript**, **Chart.js**, and **Font Awesome 6**, with light and dark themes, progressive PJAX navigation, and persistent multi-device database authentication.

Designed around Indian personal finance workflows: Indian Rupee formatting (`₹1,23,456`), working-day commute allowances (excluding Sundays and 2nd/4th Saturdays), prepaid mobile recharge cycles, friend loan ledgers, goal projections, reducing-balance EMI schedules, and 12-month forecasts.

---

## Core Features

- **Dashboard (`public/dashboard.php`)**: Monthly/yearly period filters, primary KPIs, Financial Health Score (0–100), 6-month/12-month cash flow chart, category breakdown donut, and goal/friend/upcoming summaries.
- **Income (`public/income.php`)**: Base salary tracking, daily earn rate, and additional income log with pagination.
- **Expenses (`public/expenses.php`)**: Categorized expense log, payment methods, pagination, and recurring bills/subscriptions.
- **Friends (`public/friends.php`)**: Friend balances, given/repaid/received tracking, and one-click settlement.
- **Goals (`public/goals.php`)**: Target amounts, progress bars, contributions, and completion date projections.
- **EMI (`public/emi.php`)**: Interactive reducing-balance EMI calculator, amortization schedules, and active loan tracking.
- **Calendar (`public/calendar-view.php`)**: Working days vs holidays, daily travel calculation, and date-level expense logging.
- **Analytics (`public/analytics.php`)**: Cumulative savings growth, 12-month cash flow trajectory, category & payment channel charts, and top expenses.
- **Forecast (`public/forecast.php`)**: 12-month balance projection, emergency fund runway, and goal milestones.
- **Reports (`public/reports.php`)**: Printable monthly statements and CSV export.
- **Net Worth (`public/net-worth.php`)**: Total assets vs active liabilities and debt-to-asset ratio.
- **Settings (`public/settings.php`)**: Independent save forms for salary/travel/holidays, mobile recharge plan, liquid balances, password security, and **Active Sessions & Devices** management (view current/other logged-in devices, revoke a specific device, sign out all other devices, or sign out all sessions).
- **Persistent Multi-Device Authentication (`includes/auth.php`, `user_sessions` table)**: Database-backed opaque `selector.validator` cookies (256-bit random validator stored as SHA-256 hash) with atomic token rotation, 30-second concurrency grace window, throttled activity timestamps, and HMAC-signed CSRF protection across restarts and serverless cold starts.
- **Health Endpoints**: `public/health.php` (lightweight liveness) and `public/ready.php` (database connectivity readiness).

---

## Local Development Setup

### Option 1: XAMPP / PHP Built-in Development Server

1. **Install Prerequisites**
   - Install **PHP 8.1+** (with `pdo_mysql` enabled) and **MySQL / MariaDB** (or install **XAMPP**).
2. **Start MySQL**
   - Start MySQL from the XAMPP Control Panel (or system service).
3. **Create & Initialize the Database**
   ```bash
   mysql -u root -p < database/schema.sql
   # Optional: load demo data (demo@myfinance.app / demo123)
   mysql -u root -p < database/seed.sql
   ```
4. **Configure Local Environment Variables**
   - Copy `.env.local.example` to `.env`:
     - **Windows**: `copy .env.local.example .env`
     - **macOS / Linux**: `cp .env.local.example .env`
   - Update `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, and `DB_PASSWORD` in `.env` if your local MySQL credentials differ (an empty `DB_PASSWORD=` is supported for standard XAMPP `root`).
5. **Start the Development Server**
   - **Windows**: Double-click or run `start-local.bat`
   - **macOS / Linux**:
     ```bash
     chmod +x start-local.sh
     ./start-local.sh
     ```
   - Or manually:
     ```bash
     php -S localhost:8000 -t public
     ```
6. Open **http://localhost:8000** in your browser.

---

### Option 2: Docker Desktop (Docker Compose)

1. **Install Docker Desktop** and ensure it is running.
2. *(Optional)* To initialize a brand-new database volume with demo records, set `LOAD_DEMO_DATA=true` in `.env` (or pass `LOAD_DEMO_DATA=true` in your shell). Schema initialization runs **only when creating a fresh volume** and never overwrites an existing database.
3. **Start the Stack**
   ```bash
   docker compose up --build
   ```
4. Open **http://localhost:8000** in your browser.
   - Liveness check: `http://localhost:8000/health.php`
   - Database readiness: `http://localhost:8000/ready.php`
5. **Stop Containers Without Deleting Database Data**
   ```bash
   docker compose down
   ```
   *(Your MySQL data persists in the `myfinance_mysql_data` Docker volume. Only `docker compose down -v` deletes volumes.)*

---

## Production Deployment

1. **Choose a Compatible PHP Container / Runtime**
   - **Important:** Standard Vercel deployments do **not** build or run `Dockerfile.vercel` directly (Vercel natively builds Node/Python/Go/static or `vercel-php` serverless functions). Deploy `Dockerfile.vercel` to a Docker/FrankenPHP-compatible host (such as **Railway**, **Render**, **Fly.io**, or **Google Cloud Run**), ideally in the **same cloud region as your MySQL database** to minimize query latency.
   - `Dockerfile.vercel` uses `dunglas/frankenphp:php8.3` with `pdo_mysql`, `calendar`, `opcache`, `docker/php.ini`, and `docker/Caddyfile` (gzip/zstd compression, immutable caching on versioned `/assets/*`, listening on `$PORT` and serving `/app/public`).
2. **Configure Production Environment Variables**
   Set these in your hosting dashboard (never commit `.env`):
   - `APP_ENV=production`
   - `APP_DEBUG=false`
   - `APP_SECRET=<64-char random hex secret>`
   - `APP_URL=https://your-domain.com`
   - `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASSWORD`
   - `DB_SSL=true`
   - `DB_SSL_CA=/path/to/ca.pem` (if required by Aiven / TiDB Cloud)
   - `DB_SSL_VERIFY=true`
   - `AUTH_REMEMBER_DEFAULT=true`
   - `AUTH_REMEMBER_DAYS=180`
   - `AUTH_IDLE_EXPIRY_DAYS=90`
   - `AUTH_ABSOLUTE_EXPIRY_DAYS=365`
   - `AUTH_TOKEN_ROTATION_DAYS=7`
   - `AUTH_ACTIVITY_THROTTLE_SECONDS=900`
   - `TRUST_PROXY=true` (when behind Vercel / Cloudflare / reverse proxy TLS termination)
3. **Apply Database Schema & Migrations**
   - Fresh database: import `database/schema.sql` (includes `user_sessions` and covering performance indexes).
   - Existing database: run the non-destructive migrations in order:
     ```bash
     mysql -h <host> -P <port> -u <user> -p <db_name> < database/migrations/001_add_performance_indexes.sql
     mysql -h <host> -P <port> -u <user> -p <db_name> < database/migrations/002_add_user_sessions_and_covering_indexes.sql
     ```
4. **Configure Health Checks**
   - Liveness probe: `GET /health.php` (expects HTTP `200`, fast JSON, no DB hit).
   - Readiness probe: `GET /ready.php` (expects HTTP `200` when DB `SELECT 1` succeeds).
5. **Verify After Deployment**
   - Check `/health.php` and `/ready.php`.
   - Confirm CSS/JS load with `?v=<timestamp>` query strings.
   - Test registration/login/logout, Settings saves, and `/api/dashboard.php` (should return `401` when logged out and `200` when logged in).

---

## Troubleshooting

| Issue | Cause & Fix |
|---|---|
| **`php` command not recognized** | Add PHP (or `C:\xampp\php`) to your system `PATH`, or use `start-local.bat` which auto-detects XAMPP. |
| **PDO MySQL driver missing** | Enable `extension=pdo_mysql` in `php.ini` (and `extension=openssl` for TLS) and restart PHP/Apache. |
| **Database connection refused** | Verify MySQL is running (`netstat` / XAMPP Control Panel), and `DB_HOST` (`127.0.0.1` locally, `db` in Docker Compose) and `DB_PORT` (`3306`) match. |
| **Access denied for database user** | Check `DB_USER` and `DB_PASSWORD` in `.env`. On XAMPP, `DB_USER=root` and `DB_PASSWORD=` (empty). |
| **Incorrect database name** | Ensure `DB_NAME=myfinance` (or your cloud DB name) exists in MySQL before connecting. |
| **Missing database tables** | Import `database/schema.sql` into your target database. |
| **Port 8000 already in use** | Stop the existing server or pass another port (`php -S localhost:8080 -t public`, or set `APP_PORT=8080` for Docker Compose). |
| **HTTP 500 errors** | Temporarily set `APP_DEBUG=true` (only when `APP_ENV=local`) or check the PHP/container stderr logs for the exact exception. |
| **CSS changes not reflected** | Hard-refresh (`Ctrl+Shift+R`), verify `public/assets/css/style.css` is updated, and run `php scripts/sync-assets.php` if mirroring `assets/`. |
| **`HEALTHCHECK is not supported for OCI image format`** | Upstream FrankenPHP/PHP base images include Docker `HEALTHCHECK` metadata, which Podman warns about when building in OCI format. Either pass `--format=docker` (`podman build --format=docker -f Dockerfile.vercel -t myfinance .`) or ignore the non-fatal warning and configure external HTTP probes on `/health.php` and `/ready.php`. |

---

## Asset Architecture

`public/assets/` is the authoritative frontend asset directory served in both local development and production (`--root /app/public` / `-t public`). After editing CSS or JS in `public/assets/`, run:

```bash
php scripts/sync-assets.php
```

This keeps the root `assets/` mirror synchronized so both directories remain identical.
