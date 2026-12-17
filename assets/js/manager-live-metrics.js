(function () {
    'use strict';

    const refreshInterval = 30000;
    const status = document.getElementById('manager-live-status');
    const nodes = Array.from(document.querySelectorAll('[data-live-metric]'));
    const visibleNodes = new WeakSet();
    const initializedNodes = new WeakSet();
    const initialAnimationNodes = new WeakSet();
    const recentDonationsBody = document.getElementById('manager-recent-donations');
    let refreshing = false;
    let recentDonationsSignature = null;

    const style = document.createElement('style');
    style.textContent = '@keyframes managerLiveIncrease{0%{opacity:.55;transform:translateY(5px)}45%{opacity:1;transform:translateY(-2px)}100%{opacity:1;transform:translateY(0)}}.manager-live-increased{animation:managerLiveIncrease .65s ease-out}@keyframes managerLiveRowUpdate{0%{opacity:.5;transform:translateY(4px);background-color:#dcfce7}100%{opacity:1;transform:translateY(0);background-color:transparent}}.manager-live-row-updated{animation:managerLiveRowUpdate .7s ease-out}';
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

    function createCell(styleText, text) {
        const cell = document.createElement('td');
        cell.style.cssText = styleText;
        cell.textContent = text;
        return cell;
    }

    function formatRecentDate(value) {
        const match = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(value || ''));
        return match ? `${match[3]}/${match[2]}/${match[1]}` : '—';
    }

    function createRecentDonationRow(donation, previousStatus) {
        const row = document.createElement('tr');
        const donationId = String(donation.id);
        const donationStatus = String(donation.status || 'pending').toLowerCase();
        const donorName = donation.is_anonymous
            ? 'Anonymous'
            : (String(donation.donor_name || '').trim() || 'Donor');
        const campaignTitle = String(donation.campaign_title || 'General');
        const amount = Number(donation.amount);
        const amountInThousands = Number.isFinite(amount)
            ? Math.round(amount / 1000).toLocaleString('en-US')
            : '—';
        const statusStyles = {
            verified: ['#dcfce7', '#15803d', 'Verified'],
            rejected: ['#fee2e2', '#991b1b', 'Rejected']
        };
        const [statusBackground, statusColor, statusLabel] = statusStyles[donationStatus]
            || ['#fef9c3', '#854d0e', 'Pending'];

        row.dataset.donationId = donationId;
        row.dataset.donationStatus = donationStatus;
        row.style.borderBottom = '1px solid #f9fafb';
        row.onmouseover = function () { row.style.background = '#fafbff'; };
        row.onmouseout = function () { row.style.background = 'white'; };
        if (previousStatus !== null && previousStatus !== donationStatus) {
            row.classList.add('manager-live-row-updated');
        }

        const donorCell = document.createElement('td');
        donorCell.style.padding = '10px 14px';
        const donorWrap = document.createElement('div');
        donorWrap.style.cssText = 'display:flex;align-items:center;gap:7px';
        const avatar = document.createElement('div');
        avatar.style.cssText = 'width:26px;height:26px;border-radius:50%;background:linear-gradient(135deg,#3b82f6,#1447c0);display:flex;align-items:center;justify-content:center;font-size:.62rem;font-weight:800;color:white;flex-shrink:0';
        avatar.textContent = Array.from(donorName)[0].toUpperCase();
        const donorLabel = document.createElement('span');
        donorLabel.style.cssText = 'font-size:.77rem;font-weight:600;color:#0f172a;white-space:nowrap';
        donorLabel.textContent = donorName;
        donorWrap.append(avatar, donorLabel);
        donorCell.appendChild(donorWrap);
        row.appendChild(donorCell);

        row.appendChild(createCell(
            'padding:10px 14px;font-size:.74rem;color:#64748b;max-width:120px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap',
            campaignTitle
        ));

        const amountCell = document.createElement('td');
        amountCell.style.cssText = 'padding:10px 14px;white-space:nowrap';
        const amountLabel = document.createElement('span');
        amountLabel.style.cssText = 'font-size:.8rem;font-weight:800;color:#15803d';
        amountLabel.textContent = amountInThousands + 'K';
        const currencyLabel = document.createElement('span');
        currencyLabel.style.cssText = 'font-size:.66rem;color:#94a3b8';
        currencyLabel.textContent = ' VND';
        amountCell.append(amountLabel, currencyLabel);
        row.appendChild(amountCell);

        const statusCell = document.createElement('td');
        statusCell.style.padding = '10px 14px';
        const statusBadge = document.createElement('span');
        statusBadge.dataset.donationStatusLabel = '';
        statusBadge.style.cssText = `background:${statusBackground};color:${statusColor};padding:2px 8px;border-radius:20px;font-size:.67rem;font-weight:700`;
        statusBadge.textContent = statusLabel;
        statusCell.appendChild(statusBadge);
        row.appendChild(statusCell);

        row.appendChild(createCell(
            'padding:10px 14px;font-size:.72rem;color:#94a3b8;white-space:nowrap',
            formatRecentDate(donation.created_at)
        ));

        return row;
    }

    function updateRecentDonations(donations) {
        if (!recentDonationsBody) return;

        const signature = JSON.stringify(donations);
        if (signature === recentDonationsSignature) return;
        recentDonationsSignature = signature;

        const existingRows = new Map(
            Array.from(recentDonationsBody.querySelectorAll('tr[data-donation-id]'))
                .map(function (row) { return [row.dataset.donationId, row.dataset.donationStatus]; })
        );
        const rows = donations.map(function (donation) {
            const id = String(donation.id);
            const previousStatus = existingRows.has(id) ? existingRows.get(id) : null;
            return createRecentDonationRow(donation, previousStatus);
        });

        if (rows.length === 0) {
            const emptyRow = document.createElement('tr');
            emptyRow.dataset.emptyState = 'true';
            const emptyCell = createCell(
                'padding:32px;text-align:center;color:#94a3b8;font-size:.79rem',
                'No donations yet'
            );
            emptyCell.colSpan = 5;
            emptyRow.appendChild(emptyCell);
            rows.push(emptyRow);
        }

        recentDonationsBody.replaceChildren(...rows);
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
            if (!Array.isArray(data.recent_donations)) {
                throw new Error('Recent donations were missing from the live response.');
            }
            updateRecentDonations(data.recent_donations);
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
