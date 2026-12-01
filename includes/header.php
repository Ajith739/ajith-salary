<?php
/**
 * Header Template — Shared across all authenticated pages
 */
if (!defined('PAGE_TITLE')) define('PAGE_TITLE', 'Dashboard');
if (!defined('PAGE_ID')) define('PAGE_ID', 'dashboard');

$pageSubtitles = [
    'dashboard' => 'Monthly and annual financial overview',
    'income'    => 'Salary schedule and additional income streams',
    'expenses'  => 'Daily spending and recurring commitments',
    'friends'   => 'Personal loans lent and repayments',
    'goals'     => 'Savings targets and milestone projections',
    'emi'       => 'Loan amortization calculator and active EMIs',
    'calendar'  => 'Working days, holidays, and daily spending',
    'analytics' => 'Historical cash flow and category insights',
    'forecast'  => '12-month forward cash flow projections',
    'reports'   => 'Monthly financial statements and exports',
    'networth'  => 'Assets, liabilities, and net worth summary',
    'settings'  => 'Financial rules, wallet balances, and security',
];
if (!defined('PAGE_SUBTITLE')) {
    define('PAGE_SUBTITLE', $pageSubtitles[PAGE_ID] ?? 'Personal Financial Management');
}

$currentUser = getCurrentUser();
$userTheme = in_array(($_SESSION['user_theme'] ?? 'light'), ['light', 'dark'], true)
    ? $_SESSION['user_theme']
    : 'light';
$csrfToken = generateCSRFToken();
?>
<!DOCTYPE html>
<html lang="en" data-theme="<?= e($userTheme) ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title><?= e(PAGE_TITLE) ?> — <?= APP_NAME ?></title>
    <meta name="csrf-token" content="<?= e($csrfToken) ?>">

    <!-- Prevent theme flicker before first paint -->
    <script>
        (function() {
            try {
                var saved = localStorage.getItem('myfinance_theme');
                if (saved === 'dark' || saved === 'light') {
                    document.documentElement.setAttribute('data-theme', saved);
                }
            } catch (e) {}
        })();
    </script>

    <!-- Fonts -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">

    <!-- Centralized Fintech Design System (critical, zero Bootstrap CSS bloat) -->
    <link href="<?= e(assetUrl('assets/css/style.css')) ?>" rel="stylesheet">

    <!-- Font Awesome 6 (non-blocking async load) -->
    <link rel="preconnect" href="https://cdnjs.cloudflare.com" crossorigin>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet" media="print" onload="this.media='all'">
    <noscript><link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet"></noscript>
