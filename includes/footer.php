<?php
/**
 * Footer Template — Shared layout footer, modals, toasts, and page-scoped scripts
 */
$needsCharts = in_array(PAGE_ID, ['dashboard', 'analytics', 'forecast'], true);
?>
            </div><!-- /.content-wrapper -->
        </main>
    </div><!-- /.app-wrapper -->

    <!-- ─── MOBILE BOTTOM NAVIGATION ─── -->
    <nav class="mobile-bottom-nav d-lg-none" aria-label="Quick navigation">
        <a href="dashboard.php" data-nav-page="dashboard" class="<?= PAGE_ID === 'dashboard' ? 'active' : '' ?>" <?= PAGE_ID === 'dashboard' ? 'aria-current="page"' : '' ?>>
            <i class="fas fa-th-large" aria-hidden="true"></i><span>Home</span>
        </a>
        <a href="expenses.php" data-nav-page="expenses" class="<?= PAGE_ID === 'expenses' ? 'active' : '' ?>" <?= PAGE_ID === 'expenses' ? 'aria-current="page"' : '' ?>>
            <i class="fas fa-receipt" aria-hidden="true"></i><span>Expenses</span>
        </a>
        <a href="goals.php" data-nav-page="goals" class="<?= PAGE_ID === 'goals' ? 'active' : '' ?>" <?= PAGE_ID === 'goals' ? 'aria-current="page"' : '' ?>>
            <i class="fas fa-bullseye" aria-hidden="true"></i><span>Goals</span>
        </a>
        <a href="analytics.php" data-nav-page="analytics" class="<?= PAGE_ID === 'analytics' ? 'active' : '' ?>" <?= PAGE_ID === 'analytics' ? 'aria-current="page"' : '' ?>>
            <i class="fas fa-chart-line" aria-hidden="true"></i><span>Analytics</span>
        </a>
        <a href="settings.php" data-nav-page="settings" class="<?= PAGE_ID === 'settings' ? 'active' : '' ?>" <?= PAGE_ID === 'settings' ? 'aria-current="page"' : '' ?>>
            <i class="fas fa-cog" aria-hidden="true"></i><span>Settings</span>
        </a>
    </nav>

    <!-- ─── ACCESSIBLE MODAL ─── -->
    <div class="modal-overlay" id="modalOverlay" role="dialog" aria-modal="true" aria-labelledby="modalTitle" aria-hidden="true">
        <div class="modal-container" id="modalContainer" tabindex="-1">
            <div class="modal-header">
                <h2 class="modal-title" id="modalTitle">Modal</h2>
                <button type="button" class="modal-close" id="modalClose" aria-label="Close modal">
                    <i class="fas fa-times" aria-hidden="true"></i>
                </button>
            </div>
            <div class="modal-body" id="modalBody"></div>
        </div>
    </div>

    <!-- ─── TOAST NOTIFICATIONS ─── -->
    <div class="toast-container" id="toastContainer" aria-live="polite" aria-atomic="true"></div>

    <!-- Core App JS -->
    <script src="<?= e(assetUrl('assets/js/app.js')) ?>" defer></script>

    <?php if ($needsCharts): ?>
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js" defer></script>
    <script src="<?= e(assetUrl('assets/js/charts.js')) ?>" defer></script>
    <?php endif; ?>

    <?php if (PAGE_ID === 'dashboard'): ?>
    <script src="<?= e(assetUrl('assets/js/dashboard.js')) ?>" defer></script>
    <?php endif; ?>
</body>
</html>
