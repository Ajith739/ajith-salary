/**
 * Dashboard Page Logic
 * Supports both initial load and PJAX partial-page swaps cleanly.
 */
(function() {
    'use strict';

    function initDashboardCharts() {
        if (!window.DASHBOARD_DATA || !window.FinanceCharts) return;
        const cashCanvas = document.getElementById('cashFlowChart');
        const donutCanvas = document.getElementById('expenseDonutChart');
        if (!cashCanvas && !donutCanvas) return;

        const { chartData, expenseCategories } = window.DASHBOARD_DATA;

        if (cashCanvas) {
            window.FinanceCharts.observeAndRender('cashFlowChart', () => {
                window.FinanceCharts.createCashFlowChart('cashFlowChart', chartData);
            });
        }
        if (donutCanvas) {
            window.FinanceCharts.observeAndRender('expenseDonutChart', () => {
                window.FinanceCharts.createExpenseDonutChart('expenseDonutChart', expenseCategories);
            });
        }
    }

    window.initDashboardCharts = initDashboardCharts;

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initDashboardCharts);
    } else {
        initDashboardCharts();
    }
    window.addEventListener('myfinance:pageload', initDashboardCharts);
})();