</head>
<body class="theme-<?= e($userTheme) ?>"
      data-chart-lib="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"
      data-charts-helper="<?= e(assetUrl('assets/js/charts.js')) ?>">

    <!-- Top Navigation Progress Indicator -->
    <div class="nav-progress-bar" id="navProgressBar" aria-hidden="true"></div>

    <!-- Mobile Sidebar Backdrop -->
    <div class="sidebar-backdrop" id="sidebarBackdrop" aria-hidden="true"></div>

    <div class="app-wrapper" id="appWrapper">

        <!-- ─── SIDEBAR ─── -->
        <aside class="sidebar" id="sidebar" aria-label="Sidebar Navigation">
            <div class="sidebar-header">
                <a href="dashboard.php" class="sidebar-logo" data-nav-page="dashboard">
                    <div class="logo-icon" aria-hidden="true">
                        <i class="fas fa-chart-pie"></i>
                    </div>
                    <span class="logo-text"><?= APP_NAME ?></span>
                </a>
                <button type="button" class="sidebar-toggle d-lg-none" id="sidebarClose" aria-label="Close navigation menu">
                    <i class="fas fa-times" aria-hidden="true"></i>
                </button>
            </div>

            <nav class="sidebar-nav" aria-label="Main navigation">
                <div class="nav-group">
                    <div class="nav-group-label">Overview</div>
                    <ul class="nav-list">
                        <li class="nav-item <?= PAGE_ID === 'dashboard' ? 'active' : '' ?>" data-nav-page="dashboard">
                            <a href="dashboard.php" <?= PAGE_ID === 'dashboard' ? 'aria-current="page"' : '' ?>>
                                <i class="fas fa-th-large" aria-hidden="true"></i><span>Dashboard</span>
                            </a>
                        </li>
                    </ul>
                </div>

                <div class="nav-group">
                    <div class="nav-group-label">Financial Management</div>
                    <ul class="nav-list">
                        <li class="nav-item <?= PAGE_ID === 'income' ? 'active' : '' ?>" data-nav-page="income">
                            <a href="income.php" <?= PAGE_ID === 'income' ? 'aria-current="page"' : '' ?>>
                                <i class="fas fa-wallet" aria-hidden="true"></i><span>Income</span>
                            </a>
                        </li>
                        <li class="nav-item <?= PAGE_ID === 'expenses' ? 'active' : '' ?>" data-nav-page="expenses">
                            <a href="expenses.php" <?= PAGE_ID === 'expenses' ? 'aria-current="page"' : '' ?>>
                                <i class="fas fa-receipt" aria-hidden="true"></i><span>Expenses</span>
                            </a>
                        </li>
                        <li class="nav-item <?= PAGE_ID === 'friends' ? 'active' : '' ?>" data-nav-page="friends">
                            <a href="friends.php" <?= PAGE_ID === 'friends' ? 'aria-current="page"' : '' ?>>
                                <i class="fas fa-user-friends" aria-hidden="true"></i><span>Friends</span>
                            </a>
                        </li>
                        <li class="nav-item <?= PAGE_ID === 'goals' ? 'active' : '' ?>" data-nav-page="goals">
                            <a href="goals.php" <?= PAGE_ID === 'goals' ? 'aria-current="page"' : '' ?>>
                                <i class="fas fa-bullseye" aria-hidden="true"></i><span>Goals</span>
                            </a>
                        </li>
                        <li class="nav-item <?= PAGE_ID === 'emi' ? 'active' : '' ?>" data-nav-page="emi">
                            <a href="emi.php" <?= PAGE_ID === 'emi' ? 'aria-current="page"' : '' ?>>
                                <i class="fas fa-calculator" aria-hidden="true"></i><span>EMI</span>
                            </a>
                        </li>
                    </ul>
                </div>

                <div class="nav-group">
                    <div class="nav-group-label">Planning &amp; Analysis</div>
                    <ul class="nav-list">
                        <li class="nav-item <?= PAGE_ID === 'calendar' ? 'active' : '' ?>" data-nav-page="calendar">
                            <a href="calendar-view.php" <?= PAGE_ID === 'calendar' ? 'aria-current="page"' : '' ?>>
                                <i class="fas fa-calendar-alt" aria-hidden="true"></i><span>Calendar</span>
                            </a>
                        </li>
                        <li class="nav-item <?= PAGE_ID === 'analytics' ? 'active' : '' ?>" data-nav-page="analytics">
                            <a href="analytics.php" <?= PAGE_ID === 'analytics' ? 'aria-current="page"' : '' ?>>
                                <i class="fas fa-chart-line" aria-hidden="true"></i><span>Analytics</span>
                            </a>
                        </li>
                        <li class="nav-item <?= PAGE_ID === 'forecast' ? 'active' : '' ?>" data-nav-page="forecast">
                            <a href="forecast.php" <?= PAGE_ID === 'forecast' ? 'aria-current="page"' : '' ?>>
                                <i class="fas fa-arrow-trend-up" aria-hidden="true"></i><span>Forecast</span>
                            </a>
                        </li>
                        <li class="nav-item <?= PAGE_ID === 'reports' ? 'active' : '' ?>" data-nav-page="reports">
                            <a href="reports.php" <?= PAGE_ID === 'reports' ? 'aria-current="page"' : '' ?>>
                                <i class="fas fa-file-alt" aria-hidden="true"></i><span>Reports</span>
                            </a>
                        </li>
                        <li class="nav-item <?= PAGE_ID === 'networth' ? 'active' : '' ?>" data-nav-page="networth">
                            <a href="net-worth.php" <?= PAGE_ID === 'networth' ? 'aria-current="page"' : '' ?>>
                                <i class="fas fa-coins" aria-hidden="true"></i><span>Net Worth</span>
                            </a>
                        </li>
                    </ul>
                </div>

                <div class="nav-group">
                    <div class="nav-group-label">Account</div>
                    <ul class="nav-list">
                        <li class="nav-item <?= PAGE_ID === 'settings' ? 'active' : '' ?>" data-nav-page="settings">
                            <a href="settings.php" <?= PAGE_ID === 'settings' ? 'aria-current="page"' : '' ?>>
                                <i class="fas fa-cog" aria-hidden="true"></i><span>Settings</span>
                            </a>
                        </li>
                        <li class="nav-item">
                            <form method="POST" action="logout.php" class="nav-logout-form" data-no-pjax="true">
                                <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                                <button type="submit" class="nav-logout-btn">
                                    <i class="fas fa-sign-out-alt" aria-hidden="true"></i><span>Logout</span>
                                </button>
                            </form>
                        </li>
                    </ul>
                </div>
            </nav>

            <!-- Compact User Profile -->
            <div class="sidebar-footer">
                <div class="user-card">
                    <div class="user-avatar" aria-hidden="true">
                        <?= e(strtoupper(substr($currentUser['name'] ?? 'U', 0, 1))) ?>
                    </div>
                    <div class="user-info">
                        <div class="user-name"><?= e($currentUser['name'] ?? 'User') ?></div>
                        <div class="user-email"><?= e($currentUser['email'] ?? '') ?></div>
                    </div>
                </div>
            </div>
        </aside>

        <!-- ─── MAIN CONTENT ─── -->
        <main class="main-content" id="mainContent">
            <header class="top-bar" role="banner">
                <div class="top-bar-left">
                    <button type="button" class="hamburger d-lg-none" id="hamburgerBtn"
                            aria-label="Open navigation menu" aria-controls="sidebar" aria-expanded="false">
                        <i class="fas fa-bars" aria-hidden="true"></i>
                    </button>
                    <div class="page-title-area">
                        <h1 class="page-title" id="topPageTitle"><?= e(PAGE_TITLE) ?></h1>
                        <p class="page-subtitle" id="topPageSubtitle"><?= e(PAGE_SUBTITLE) ?></p>
                    </div>
                </div>
                <div class="top-bar-right">
                    <div class="current-date" title="Today's date">
                        <i class="far fa-calendar" aria-hidden="true"></i>
                        <span><?= date('d M Y') ?></span>
                    </div>
                    <button type="button" class="theme-toggle" id="themeToggle"
                            aria-label="Toggle color theme"
                            aria-pressed="<?= $userTheme === 'dark' ? 'true' : 'false' ?>">
                        <i class="fas fa-<?= $userTheme === 'dark' ? 'moon' : 'sun' ?>" aria-hidden="true"></i>
                    </button>
                </div>
            </header>

            <div class="content-wrapper"
                 id="pjaxContent"
                 data-page-id="<?= e(PAGE_ID) ?>"
                 data-page-title="<?= e(PAGE_TITLE) ?>"
                 data-page-subtitle="<?= e(PAGE_SUBTITLE) ?>">
