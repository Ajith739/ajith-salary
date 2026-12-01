/**
 * Dashboard Page Logic
 * Renders cash flow and expense breakdown charts with lazy observation & theme sync.
 */
document.addEventListener('DOMContentLoaded', () => {
    if (!window.DASHBOARD_DATA || !window.FinanceCharts) return;

    const { chartData, expenseCategories } = window.DASHBOARD_DATA;

    window.FinanceCharts.observeAndRender('cashFlowChart', () => {
        window.FinanceCharts.createCashFlowChart('cashFlowChart', chartData);
    });

    window.FinanceCharts.observeAndRender('expenseDonutChart', () => {
        window.FinanceCharts.createExpenseDonutChart('expenseDonutChart', expenseCategories);
    });
});
