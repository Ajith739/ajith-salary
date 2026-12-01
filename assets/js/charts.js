/**
 * Charts Engine — Chart.js Helpers
 * Restrained fintech palette, INR notation, instance lifecycle management,
 * empty-state handling, lazy rendering, and live theme synchronization.
 */
window.FinanceCharts = (function() {
    'use strict';

    const instances = new Map();
    const renderers = [];
    let observer = null;

    function formatINR(val) {
        if (typeof val !== 'number') val = parseFloat(val) || 0;
        const neg = val < 0;
        val = Math.abs(Math.round(val));
        const s = val.toString();
        const last3 = s.substring(s.length - 3);
        const other = s.substring(0, s.length - 3);
        const formatted = other !== '' ? other.replace(/\B(?=(\d{2})+(?!\d))/g, ',') + ',' + last3 : last3;
        return (neg ? '-' : '') + '₹' + formatted;
    }

    function formatCompactINR(val) {
        const abs = Math.abs(val);
        const sign = val < 0 ? '-' : '';
        if (abs >= 100000) return sign + '₹' + (abs / 100000).toFixed(1) + 'L';
        if (abs >= 1000) return sign + '₹' + (abs / 1000).toFixed(0) + 'k';
        return sign + '₹' + Math.round(abs);
    }

    const isDark = () => document.documentElement.getAttribute('data-theme') === 'dark';

    function getThemeColors() {
        const dark = isDark();
        return {
            grid: dark ? 'rgba(148, 163, 184, 0.12)' : 'rgba(15, 23, 42, 0.07)',
            text: dark ? '#94A3B8' : '#64748B',
            surface: dark ? '#111827' : '#FFFFFF',
            tooltipBg: dark ? '#1E293B' : '#0F172A',
            tooltipBorder: dark ? '#334155' : '#1E293B',
            primary: dark ? '#818CF8' : '#4F46E5',
            success: dark ? '#10B981' : '#059669',
            danger: dark ? '#EF4444' : '#DC2626',
            warning: dark ? '#F59E0B' : '#D97706',
            info: dark ? '#38BDF8' : '#0284C7'
        };
    }

    function destroyChart(canvasId) {
        const existing = instances.get(canvasId);
        if (existing) {
            existing.destroy();
            instances.delete(canvasId);
        }
    }

    function destroyAll() {
        instances.forEach(chart => {
            try { chart.destroy(); } catch (e) {}
        });
        instances.clear();
        renderers.length = 0;
        if (observer) {
            observer.disconnect();
            observer = null;
        }
    }

    function showEmptyChartState(canvas, message) {
        const parent = canvas.parentElement;
        if (!parent) return;
        canvas.style.display = 'none';
        let empty = parent.querySelector('.chart-empty-state');
        if (!empty) {
            empty = document.createElement('div');
            empty.className = 'empty-state chart-empty-state';
            empty.style.height = '100%';
            empty.style.display = 'flex';
            empty.style.flexDirection = 'column';
            empty.style.alignItems = 'center';
            empty.style.justifyContent = 'center';
            empty.innerHTML = '<i class="fas fa-chart-bar" aria-hidden="true"></i><p></p>';
            parent.appendChild(empty);
        }
        empty.querySelector('p').textContent = message;
    }

    function clearEmptyChartState(canvas) {
        canvas.style.display = '';
        const empty = canvas.parentElement?.querySelector('.chart-empty-state');
        if (empty) empty.remove();
    }

    function observeAndRender(canvasId, renderFn) {
        const canvas = document.getElementById(canvasId);
        if (!canvas) return;
        renderers.push({ canvasId, renderFn });

        if ('IntersectionObserver' in window) {
            if (!observer) {
                observer = new IntersectionObserver((entries, obs) => {
                    entries.forEach(entry => {
                        if (entry.isIntersecting) {
                            obs.unobserve(entry.target);
                            const item = renderers.find(r => r.canvasId === entry.target.id);
                            if (item) item.renderFn();
                        }
                    });
                }, { rootMargin: '120px' });
            }
            observer.observe(canvas);
        } else {
            renderFn();
        }
    }

    window.addEventListener('myfinance:themechange', () => {
        renderers.forEach(item => {
            if (document.getElementById(item.canvasId)) {
                try { item.renderFn(); } catch (e) {}
            }
        });
    });

    function createCashFlowChart(canvasId, chartData) {
        const canvas = document.getElementById(canvasId);
        if (!canvas) return null;
        destroyChart(canvasId);

        if (!chartData || !chartData.length) {
            showEmptyChartState(canvas, 'No cash flow data available for this period.');
            return null;
        }
        clearEmptyChartState(canvas);

        const c = getThemeColors();
        const chart = new Chart(canvas.getContext('2d'), {
            type: 'line',
            data: {
                labels: chartData.map(d => d.label),
                datasets: [
                    {
                        label: 'Income',
                        data: chartData.map(d => d.income),
                        borderColor: c.success,
                        backgroundColor: 'rgba(5, 150, 105, 0.08)',
                        fill: true,
                        tension: 0.3,
                        borderWidth: 2,
                        pointBackgroundColor: c.success,
                        pointRadius: 3,
                        pointHoverRadius: 5
                    },
                    {
                        label: 'Expenses',
                        data: chartData.map(d => d.expenses),
                        borderColor: c.danger,
                        backgroundColor: 'rgba(220, 38, 38, 0.08)',
                        fill: true,
                        tension: 0.3,
                        borderWidth: 2,
                        pointBackgroundColor: c.danger,
                        pointRadius: 3,
                        pointHoverRadius: 5
                    },
                    {
                        label: 'Savings',
                        data: chartData.map(d => d.savings),
                        borderColor: c.primary,
                        backgroundColor: 'transparent',
                        borderDash: [5, 5],
                        tension: 0.3,
                        borderWidth: 2,
                        pointBackgroundColor: c.primary,
                        pointRadius: 2.5,
                        pointHoverRadius: 5
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                animation: false,
                interaction: { intersect: false, mode: 'index' },
                plugins: {
                    legend: {
                        position: 'top',
                        align: 'end',
                        labels: {
                            color: c.text,
                            font: { family: 'Inter', size: 12, weight: 500 },
                            usePointStyle: true,
                            pointStyle: 'circle',
                            boxWidth: 8,
                            padding: 14
                        }
                    },
                    tooltip: {
                        backgroundColor: c.tooltipBg,
                        titleColor: '#F1F5F9',
                        bodyColor: '#E2E8F0',
                        borderColor: c.tooltipBorder,
                        borderWidth: 1,
                        padding: 10,
                        cornerRadius: 8,
                        callbacks: {
                            label: (context) => ' ' + context.dataset.label + ': ' + formatINR(context.raw)
                        }
                    }
                },
                scales: {
                    x: {
                        grid: { display: false },
                        ticks: { color: c.text, font: { family: 'Inter', size: 11 } }
                    },
                    y: {
                        grid: { color: c.grid },
                        border: { display: false },
                        ticks: {
                            color: c.text,
                            font: { family: 'Inter', size: 11 },
                            callback: (val) => formatCompactINR(val)
                        }
                    }
                }
            }
        });

        instances.set(canvasId, chart);
        return chart;
    }

    function createExpenseDonutChart(canvasId, categories) {
        const canvas = document.getElementById(canvasId);
        if (!canvas) return null;
        destroyChart(canvasId);

        const valid = (categories || []).filter(cat => (parseFloat(cat.total) || 0) > 0);
        if (!valid.length) {
            showEmptyChartState(canvas, 'No expenses recorded for this period.');
            return null;
        }
        clearEmptyChartState(canvas);

        const c = getThemeColors();
        const palette = [
            '#4F46E5', '#0284C7', '#059669', '#D97706', '#DC2626',
            '#7C3AED', '#0D9488', '#DB2777', '#2563EB', '#64748B'
        ];

        const chart = new Chart(canvas.getContext('2d'), {
            type: 'doughnut',
            data: {
                labels: valid.map(cat => cat.category || cat.name),
                datasets: [{
                    data: valid.map(cat => parseFloat(cat.total) || 0),
                    backgroundColor: valid.map((_, idx) => palette[idx % palette.length]),
                    borderWidth: 2,
                    borderColor: c.surface,
                    hoverOffset: 4
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                animation: false,
                cutout: '68%',
                plugins: {
                    legend: {
                        position: window.innerWidth < 540 ? 'bottom' : 'right',
                        labels: {
                            color: c.text,
                            font: { family: 'Inter', size: 11.5, weight: 500 },
                            usePointStyle: true,
                            pointStyle: 'circle',
                            boxWidth: 8,
                            padding: 12
                        }
                    },
                    tooltip: {
                        backgroundColor: c.tooltipBg,
                        titleColor: '#F1F5F9',
                        bodyColor: '#E2E8F0',
                        borderColor: c.tooltipBorder,
                        borderWidth: 1,
                        padding: 10,
                        cornerRadius: 8,
                        callbacks: {
                            label: (context) => {
                                const total = context.dataset.data.reduce((a, b) => a + b, 0);
                                const val = context.raw;
                                const pct = total > 0 ? ((val / total) * 100).toFixed(1) : 0;
                                return ' ' + context.label + ': ' + formatINR(val) + ' (' + pct + '%)';
                            }
                        }
                    }
                }
            }
        });

        instances.set(canvasId, chart);
        return chart;
    }

    function createCumulativeSavingsChart(canvasId, cumulativeData) {
        const canvas = document.getElementById(canvasId);
        if (!canvas) return null;
        destroyChart(canvasId);

        if (!cumulativeData || !cumulativeData.length) {
            showEmptyChartState(canvas, 'No savings history available yet.');
            return null;
        }
        clearEmptyChartState(canvas);

        const c = getThemeColors();
        const chart = new Chart(canvas.getContext('2d'), {
            data: {
                labels: cumulativeData.map(d => d.label),
                datasets: [
                    {
                        type: 'line',
                        label: 'Cumulative Savings',
                        data: cumulativeData.map(d => parseFloat(d.cumulative_savings) || 0),
                        borderColor: c.success,
                        backgroundColor: 'rgba(5, 150, 105, 0.10)',
                        fill: true,
                        tension: 0.3,
                        borderWidth: 2.5,
                        pointBackgroundColor: c.success,
                        pointRadius: 3.5,
                        pointHoverRadius: 5.5,
                        order: 1
                    },
                    {
                        type: 'bar',
                        label: 'Monthly Saved',
                        data: cumulativeData.map(d => parseFloat(d.monthly_savings) || 0),
                        backgroundColor: isDark() ? 'rgba(129, 140, 248, 0.32)' : 'rgba(79, 70, 229, 0.20)',
                        borderColor: c.primary,
                        borderWidth: 1,
                        borderRadius: 4,
                        order: 2
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                animation: false,
                interaction: { intersect: false, mode: 'index' },
                plugins: {
                    legend: {
                        position: 'top',
                        align: 'end',
                        labels: {
                            color: c.text,
                            font: { family: 'Inter', size: 12, weight: 500 },
                            usePointStyle: true,
                            pointStyle: 'circle',
                            boxWidth: 8,
                            padding: 14
                        }
                    },
                    tooltip: {
                        backgroundColor: c.tooltipBg,
                        titleColor: '#F1F5F9',
                        bodyColor: '#E2E8F0',
                        borderColor: c.tooltipBorder,
                        borderWidth: 1,
                        padding: 10,
                        cornerRadius: 8,
                        callbacks: {
                            label: (context) => ' ' + context.dataset.label + ': ' + formatINR(context.raw)
                        }
                    }
                },
                scales: {
                    x: {
                        grid: { display: false },
                        ticks: { color: c.text, font: { family: 'Inter', size: 11 } }
                    },
                    y: {
                        grid: { color: c.grid },
                        border: { display: false },
                        ticks: {
                            color: c.text,
                            font: { family: 'Inter', size: 11 },
                            callback: (val) => formatCompactINR(val)
                        }
                    }
                }
            }
        });

        instances.set(canvasId, chart);
        return chart;
    }

    function createBarChart(canvasId, labels, values, datasetLabel) {
        const canvas = document.getElementById(canvasId);
        if (!canvas) return null;
        destroyChart(canvasId);

        if (!labels || !labels.length) {
            showEmptyChartState(canvas, 'No data recorded yet.');
            return null;
        }
        clearEmptyChartState(canvas);

        const c = getThemeColors();
        const palette = ['#4F46E5', '#059669', '#D97706', '#0284C7', '#7C3AED'];
        const chart = new Chart(canvas.getContext('2d'), {
            type: 'bar',
            data: {
                labels: labels,
                datasets: [{
                    label: datasetLabel || 'Amount',
                    data: values,
                    backgroundColor: labels.map((_, idx) => palette[idx % palette.length]),
                    borderRadius: 6,
                    maxBarThickness: 48
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                animation: false,
                plugins: {
                    legend: { display: false },
                    tooltip: {
                        backgroundColor: c.tooltipBg,
                        titleColor: '#F1F5F9',
                        bodyColor: '#E2E8F0',
                        borderColor: c.tooltipBorder,
                        borderWidth: 1,
                        padding: 10,
                        cornerRadius: 8,
                        callbacks: {
                            label: (ctx) => ' ' + formatINR(ctx.raw)
                        }
                    }
                },
                scales: {
                    x: {
                        grid: { display: false },
                        ticks: { color: c.text, font: { family: 'Inter', size: 11 } }
                    },
                    y: {
                        grid: { color: c.grid },
                        border: { display: false },
                        ticks: {
                            color: c.text,
                            font: { family: 'Inter', size: 11 },
                            callback: (val) => formatCompactINR(val)
                        }
                    }
                }
            }
        });

        instances.set(canvasId, chart);
        return chart;
    }

    function createForecastChart(canvasId, forecast) {
        const canvas = document.getElementById(canvasId);
        if (!canvas) return null;
        destroyChart(canvasId);

        if (!forecast || !forecast.length) {
            showEmptyChartState(canvas, 'No forecast projection data available.');
            return null;
        }
        clearEmptyChartState(canvas);

        const c = getThemeColors();
        const chart = new Chart(canvas.getContext('2d'), {
            type: 'line',
            data: {
                labels: forecast.map(f => f.month_name),
                datasets: [
                    {
                        label: 'Projected Balance',
                        data: forecast.map(f => f.balance),
                        borderColor: c.primary,
                        backgroundColor: isDark() ? 'rgba(129, 140, 248, 0.12)' : 'rgba(79, 70, 229, 0.08)',
                        fill: true,
                        tension: 0.3,
                        borderWidth: 2.5,
                        pointBackgroundColor: c.primary,
                        pointRadius: 3.5
                    },
                    {
                        label: 'Projected Monthly Savings',
                        data: forecast.map(f => f.savings),
                        borderColor: c.success,
                        backgroundColor: 'transparent',
                        borderDash: [4, 4],
                        tension: 0.3,
                        borderWidth: 2,
                        pointBackgroundColor: c.success,
                        pointRadius: 3
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                animation: false,
                interaction: { mode: 'index', intersect: false },
                plugins: {
                    legend: {
                        position: 'top',
                        align: 'end',
                        labels: {
                            color: c.text,
                            font: { family: 'Inter', size: 12, weight: 500 },
                            usePointStyle: true,
                            pointStyle: 'circle',
                            boxWidth: 8,
                            padding: 14
                        }
                    },
                    tooltip: {
                        backgroundColor: c.tooltipBg,
                        titleColor: '#F1F5F9',
                        bodyColor: '#E2E8F0',
                        borderColor: c.tooltipBorder,
                        borderWidth: 1,
                        padding: 10,
                        cornerRadius: 8,
                        callbacks: {
                            label: (ctx) => ' ' + ctx.dataset.label + ': ' + formatINR(ctx.raw)
                        }
                    }
                },
                scales: {
                    x: {
                        grid: { display: false },
                        ticks: { color: c.text, font: { family: 'Inter', size: 11 } }
                    },
                    y: {
                        grid: { color: c.grid },
                        border: { display: false },
                        ticks: {
                            color: c.text,
                            font: { family: 'Inter', size: 11 },
                            callback: (val) => formatCompactINR(val)
                        }
                    }
                }
            }
        });

        instances.set(canvasId, chart);
        return chart;
    }

    return {
        formatINR,
        destroyAll,
        observeAndRender,
        createCashFlowChart,
        createExpenseDonutChart,
        createCumulativeSavingsChart,
        createBarChart,
        createForecastChart
    };
})();
