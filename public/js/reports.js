(function () {
    const page = document.querySelector('.rpt-page');
    if (!page) return;

    const config = window.RPTIndex || {};
    const form = document.getElementById('rpt-filter-form');
    const results = document.getElementById('rpt-results');
    const loading = document.getElementById('rpt-loading');
    const clearButton = document.getElementById('rpt-clear');
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content;
    const filterIds = ['from_date', 'to_date', 'location_id', 'resource_category_id', 'status', 'search', 'usage_filter'];
    const placeholders = {
        location_id: 'All locations',
        resource_category_id: 'All Categories',
        status: 'All statuses',
    };
    const pageKeys = ['util_page', 'res_page', 'invoice_page', 'lecturer_page', 'hostel_page', 'canteen_page'];
    const validTabs = ['overview', 'resources', 'bookings', 'financial', 'hostel', 'canteen'];

    let request = null;
    let searchTimer = null;
    const chartInstances = {};

    function normalizeTab(raw) {
        if (raw === 'facility') return 'resources';
        return validTabs.includes(raw) ? raw : 'overview';
    }

    let activeTab = normalizeTab(new URLSearchParams(window.location.search).get('tab'));

    function headers() {
        return {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-CSRF-TOKEN': csrf,
        };
    }

    function ymd(date) {
        const year = date.getFullYear();
        const month = String(date.getMonth() + 1).padStart(2, '0');
        const day = String(date.getDate()).padStart(2, '0');
        return `${year}-${month}-${day}`;
    }

    function presetRange(name) {
        const today = new Date();
        today.setHours(0, 0, 0, 0);
        const from = new Date(today);
        switch (name) {
            case 'today':
                break;
            case 'week': {
                const weekday = today.getDay() || 7;
                from.setDate(today.getDate() - weekday + 1);
                break;
            }
            case 'month':
                from.setDate(1);
                break;
            case 'last30':
                from.setDate(today.getDate() - 29);
                break;
            case 'quarter':
                from.setMonth(Math.floor(today.getMonth() / 3) * 3, 1);
                break;
            default:
                return null;
        }
        return { from: ymd(from), to: ymd(today) };
    }

    function currentParams(extra = {}) {
        const params = {};
        filterIds.forEach((id) => {
            const value = (document.getElementById(id)?.value || '').trim();
            if (value && !(id === 'usage_filter' && value === 'all')) {
                params[id] = value;
            }
        });
        if (activeTab && activeTab !== 'overview') params.tab = activeTab;
        Object.entries(extra).forEach(([key, value]) => {
            if (value) params[key] = value;
        });
        return params;
    }

    function hasFilters() {
        return filterIds.some((id) => {
            const value = (document.getElementById(id)?.value || '').trim();
            return value && !(id === 'usage_filter' && value === 'all');
        });
    }

    function toggleClear() {
        if (clearButton) clearButton.disabled = !hasFilters();
    }

    function setLoading(isLoading) {
        page.classList.toggle('is-loading', isLoading);
        if (loading) loading.hidden = !isLoading;
        if (results) results.classList.toggle('is-loading', isLoading);
    }

    function updateExportLinks(urls) {
        if (!urls) return;
        document.querySelectorAll('.rpt-export-link').forEach((link) => {
            const type = link.dataset.export;
            if (type && urls[type]) link.setAttribute('href', urls[type]);
        });
    }

    function syncFilters(filters, period) {
        if (!filters) return;
        const from = document.getElementById('from_date');
        const to = document.getElementById('to_date');
        const usage = document.getElementById('usage_filter');
        if (from && filters.from_date) from.value = filters.from_date;
        if (to && filters.to_date) to.value = filters.to_date;
        if (usage) usage.value = filters.usage_filter || 'all';

        const datesEl = document.getElementById('rpt-range-dates');
        if (datesEl && filters.from_date && filters.to_date) {
            datesEl.textContent = `${filters.from_date} – ${filters.to_date}`;
        }
        const daysEl = document.getElementById('rpt-range-days');
        if (daysEl && period) {
            daysEl.textContent = `${period.working_days} working days (${period.days_count} calendar days)`;
        }
        highlightPreset();
    }

    function highlightPreset() {
        const from = document.getElementById('from_date')?.value;
        const to = document.getElementById('to_date')?.value;
        document.querySelectorAll('.rpt-preset-pill').forEach((pill) => {
            const range = presetRange(pill.dataset.preset);
            pill.classList.toggle('active', Boolean(range && range.from === from && range.to === to));
        });
    }

    function resizeCharts() {
        Object.values(chartInstances).forEach((chart) => {
            if (chart && typeof chart.resize === 'function') chart.resize();
        });
    }

    function bindTabs() {
        document.querySelectorAll('.rpt-tab').forEach((button) => {
            button.classList.toggle('active', button.dataset.tab === activeTab);
        });
        document.querySelectorAll('.rpt-tab-pane').forEach((pane) => {
            pane.classList.toggle('active', pane.id === `pane-${activeTab}`);
        });
        requestAnimationFrame(resizeCharts);
    }

    function switchTab(nextTab) {
        activeTab = normalizeTab(nextTab);
        bindTabs();
        const next = new URL(window.location.href);
        if (activeTab === 'overview') next.searchParams.delete('tab');
        else next.searchParams.set('tab', activeTab);
        history.replaceState({}, '', `${next.pathname}${next.search}`);
    }

    function destroyCharts() {
        Object.keys(chartInstances).forEach((key) => {
            if (chartInstances[key]) {
                chartInstances[key].destroy();
                delete chartInstances[key];
            }
        });
    }

    function renderCharts(charts) {
        if (typeof Chart === 'undefined' || !charts) return;
        destroyCharts();
        Chart.defaults.animation.duration = 250;

        // 1. Booking Volume Trend (Overview)
        const trendCtx = document.getElementById('trendChart');
        if (trendCtx && charts.trend) {
            chartInstances.trend = new Chart(trendCtx.getContext('2d'), {
                type: 'line',
                data: {
                    labels: charts.trend.labels || [],
                    datasets: [
                        {
                            label: 'Confirmed',
                            data: charts.trend.approved || [],
                            borderColor: '#1769c2',
                            backgroundColor: 'rgba(23,105,194,.12)',
                            fill: true,
                            tension: 0.35,
                            pointRadius: 3,
                        },
                        {
                            label: 'Pending',
                            data: charts.trend.pending || [],
                            borderColor: '#f59e0b',
                            backgroundColor: 'rgba(245,158,11,.08)',
                            fill: false,
                            borderDash: [4, 4],
                            tension: 0.35,
                            pointRadius: 2.5,
                        },
                        {
                            label: 'Cancelled / Rejected',
                            data: charts.trend.cancelled || [],
                            borderColor: '#dc3545',
                            backgroundColor: 'rgba(220,53,69,.07)',
                            fill: true,
                            tension: 0.35,
                            pointRadius: 2.5,
                        },
                    ],
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: { legend: { position: 'top' } },
                    scales: { y: { beginAtZero: true, ticks: { precision: 0 } } },
                },
            });
        }

        // 2. Category Breakdown Doughnut (Overview)
        const catCtx = document.getElementById('catChart');
        if (catCtx && charts.category && (charts.category.series || []).length > 0) {
            chartInstances.category = new Chart(catCtx.getContext('2d'), {
                type: 'doughnut',
                data: {
                    labels: charts.category.labels || [],
                    datasets: [{
                        data: charts.category.series || [],
                        backgroundColor: charts.category.colors || [],
                        borderWidth: 2,
                        borderColor: '#fff',
                    }],
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: { legend: { position: 'bottom', labels: { boxWidth: 12, font: { size: 11 } } } },
                    cutout: '62%',
                },
            });
        }

        // 3. Location Activity Bar Chart (Overview)
        const locCtx = document.getElementById('locationChart');
        if (locCtx && charts.locations && (charts.locations.labels || []).length > 0) {
            chartInstances.locations = new Chart(locCtx.getContext('2d'), {
                type: 'bar',
                data: {
                    labels: charts.locations.labels || [],
                    datasets: [
                        {
                            label: 'Confirmed Bookings',
                            data: charts.locations.bookings || [],
                            backgroundColor: '#1769c2',
                            borderRadius: 6,
                        },
                        {
                            label: 'Booked Hours',
                            data: charts.locations.hours || [],
                            backgroundColor: '#16a77a',
                            borderRadius: 6,
                        },
                    ],
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: { legend: { position: 'top' } },
                    scales: { y: { beginAtZero: true, ticks: { precision: 0 } } },
                },
            });
        }

        // 4. Top 10 Used Resources Horizontal Bar (Resource Usage)
        const topCtx = document.getElementById('topResourcesChart');
        if (topCtx && charts.top_resources && (charts.top_resources.labels || []).length > 0) {
            chartInstances.topResources = new Chart(topCtx.getContext('2d'), {
                type: 'bar',
                data: {
                    labels: charts.top_resources.labels || [],
                    datasets: [{
                        label: 'Booked Hours',
                        data: charts.top_resources.hours || [],
                        backgroundColor: '#1769c2',
                        borderRadius: 6,
                    }],
                },
                options: {
                    indexAxis: 'y',
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: { legend: { display: false } },
                    scales: { x: { beginAtZero: true } },
                },
            });
        }

        // 5. 6-Month Resource Invoice Revenue Stacked Bar (Finance)
        const revCtx = document.getElementById('revenueChart');
        if (revCtx && charts.revenue) {
            chartInstances.revenue = new Chart(revCtx.getContext('2d'), {
                type: 'bar',
                data: {
                    labels: charts.revenue.labels || [],
                    datasets: [
                        {
                            label: 'Paid (LKR)',
                            data: charts.revenue.paid || [],
                            backgroundColor: '#16a77a',
                            borderRadius: 5,
                        },
                        {
                            label: 'Unpaid (LKR)',
                            data: charts.revenue.unpaid || [],
                            backgroundColor: '#f59e0b',
                            borderRadius: 5,
                        },
                    ],
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: { legend: { position: 'top' } },
                    scales: {
                        x: { stacked: true },
                        y: { stacked: true, beginAtZero: true },
                    },
                },
            });
        }

        // 6. Canteen Meal Demand Bar Chart (Canteen)
        const canteenCtx = document.getElementById('canteenTrendChart');
        if (canteenCtx && charts.canteen_trend) {
            chartInstances.canteen = new Chart(canteenCtx.getContext('2d'), {
                type: 'bar',
                data: {
                    labels: charts.canteen_trend.labels || [],
                    datasets: [{
                        label: 'Meals Requested',
                        data: charts.canteen_trend.meals || [],
                        backgroundColor: '#d97706',
                        borderRadius: 5,
                    }],
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: { legend: { display: false } },
                    scales: { y: { beginAtZero: true, ticks: { precision: 0 } } },
                },
            });
        }
    }

    function applyPayload(payload, url) {
        if (payload.html && results) results.innerHTML = payload.html;
        bindTabs();
        renderCharts(payload.charts);
        updateExportLinks(payload.export);
        syncFilters(payload.filters, payload.data?.period);
        toggleClear();
        if (url) history.replaceState({}, '', url);
    }

    function fetchReport(url) {
        const target = url || `${config.feed}?${new URLSearchParams(currentParams())}`;
        if (request) request.abort();
        request = new AbortController();
        setLoading(true);
        fetch(target, { headers: headers(), signal: request.signal, credentials: 'same-origin' })
            .then((response) => {
                if (!response.ok) throw new Error('Unable to load reports.');
                return response.json();
            })
            .then((payload) => {
                const next = new URL(config.url, window.location.origin);
                Object.entries(currentParams()).forEach(([key, value]) => next.searchParams.set(key, value));
                const source = url ? new URL(url, window.location.origin) : null;
                pageKeys.forEach((key) => {
                    const value = source?.searchParams.get(key);
                    if (value) next.searchParams.set(key, value);
                });
                applyPayload(payload, `${next.pathname}${next.search}`);
            })
            .catch((error) => {
                if (error.name !== 'AbortError') console.error(error);
            })
            .finally(() => setLoading(false));
    }

    form?.addEventListener('submit', (event) => {
        event.preventDefault();
        fetchReport();
    });

    clearButton?.addEventListener('click', () => {
        document.getElementById('search').value = '';
        document.getElementById('from_date').value = '';
        document.getElementById('to_date').value = '';
        const usage = document.getElementById('usage_filter');
        if (usage) usage.value = 'all';
        Object.entries(placeholders).forEach(([id, label]) => window.RMSelect?.setValue(id, '', label));
        toggleClear();
        fetchReport(config.feed);
    });

    document.getElementById('search')?.addEventListener('input', () => {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(() => fetchReport(), 400);
        toggleClear();
    });

    ['from_date', 'to_date', 'location_id', 'resource_category_id', 'status'].forEach((id) => {
        document.getElementById(id)?.addEventListener('change', () => {
            toggleClear();
            fetchReport();
        });
    });

    document.querySelectorAll('.rpt-preset-pill').forEach((pill) => {
        pill.addEventListener('click', () => {
            const range = presetRange(pill.dataset.preset);
            if (!range) return;
            document.getElementById('from_date').value = range.from;
            document.getElementById('to_date').value = range.to;
            toggleClear();
            fetchReport();
        });
    });

    results?.addEventListener('click', (event) => {
        const tab = event.target.closest('.rpt-tab');
        if (tab) {
            event.preventDefault();
            switchTab(tab.dataset.tab || 'overview');
            return;
        }

        const jumpCard = event.target.closest('[data-jump-tab]');
        if (jumpCard) {
            event.preventDefault();
            switchTab(jumpCard.dataset.jumpTab);
            document.getElementById('rptTabBar')?.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            return;
        }

        const usageBtn = event.target.closest('[data-usage-filter]');
        if (usageBtn) {
            event.preventDefault();
            const usageInput = document.getElementById('usage_filter');
            if (usageInput) usageInput.value = usageBtn.dataset.usageFilter || 'all';
            toggleClear();
            fetchReport();
            return;
        }

        const pageLink = event.target.closest('[data-rpt-page]');
        if (pageLink) {
            event.preventDefault();
            const url = new URL(pageLink.href, window.location.origin);
            url.pathname = new URL(config.feed, window.location.origin).pathname;
            if (activeTab && activeTab !== 'overview') url.searchParams.set('tab', activeTab);
            fetchReport(url.toString());
        }
    });

    function clearChartPrintImages() {
        document.querySelectorAll('img.rpt-chart-print').forEach((el) => el.remove());
    }

    function snapshotCharts() {
        clearChartPrintImages();
        const panes = Array.from(document.querySelectorAll('.rpt-tab-pane'));
        const saved = panes.map((pane) => pane.classList.contains('active'));

        Object.keys(chartInstances).forEach((key) => {
            const chart = chartInstances[key];
            if (!chart || !chart.canvas || typeof chart.toBase64Image !== 'function') return;

            const pane = chart.canvas.closest('.rpt-tab-pane');
            panes.forEach((item) => item.classList.toggle('active', item === pane));

            try {
                chart.options.animation = false;
                chart.resize();
                if (typeof chart.update === 'function') chart.update('none');
                if ((chart.canvas.width || 0) < 8 || (chart.canvas.height || 0) < 8) return;
                const img = document.createElement('img');
                img.className = 'rpt-chart-print';
                img.alt = '';
                img.src = chart.toBase64Image('image/png', 0.85);
                chart.canvas.insertAdjacentElement('afterend', img);
            } catch (error) {
                console.error(error);
            } finally {
                if (chart.options) chart.options.animation = { duration: 250 };
            }
        });

        panes.forEach((pane, index) => pane.classList.toggle('active', saved[index]));
    }

    document.getElementById('rpt-print')?.addEventListener('click', () => {
        snapshotCharts();
        window.print();
    });

    bindTabs();
    renderCharts(config.charts);
    updateExportLinks(config.export);
    highlightPreset();
    toggleClear();
})();
