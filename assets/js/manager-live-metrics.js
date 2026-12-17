(function () {
    'use strict';

    const refreshInterval = 30000;
    const status = document.getElementById('manager-live-status');
    const nodes = Array.from(document.querySelectorAll('[data-live-metric]'));
    const visibleNodes = new WeakSet();
    const initializedNodes = new WeakSet();
    const initialAnimationNodes = new WeakSet();
    let refreshing = false;

    const style = document.createElement('style');
    style.textContent = '@keyframes managerLiveIncrease{0%{opacity:.55;transform:translateY(5px)}45%{opacity:1;transform:translateY(-2px)}100%{opacity:1;transform:translateY(0)}}.manager-live-increased{animation:managerLiveIncrease .65s ease-out}';
    document.head.appendChild(style);

    function formatValue(value, format) {
        const decimals = format === 'million' || format === 'percent' || format === 'hours' ? 1 : 0;
        const number = new Intl.NumberFormat('en-US', {
            minimumFractionDigits: decimals,
            maximumFractionDigits: decimals
        }).format(format === 'million' ? value / 1000000 : value);

        if (format === 'million') return number + 'M VND';
        if (format === 'currency') return number + ' VND';
        if (format === 'percent') return number + '%';
        if (format === 'hours') return number + 'h';
        return number;
    }

    function animateValue(node, from, to) {
        const duration = 850;
        const start = performance.now();
        const format = node.dataset.liveFormat || 'number';
        const generation = String(Date.now()) + Math.random();
        node.classList.remove('manager-live-increased');
        if (to > from) {
            void node.offsetWidth;
            node.classList.add('manager-live-increased');
            window.setTimeout(function () { node.classList.remove('manager-live-increased'); }, duration);
        }

        function frame(now) {
            if (node.dataset.liveAnimation !== generation) return;
            const progress = Math.min(1, (now - start) / duration);
            const eased = 1 - Math.pow(1 - progress, 3);
            const current = from + (to - from) * eased;
            node.textContent = formatValue(current, format);
            if (progress < 1) {
                requestAnimationFrame(frame);
            } else {
                node.textContent = formatValue(to, format);
                node.dataset.liveValue = String(to);
                node.dataset.liveAnimation = '';
            }
        }

        node.dataset.liveAnimation = generation;
        requestAnimationFrame(frame);
    }

    function updateNode(node, value) {
        if (typeof value !== 'number' || !Number.isFinite(value)) {
            node.dataset.liveAnimation = '';
            node.textContent = 'Unavailable';
            node.dataset.liveValue = '';
            return;
        }

        const previous = Number(node.dataset.liveValue);
        const from = Number.isFinite(previous) ? previous : value;
        if (visibleNodes.has(node) && from !== value) {
            animateValue(node, from, value);
        } else {
            node.textContent = formatValue(value, node.dataset.liveFormat || 'number');
            node.dataset.liveValue = String(value);
        }
    }

    function getMetric(data, path) {
        return path.split('.').reduce(function (value, key) {
            return value && Object.prototype.hasOwnProperty.call(value, key) ? value[key] : undefined;
        }, data);
    }

    function updateMetrics(data) {
        nodes.forEach(function (node) {
            const value = getMetric(data, node.dataset.liveMetric);
            if (!initializedNodes.has(node)) {
                initializedNodes.add(node);
                if (typeof value === 'number' && Number.isFinite(value)) {
                    node.dataset.liveValue = String(value);
                    if (visibleNodes.has(node) && !initialAnimationNodes.has(node)) {
                        initialAnimationNodes.add(node);
                        animateValue(node, 0, value);
                    }
                    return;
                }
            }
            updateNode(node, value);
        });
    }

    function updateChart(chart, data) {
        if (!chart || !data) return;
        chart.data.labels = data.labels;
        chart.data.datasets[0].data = data.amounts;
        if (data.counts && chart.data.datasets[1]) {
            chart.data.datasets[1].data = data.counts;
        }
        chart.update('none');
    }

    function updateCharts(data) {
        const charts = window.managerLiveCharts || {};
        updateChart(charts.dashboardMonthly, data.charts.dashboard_monthly);
        updateChart(charts.reportMonthly, data.charts.report_monthly);
        updateChart(charts.channels, data.charts.channels);
    }

    async function refresh() {
        if (refreshing || document.visibilityState === 'hidden') return;
        refreshing = true;
        try {
            const response = await fetch('live_metrics.php', {
                headers: { Accept: 'application/json' },
                cache: 'no-store',
                credentials: 'same-origin'
            });
            if (!response.ok) {
                throw new Error('HTTP ' + response.status);
            }
            const data = await response.json();
            updateMetrics(data);
            updateCharts(data);
            if (status) {
                status.textContent = 'Live · updated ' + new Date(data.updated_at).toLocaleTimeString();
                status.removeAttribute('data-error');
                status.style.color = '';
            }
        } catch (error) {
            console.error('[Manager live metrics] Refresh failed:', error);
            if (status) {
                status.textContent = 'Live update unavailable';
                status.dataset.error = 'true';
                status.style.color = '#b91c1c';
            }
        } finally {
            refreshing = false;
        }
    }

    if ('IntersectionObserver' in window) {
        const observer = new IntersectionObserver(function (entries) {
            entries.forEach(function (entry) {
                const node = entry.target;
                if (!entry.isIntersecting) {
                    visibleNodes.delete(node);
                    return;
                }

                visibleNodes.add(node);
                if (!initialAnimationNodes.has(node)) {
                    initialAnimationNodes.add(node);
                    const value = Number(node.dataset.liveValue);
                    if (Number.isFinite(value)) {
                        animateValue(node, 0, value);
                    }
                }
            });
        }, { threshold: 0.25 });
        nodes.forEach(function (node) { observer.observe(node); });
    } else {
        nodes.forEach(function (node) { visibleNodes.add(node); });
    }

    refresh();
    window.setInterval(refresh, refreshInterval);
    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'visible') refresh();
    });
})();
