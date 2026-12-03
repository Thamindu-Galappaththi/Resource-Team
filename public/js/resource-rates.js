(function () {
    const page = document.querySelector('.rr-admin');
    if (!page) {
        return;
    }
    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content || '';

    const catalogNode = document.getElementById('rr-catalog');
    const catalog = catalogNode ? JSON.parse(catalogNode.textContent) : { types: [], categories: [], locations: [] };

    function typesFor(categoryId) {
        return (catalog.types || [])
            .filter((item) => !categoryId || String(item.category) === String(categoryId))
            .map((item) => ({ value: String(item.value), label: item.label }));
    }

    function syncTypes(categorySelectId, typeSelectId, placeholder, requireCategory) {
        if (!window.RMSelect || !document.getElementById(typeSelectId)) {
            return;
        }
        const categoryId = window.RMSelect.getValue(categorySelectId);
        window.RMSelect.setOptions(typeSelectId, typesFor(categoryId), placeholder, {
            disabled: Boolean(requireCategory) && !categoryId,
            placeholderValue: '',
        });
    }

    function bindCategoryTypes(categorySelectId, typeSelectId, placeholder, requireCategory) {
        const input = document.getElementById(categorySelectId);
        if (!input || !document.getElementById(typeSelectId)) {
            return;
        }
        syncTypes(categorySelectId, typeSelectId, placeholder, requireCategory);
        input.addEventListener('change', () => syncTypes(categorySelectId, typeSelectId, placeholder, requireCategory));
    }

    if (window.RMSelect) {
        bindCategoryTypes('rr-resource-category', 'rr-type', 'Select type', true);
        bindCategoryTypes('rr-edit-category', 'rr-edit-type', 'Select type', true);
        bindCategoryTypes('rr-category-filter', 'rr-type-filter', 'All types', false);
    }

    function sectionTarget(section) {
        return {
            rate_history: 'rr-rate-history',
            rate_catalog: 'rr-rate-catalog',
        }[section] || null;
    }

    const sectionRequests = {};

    function loadSection(section, href) {
        const targetId = sectionTarget(section);
        const target = targetId ? document.getElementById(targetId) : null;
        if (!target) {
            window.location.href = href;
            return;
        }
        const requestId = (sectionRequests[section] = (sectionRequests[section] || 0) + 1);
        const url = new URL(href, window.location.origin);
        url.searchParams.set('section', section);
        target.classList.add('is-loading');
        fetch(url.toString(), {
            headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'text/html' },
        }).then((response) => {
            if (!response.ok) {
                throw new Error('Could not load that section.');
            }
            return response.text();
        }).then((html) => {
            if (sectionRequests[section] !== requestId) {
                return;
            }
            target.innerHTML = html;
            history.replaceState({}, '', href);
        }).catch(() => {
            if (sectionRequests[section] !== requestId) {
                return;
            }
            window.location.href = href;
        }).finally(() => {
            if (sectionRequests[section] === requestId) {
                target.classList.remove('is-loading');
            }
        });
    }

    const searchForm = page.querySelector('[data-rr-catalog-search]');
    const search = document.getElementById('rr-rate-search');
    const categoryFilter = document.getElementById('rr-category-filter');
    const typeFilter = document.getElementById('rr-type-filter');
    const statusFilter = document.getElementById('rr-status-filter');
    const perPageFilter = document.getElementById('rr-per-page');
    const clearFilters = document.getElementById('rr-clear-filters');
    let searchTimer = null;
    let clearingFilters = false;

    function catalogFilterUrl() {
        const url = new URL(window.location.href);
        url.searchParams.delete('section');
        const query = search ? search.value.trim() : '';
        if (query) {
            url.searchParams.set('catalog_search', query);
        } else {
            url.searchParams.delete('catalog_search');
        }
        const category = categoryFilter && window.RMSelect ? window.RMSelect.getValue('rr-category-filter') : '';
        if (category) {
            url.searchParams.set('catalog_category', category);
        } else {
            url.searchParams.delete('catalog_category');
        }
        const type = typeFilter && window.RMSelect ? window.RMSelect.getValue('rr-type-filter') : '';
        if (type) {
            url.searchParams.set('catalog_type', type);
        } else {
            url.searchParams.delete('catalog_type');
        }
        const status = statusFilter && window.RMSelect ? window.RMSelect.getValue('rr-status-filter') : 'active';
        if (status && status !== 'active') {
            url.searchParams.set('catalog_status', status);
        } else {
            url.searchParams.delete('catalog_status');
        }
        const location = page.dataset.catalogLocation || '';
        if (location) url.searchParams.set('catalog_location', location); else url.searchParams.delete('catalog_location');
        if (perPageFilter?.value && perPageFilter.value !== '10') url.searchParams.set('catalog_per_page', perPageFilter.value); else url.searchParams.delete('catalog_per_page');
        url.searchParams.delete('catalog_page');
        url.hash = 'rr-rates';
        return url.toString();
    }

    function catalogHasFilters() {
        const query = search ? search.value.trim() : '';
        const category = categoryFilter && window.RMSelect ? window.RMSelect.getValue('rr-category-filter') : '';
        const type = typeFilter && window.RMSelect ? window.RMSelect.getValue('rr-type-filter') : '';
        const status = statusFilter && window.RMSelect ? window.RMSelect.getValue('rr-status-filter') : 'active';
        return Boolean(query || category || type || (status && status !== 'active') || page.dataset.catalogLocation);
    }

    function toggleClear() {
        if (clearFilters) {
            clearFilters.disabled = !catalogHasFilters();
        }
    }

    if (searchForm && search) {
        searchForm.addEventListener('submit', (event) => {
            event.preventDefault();
            loadSection('rate_catalog', catalogFilterUrl());
        });
        search.addEventListener('input', () => {
            toggleClear();
            clearTimeout(searchTimer);
            searchTimer = setTimeout(() => loadSection('rate_catalog', catalogFilterUrl()), 350);
        });
    }
    [categoryFilter, typeFilter, statusFilter].forEach((filter) => {
        filter?.addEventListener('change', () => {
            if (clearingFilters) {
                return;
            }
            toggleClear();
            loadSection('rate_catalog', catalogFilterUrl());
        });
    });
    perPageFilter?.addEventListener('change', () => loadSection('rate_catalog', catalogFilterUrl()));
    clearFilters?.addEventListener('click', () => {
        if (clearFilters.disabled) {
            return;
        }
        clearingFilters = true;
        clearTimeout(searchTimer);
        if (search) {
            search.value = '';
        }
        window.RMSelect?.setValue('rr-category-filter', '', 'All categories');
        window.RMSelect?.setValue('rr-type-filter', '', 'All types');
        window.RMSelect?.setValue('rr-status-filter', 'active', 'Active');
        page.dataset.catalogLocation = '';
        clearingFilters = false;
        toggleClear();
        loadSection('rate_catalog', catalogFilterUrl());
    });
    toggleClear();

    const savedDensity = localStorage.getItem('rrs-rate-density');
    if (savedDensity === 'compact' || savedDensity === 'comfortable') page.dataset.density = savedDensity;
    const densityButton = document.getElementById('rr-density-toggle');
    function syncDensityButton() {
        if (!densityButton) return;
        const compact = page.dataset.density === 'compact';
        densityButton.textContent = compact ? 'Compact' : 'Comfortable';
        densityButton.setAttribute('aria-pressed', String(compact));
    }
    syncDensityButton();
    densityButton?.addEventListener('click', () => {
        page.dataset.density = page.dataset.density === 'compact' ? 'comfortable' : 'compact';
        localStorage.setItem('rrs-rate-density', page.dataset.density);
        syncDensityButton();
    });

    function selectedRateRows() {
        return [...page.querySelectorAll('#rr-rate-table tbody tr[data-rate]')]
            .filter((row) => row.querySelector('.rr-select-rate')?.checked);
    }
    function syncBulkToolbar() {
        const rows = selectedRateRows();
        const count = page.querySelector('.rr-selected-count');
        if (count) count.textContent = `${rows.length} selected`;
        page.querySelectorAll('.rr-bulk-apply').forEach((button) => { button.disabled = rows.length === 0 || !button.closest('.rr-bulk-toolbar')?.querySelector('.rr-bulk-action')?.value; });
        const all = page.querySelector('.rr-select-all');
        if (all) {
            const allRows = page.querySelectorAll('#rr-rate-table tbody tr[data-rate] .rr-select-rate');
            all.checked = allRows.length > 0 && rows.length === allRows.length;
            all.indeterminate = rows.length > 0 && rows.length < allRows.length;
        }
    }
    page.addEventListener('change', (event) => {
        if (event.target.matches('.rr-select-rate, .rr-bulk-action')) syncBulkToolbar();
        if (event.target.matches('.rr-select-all')) {
            page.querySelectorAll('.rr-select-rate').forEach((checkbox) => { checkbox.checked = event.target.checked; });
            syncBulkToolbar();
        }
    });
    page.addEventListener('click', (event) => {
        const sortButton = event.target.closest('.rr-sort');
        if (sortButton) {
            const table = sortButton.closest('table');
            const body = table?.tBodies[0];
            if (!body) return;
            const column = Number(sortButton.dataset.sort);
            const direction = sortButton.dataset.direction === 'asc' ? 'desc' : 'asc';
            table.querySelectorAll('.rr-sort').forEach((button) => delete button.dataset.direction);
            sortButton.dataset.direction = direction;
            [...body.querySelectorAll('tr[data-rate]')].sort((a, b) => {
                const leftCell = a.cells[column];
                const rightCell = b.cells[column];
                const leftText = leftCell?.textContent.trim() || '';
                const rightText = rightCell?.textContent.trim() || '';
                const leftNumber = Number(leftText.replace(/[^\d.-]/g, ''));
                const rightNumber = Number(rightText.replace(/[^\d.-]/g, ''));
                const numeric = [4, 5].includes(column);
                const compare = numeric && Number.isFinite(leftNumber) && Number.isFinite(rightNumber)
                    ? leftNumber - rightNumber
                    : leftText.localeCompare(rightText, undefined, { numeric: true, sensitivity: 'base' });
                return direction === 'asc' ? compare : -compare;
            }).forEach((row) => body.appendChild(row));
        }
    });
    syncBulkToolbar();

    function showUndoToast(message, callback) {
        document.querySelectorAll('.billing-toast').forEach((toast) => toast.remove());
        const toast = document.createElement('div');
        toast.className = 'billing-toast';
        toast.setAttribute('role', 'status');
        const text = document.createElement('span');
        text.textContent = message;
        const undo = document.createElement('button');
        undo.type = 'button';
        undo.textContent = 'Undo';
        undo.addEventListener('click', async () => {
            undo.disabled = true;
            await callback();
            toast.remove();
        });
        toast.append(text, undo);
        document.body.appendChild(toast);
        window.setTimeout(() => toast.remove(), 8000);
    }

    async function bulkStatus(ids, status) {
        const body = new FormData();
        ids.forEach((id) => body.append('ids[]', id));
        body.append('status', status);
        const response = await fetch(page.dataset.bulkStatusUrl, {
            method: 'POST', body, headers: { 'X-CSRF-TOKEN': csrfToken, 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' },
        });
        const data = await response.json().catch(() => ({}));
        if (!response.ok) throw new Error(data.message || Object.values(data.errors || {}).flat()[0] || 'Could not update selected rates.');
        await loadSection('rate_catalog', catalogFilterUrl());
        showAlert(data.message || 'Rates updated.', 'success');
    }

    const adjustModalEl = document.getElementById('rr-adjust-modal');
    const adjustModal = adjustModalEl && window.bootstrap ? window.bootstrap.Modal.getOrCreateInstance(adjustModalEl) : null;
    const adjustPercent = document.getElementById('rr-adjust-percent');
    const adjustPreview = document.getElementById('rr-adjust-preview');
    let adjustIds = [];
    function renderAdjustmentPreview() {
        const percent = Number(adjustPercent?.value || 0);
        const factor = 1 + percent / 100;
        const rows = selectedRateRows();
        let invalid = false;
        if (adjustPreview) adjustPreview.innerHTML = rows.map((row) => {
            const daily = Number(row.dataset.daily) * factor;
            const half = Number(row.dataset.halfDay) * factor;
            if (daily <= 0 || half <= 0 || half > daily) invalid = true;
            const moneyText = (value) => `LKR ${value.toLocaleString('en-LK', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
            return `<tr><td>${escapeHtml(row.dataset.name)}</td><td>${moneyText(Number(row.dataset.daily))}</td><td>${moneyText(daily)}</td><td>${moneyText(Number(row.dataset.halfDay))}</td><td>${moneyText(half)}</td></tr>`;
        }).join('');
        const error = document.getElementById('rr-adjust-error');
        if (error) error.textContent = invalid ? 'This adjustment would create a zero or invalid rate. Choose a smaller percentage.' : '';
        const confirm = document.getElementById('rr-adjust-confirm');
        if (confirm) confirm.disabled = invalid || rows.length === 0;
    }
    adjustPercent?.addEventListener('input', renderAdjustmentPreview);
    page.addEventListener('click', async (event) => {
        const button = event.target.closest('.rr-bulk-apply');
        if (!button) return;
        const toolbar = button.closest('.rr-bulk-toolbar');
        const action = toolbar?.querySelector('.rr-bulk-action')?.value;
        const rows = selectedRateRows();
        const ids = rows.map((row) => row.dataset.rateId);
        if (!ids.length || !action) return;
        if (action === 'adjust') {
            adjustIds = ids;
            if (adjustPercent) adjustPercent.value = '0';
            renderAdjustmentPreview();
            adjustModal?.show();
            return;
        }
        button.disabled = true;
        try {
            await bulkStatus(ids, action === 'activate' ? 'active' : 'inactive');
            if (action === 'deactivate') showUndoToast('Rates disabled.', () => bulkStatus(ids, 'active'));
        } catch (error) {
            showAlert(error.message, 'danger');
        } finally {
            button.disabled = false;
            if (toolbar?.querySelector('.rr-bulk-action')) toolbar.querySelector('.rr-bulk-action').value = '';
        }
    });
    document.getElementById('rr-adjust-confirm')?.addEventListener('click', async (event) => {
        const button = event.currentTarget;
        const body = new FormData();
        adjustIds.forEach((id) => body.append('ids[]', id));
        body.append('percent', adjustPercent?.value || '0');
        button.disabled = true;
        try {
            const response = await fetch(page.dataset.bulkAdjustUrl, { method: 'POST', body, headers: { 'X-CSRF-TOKEN': csrfToken, 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' } });
            const data = await response.json().catch(() => ({}));
            if (!response.ok) throw new Error(data.message || Object.values(data.errors || {}).flat()[0] || 'Could not adjust those rates.');
            adjustModal?.hide();
            await loadSection('rate_catalog', catalogFilterUrl());
            showAlert(data.message || 'Rates adjusted.', 'success');
        } catch (error) {
            const errorNode = document.getElementById('rr-adjust-error');
            if (errorNode) errorNode.textContent = error.message;
        } finally { button.disabled = false; }
    });

    function showTab(section) {
        page.querySelectorAll('.rr-tabs a').forEach((item) => {
            const on = item.getAttribute('href') === section;
            item.classList.toggle('is-active', on);
            if (on) {
                item.setAttribute('aria-current', 'page');
            } else {
                item.removeAttribute('aria-current');
            }
        });
        page.querySelectorAll('.rr-catalog-panel, .rr-management, .rr-stats').forEach((item) => {
            item.hidden = true;
        });
        if (section === '#rr-rates') {
            page.querySelectorAll('.rr-catalog-panel, #rr-add-rate, .rr-stats').forEach((item) => {
                item.hidden = false;
            });
        } else {
            page.querySelectorAll('#rr-history').forEach((item) => {
                item.hidden = false;
            });
        }
    }

    function requestedTab() {
        const hash = window.location.hash;
        if (hash === '#rr-history' || hash === '#rr-rate-history' || hash === '#rr-discount-history') {
            return '#rr-history';
        }
        if (page.dataset.rrTab === 'history') {
            return '#rr-history';
        }
        return '#rr-rates';
    }

    page.querySelectorAll('[data-rr-open-rate-form]').forEach((link) => {
        link.addEventListener('click', (event) => {
            event.preventDefault();
            showTab('#rr-rates');
            history.replaceState({}, '', `${window.location.pathname}${window.location.search}#rr-add-rate`);
            document.getElementById('rr-add-rate')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
        });
    });

    page.querySelectorAll('.rr-tabs a').forEach((tab) => tab.addEventListener('click', (event) => {
        const section = tab.getAttribute('href');
        if (!page.querySelector(section)) {
            return;
        }
        event.preventDefault();
        showTab(section);
        const url = new URL(window.location.href);
        url.hash = section;
        history.replaceState({}, '', url);
    }));
    showTab(requestedTab());

    page.querySelector('#rr-export-csv')?.addEventListener('click', () => {
        const table = document.getElementById('rr-rate-table');
        if (!table) {
            return;
        }
        const rows = [...table.querySelectorAll('tr')].filter((row) => !row.hidden && !row.classList.contains('rr-empty-row'));
        if (rows.length <= 1) {
            return;
        }
        const csv = rows.map((row) => [...row.querySelectorAll('th, td')].slice(1, -1).map((cell) => {
            const clone = cell.cloneNode(true);
            clone.querySelectorAll('input, form, .rr-actions, i').forEach((node) => node.remove());
            clone.querySelectorAll('button.rr-sort').forEach((button) => button.replaceWith(document.createTextNode(button.innerText.trim())));
            return `"${clone.textContent.trim().replace(/"/g, '""')}"`;
        }).join(',')).join('\r\n');
        const link = document.createElement('a');
        const blob = new Blob(['\uFEFF' + csv], { type: 'text/csv;charset=utf-8' });
        const url = URL.createObjectURL(blob);
        link.href = url;
        link.download = 'resource-rates.csv';
        link.style.display = 'none';
        document.body.appendChild(link);
        link.click();
        link.remove();
        setTimeout(() => URL.revokeObjectURL(url), 1000);
    });

    const importFile = document.getElementById('rr-import-file');
    document.getElementById('rr-import-trigger')?.addEventListener('click', () => importFile?.click());
    const importPreviewEl = document.getElementById('rr-import-preview-modal');
    const importPreviewModal = importPreviewEl && window.bootstrap ? window.bootstrap.Modal.getOrCreateInstance(importPreviewEl) : null;
    let importParsed = null;
    function parseCsv(text) {
        const rows = [];
        let row = [];
        let cell = '';
        let quoted = false;
        const source = text.replace(/^\uFEFF/, '');
        for (let i = 0; i < source.length; i++) {
            const char = source[i];
            if (quoted && char === '"' && source[i + 1] === '"') { cell += '"'; i++; }
            else if (char === '"') quoted = !quoted;
            else if (!quoted && char === ',') { row.push(cell); cell = ''; }
            else if (!quoted && (char === '\n' || char === '\r')) {
                if (char === '\r' && source[i + 1] === '\n') i++;
                row.push(cell); rows.push(row); row = []; cell = '';
            } else cell += char;
        }
        if (cell !== '' || row.length) { row.push(cell); rows.push(row); }
        return rows.filter((item) => item.some((value) => value.trim() !== ''));
    }
    function csvEncode(rows) {
        return rows.map((row) => row.map((value) => `"${String(value ?? '').replace(/"/g, '""')}"`).join(',')).join('\r\n');
    }
    importFile?.addEventListener('change', async () => {
        const file = importFile.files?.[0];
        if (!file) return;
        const rows = parseCsv(await file.text());
        const headers = (rows.shift() || []).map((header) => header.trim().replace(/^\uFEFF/, '').toLowerCase());
        const index = (...names) => headers.findIndex((header) => names.includes(header));
        const locationCol = index('location');
        const resourceCol = index('resource', 'resource type', 'resource_type', 'resource_name');
        const dailyCol = index('daily rate (lkr)', 'daily_rate');
        const halfCol = index('half-day rate (lkr)', 'half_day_rate');
        const statusCol = index('status');
        const categoryCol = index('resource category', 'resource_category');
        const fromCol = index('effective from', 'effective_from');
        const typedImport = index('resource type', 'resource_type') >= 0;
        const requiredMissing = [locationCol, resourceCol, dailyCol, halfCol, statusCol].some((value) => value < 0) || (typedImport && categoryCol < 0);
        const seen = new Set();
        const checked = rows.map((values, rowIndex) => {
            const errors = [];
            const location = String(values[locationCol] || '').trim();
            const resource = String(values[resourceCol] || '').trim();
            const daily = Number(String(values[dailyCol] || '').replace(/,/g, ''));
            const half = Number(String(values[halfCol] || '').replace(/,/g, ''));
            if (requiredMissing) errors.push('Required CSV headers are missing.');
            if (!location || !resource) errors.push('Location and resource are required.');
            if (!Number.isFinite(daily) || daily <= 0) errors.push('Daily rate must be greater than 0.');
            if (!Number.isFinite(half) || half <= 0) errors.push('Half-day rate must be greater than 0.');
            if (Number.isFinite(daily) && Number.isFinite(half) && half > daily) errors.push('Half-day rate cannot exceed daily rate.');
            if (statusCol >= 0 && values[statusCol] && !['active', 'inactive'].includes(values[statusCol].trim().toLowerCase())) errors.push('Status must be Active or Inactive.');
            const effectiveFrom = String(values[fromCol] || '').trim();
            const key = `${location.toLowerCase()}|${resource.toLowerCase()}|${effectiveFrom}`;
            if (seen.has(key)) errors.push('Duplicate resource and location in this file.');
            seen.add(key);
            return { values, row: rowIndex + 2, location, resource, daily, half, errors };
        });
        importParsed = { file, headers: [headers, ...rows], valid: checked.filter((item) => item.errors.length === 0) };
        const body = document.getElementById('rr-import-preview-rows');
        if (body) body.innerHTML = checked.map((item) => `<tr class="${item.errors.length ? 'is-invalid-row' : ''}"><td>${item.row}</td><td>${escapeHtml(item.location || '—')}</td><td>${escapeHtml(item.resource || '—')}</td><td>${Number.isFinite(item.daily) ? `LKR ${item.daily.toLocaleString('en-LK', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}` : '—'}</td><td>${Number.isFinite(item.half) ? `LKR ${item.half.toLocaleString('en-LK', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}` : '—'}</td><td class="rr-row-error">${escapeHtml(item.errors.join(' ')) || 'Valid'}</td></tr>`).join('');
        const summary = document.getElementById('rr-import-summary');
        if (summary) summary.textContent = `${importParsed.valid.length} valid of ${checked.length} rows. Only valid rows will be imported.`;
        const importButton = document.getElementById('rr-import-valid');
        if (importButton) importButton.disabled = importParsed.valid.length === 0;
        importPreviewModal?.show();
    });
    document.getElementById('rr-import-valid')?.addEventListener('click', () => {
        if (!importParsed?.valid.length || !importFile?.form) return;
        const rows = [importParsed.headers[0], ...importParsed.valid.map((item) => item.values)];
        const transfer = new DataTransfer();
        transfer.items.add(new File([csvEncode(rows)], 'valid-rate-rows.csv', { type: 'text/csv' }));
        importFile.files = transfer.files;
        importPreviewModal?.hide();
        importFile.form.requestSubmit();
    });

    function constraintFields(form) {
        return form.querySelectorAll('[data-rr-required]:not([data-cu-select]), [data-rr-pattern]');
    }

    function currencyNumber(value) {
        const parsed = Number(String(value ?? '').replace(/,/g, '').trim());
        return Number.isFinite(parsed) ? parsed : NaN;
    }

    function formatCurrencyInput(input) {
        const original = input.value;
        const caret = input.selectionStart ?? original.length;
        const digitsBefore = (original.slice(0, caret).match(/\d/g) || []).length;
        const decimalBefore = original.includes('.') && caret > original.indexOf('.');
        let raw = original.replace(/[^\d.]/g, '');
        const dot = raw.indexOf('.');
        if (dot >= 0) raw = raw.slice(0, dot + 1) + raw.slice(dot + 1).replace(/\./g, '');
        let [whole = '', decimal = ''] = raw.split('.');
        whole = whole.replace(/^0+(?=\d)/, '');
        const grouped = whole.replace(/\B(?=(\d{3})+(?!\d))/g, ',');
        const formatted = dot >= 0 ? `${grouped}.${decimal.slice(0, 2)}` : grouped;
        input.value = formatted;
        let nextCaret = 0;
        let digitCount = 0;
        let sawDecimal = false;
        while (nextCaret < formatted.length && (digitCount < digitsBefore || (decimalBefore && !sawDecimal))) {
            if (/\d/.test(formatted[nextCaret])) digitCount++;
            if (formatted[nextCaret] === '.') sawDecimal = true;
            nextCaret++;
        }
        input.setSelectionRange(nextCaret, nextCaret);
    }

    function validateRatePair(form, reveal = false) {
        const daily = form.querySelector('[name="daily_rate"]');
        const half = form.querySelector('[name="half_day_rate"]');
        if (!daily || !half) return;
        const dailyValue = currencyNumber(daily.value);
        const halfValue = currencyNumber(half.value);
        daily.setCustomValidity(daily.value.trim() && dailyValue <= 0 ? 'Daily rate must be greater than 0.' : '');
        let halfMessage = half.value.trim() && halfValue <= 0 ? 'Half-day rate must be greater than 0.' : '';
        if (!halfMessage && Number.isFinite(dailyValue) && Number.isFinite(halfValue) && halfValue > dailyValue) {
            halfMessage = 'Half-day rate must be less than or equal to the daily rate.';
        }
        half.setCustomValidity(halfMessage);
        [daily, half].forEach((field) => {
            const error = field.closest('.rr-field')?.querySelector('.rr-field-error');
            const show = reveal || field.dataset.rrTouched === '1' || field.classList.contains('is-invalid');
            if (error && show) {
                error.textContent = field.validationMessage;
                error.classList.toggle('is-visible', !field.validity.valid);
            }
        });
    }

    document.querySelectorAll('.rr-currency-input').forEach((input) => {
        if (input.value) formatCurrencyInput(input);
        input.addEventListener('input', () => {
            formatCurrencyInput(input);
            input.dataset.rrTouched = '1';
            const form = input.closest('form');
            if (form) validateRatePair(form);
        });
    });

    function clearSelectErrors(form) {
        form.querySelectorAll('[data-cu-select][data-rr-required]').forEach((wrap) => {
            wrap.classList.remove('is-invalid');
            wrap.querySelector('.cu-dropdown-toggle')?.classList.remove('is-invalid');
        });
    }

    function validateSelects(form) {
        let valid = true;
        form.querySelectorAll('[data-cu-select][data-rr-required]').forEach((wrap) => {
            const empty = !(wrap.querySelector('input[type="hidden"]')?.value);
            wrap.classList.toggle('is-invalid', empty);
            wrap.querySelector('.cu-dropdown-toggle')?.classList.toggle('is-invalid', empty);
            if (empty) {
                valid = false;
            }
        });
        return valid;
    }

    function disarm(form) {
        constraintFields(form).forEach((field) => {
            field.required = false;
            field.removeAttribute('pattern');
            field.setCustomValidity('');
            field.classList.remove('is-invalid');
        });
    }

    function arm(form) {
        constraintFields(form).forEach((field) => {
            if (field.hasAttribute('data-rr-required')) {
                field.required = true;
            }
            if (field.dataset.rrPattern) {
                field.pattern = field.dataset.rrPattern;
            }
            field.removeAttribute('title');
        });
    }

    function fieldMessage(field) {
        if (field.validity.valueMissing) {
            return 'Please fill out this field.';
        }
        if (field.validity.patternMismatch) {
            return 'Use letters, numbers, hyphens, or underscores.';
        }
        return field.validationMessage || 'Please check this field.';
    }

    function showFieldErrors(form) {
        let valid = true;
        constraintFields(form).forEach((field) => {
            const ok = field.checkValidity();
            field.classList.toggle('is-invalid', !ok);
            const error = field.closest('.rr-field')?.querySelector('.rr-field-error') || field.parentElement?.querySelector(':scope > .rr-field-error');
            if (error) {
                error.textContent = ok ? '' : fieldMessage(field);
                error.classList.toggle('is-visible', !ok);
            }
            if (!ok) {
                valid = false;
            }
        });
        return valid;
    }

    const forms = document.querySelectorAll('.rr-admin form, #rr-rate-modal form');
    forms.forEach((form) => {
        form.addEventListener('submit', (event) => {
            if (form.hasAttribute('data-confirm-title')) {
                return;
            }
            arm(form);
            validateRatePair(form, true);
            const fieldsValid = showFieldErrors(form);
            const selectsValid = validateSelects(form);
            if (!fieldsValid || !selectsValid) {
                event.preventDefault();
                if (window.RMAction) {
                    window.RMAction.unlock(form);
                }
                return;
            }
            disarm(form);
            clearSelectErrors(form);
        });
        form.addEventListener('input', (event) => {
            const field = event.target;
            if (!(field instanceof HTMLElement) || !field.matches('[data-rr-required], [data-rr-pattern]')) {
                return;
            }
            if (!field.classList.contains('is-invalid')) {
                return;
            }
            field.required = field.hasAttribute('data-rr-required');
            if (field.dataset.rrPattern) {
                field.pattern = field.dataset.rrPattern;
            }
            if (String(field.value).trim() !== '' && field.checkValidity()) {
                field.classList.remove('is-invalid');
                field.required = false;
                field.removeAttribute('pattern');
            }
        });
        form.addEventListener('input', () => validateRatePair(form));
    });

    document.addEventListener('pointerdown', (event) => {
        const submit = event.target.closest('button[type="submit"]');
        const activeForm = submit ? submit.closest('form') : null;
        forms.forEach((form) => {
            if (form !== activeForm) {
                disarm(form);
                clearSelectErrors(form);
            }
        });
    }, true);

    const confirmModalEl = document.getElementById('rr-confirm-modal');
    const confirmModal = confirmModalEl && window.bootstrap ? new window.bootstrap.Modal(confirmModalEl) : null;
    let pendingForm = null;

    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || !form.hasAttribute('data-confirm-title') || !page.contains(form)) {
            return;
        }
        if (form.dataset.rrConfirmed === '1') {
            delete form.dataset.rrConfirmed;
            return;
        }
        event.preventDefault();
        if (form.closest('#rr-rate-catalog') && form.dataset.confirmKind === 'deactivate') {
            if (window.RMAction) window.RMAction.unlock(form);
            const body = new FormData(form);
            fetch(form.action, { method: 'POST', body, headers: { 'X-CSRF-TOKEN': csrfToken, 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' } })
                .then(async (response) => {
                    const data = await response.json().catch(() => ({}));
                    if (!response.ok) throw new Error(data.message || Object.values(data.errors || {}).flat()[0] || 'Could not disable this rate.');
                    loadSection('rate_catalog', catalogFilterUrl());
                    showUndoToast('Rate disabled.', async () => {
                        const undoForm = new FormData(form);
                        const undoUrl = form.action.replace(/\/deactivate(?=\/?$)/, '/activate');
                        const undoResponse = await fetch(undoUrl, { method: 'POST', body: undoForm, headers: { 'X-CSRF-TOKEN': csrfToken, 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' } });
                        const undoData = await undoResponse.json().catch(() => ({}));
                        if (!undoResponse.ok) throw new Error(undoData.message || 'Could not restore this rate.');
                        loadSection('rate_catalog', catalogFilterUrl());
                        showAlert('Rate reactivated.', 'success');
                    });
                    showAlert(data.message || 'Rate disabled.', 'success');
                })
                .catch((error) => showAlert(error.message || 'Could not disable this rate.', 'danger'));
            return;
        }
        if (window.RMAction) {
            window.RMAction.unlock(form);
        }
        pendingForm = form;
        const title = form.dataset.confirmTitle || 'Confirm?';
        const text = form.dataset.confirmText || '';
        const kind = form.dataset.confirmKind || 'deactivate';
        if (!confirmModal) {
            if (window.confirm(title)) {
                form.dataset.rrConfirmed = '1';
                form.submit();
            }
            pendingForm = null;
            return;
        }
        document.getElementById('rr-confirm-title').textContent = title;
        document.getElementById('rr-confirm-text').textContent = text;
        const submitBtn = document.getElementById('rr-confirm-submit');
        if (submitBtn) {
            submitBtn.textContent = form.dataset.confirmButton || 'Confirm';
            submitBtn.className = kind === 'activate' ? 'btn btn-success' : 'btn btn-danger';
        }
        const icon = confirmModalEl.querySelector('.rsv-modal-icon i');
        if (icon) {
            icon.className = kind === 'activate' ? 'ti ti-circle-check' : 'ti ti-alert-triangle';
        }
        confirmModal.show();
    }, true);

    function showAlert(message, type) {
        page.querySelectorAll('.rsv-auto-alert').forEach((alert) => alert.remove());
        const alert = document.createElement('div');
        alert.className = `alert alert-${type} rsv-auto-alert`;
        alert.setAttribute('role', type === 'danger' ? 'alert' : 'status');
        alert.textContent = message;
        (page.querySelector('.rr-page-heading') || page.querySelector('.rsv-header'))?.insertAdjacentElement('afterend', alert);
        setTimeout(() => {
            alert.style.transition = 'opacity .3s ease';
            alert.style.opacity = '0';
            setTimeout(() => alert.remove(), 300);
        }, 5000);
    }

    function bumpStat(id, delta) {
        const el = document.getElementById(id);
        if (!el) {
            return;
        }
        const next = Math.max(0, Number(String(el.textContent).replace(/,/g, '')) + delta);
        el.textContent = next.toLocaleString('en-US');
    }

    function flipToggle(form) {
        const button = form.querySelector('button');
        const icon = button?.querySelector('i');
        const row = form.closest('tr');
        const badge = row?.querySelector('[data-label="Status"] .badge');
        if (!button || !icon || !badge) {
            return;
        }
        const activating = form.dataset.confirmKind === 'activate';
        const isRate = Boolean(form.closest('#rr-rate-catalog'));
        const subject = (button.getAttribute('aria-label') || '').replace(/^(Activate|Deactivate)\s+/i, '');
        badge.className = activating ? 'badge text-bg-success' : 'badge text-bg-secondary';
        badge.textContent = activating ? 'Active' : 'Inactive';
        form.action = form.action.replace(activating ? /\/activate(?=\/?$)/ : /\/deactivate(?=\/?$)/, activating ? '/deactivate' : '/activate');
        form.dataset.confirmKind = activating ? 'deactivate' : 'activate';
        form.dataset.confirmButton = activating ? 'Deactivate' : 'Activate';
        form.dataset.confirmTitle = activating ? 'Deactivate this rate?' : 'Activate this rate?';
        form.dataset.confirmText = activating
            ? 'It will no longer be used when a reservation is invoiced.'
            : 'It will be used when a reservation is invoiced.';
        button.title = activating ? 'Deactivate' : 'Activate';
        button.setAttribute('aria-label', `${button.title} ${subject}`.trim());
        button.classList.toggle('btn-outline-danger', activating);
        button.classList.toggle('btn-outline-success', !activating);
        icon.className = activating ? 'ti ti-ban' : 'ti ti-circle-check';
        bumpStat('rr-active-rates', activating ? 1 : -1);
    }

    function refreshHistory(section) {
        const url = new URL(window.location.href);
        url.searchParams.delete('section');
        url.hash = 'rr-rate-history';
        loadSection(section, url.toString());
    }

    document.getElementById('rr-confirm-submit')?.addEventListener('click', () => {
        if (!pendingForm) {
            return;
        }
        const form = pendingForm;
        pendingForm = null;
        confirmModal?.hide();
        const body = new FormData(form);
        fetch(form.action, {
            method: 'POST',
            body,
            headers: {
                'X-Requested-With': 'XMLHttpRequest',
                Accept: 'application/json',
            },
        }).then(async (response) => {
            const data = await response.json().catch(() => ({}));
            if (!response.ok) {
                const errors = data.errors ? Object.values(data.errors).flat() : [];
                throw new Error(errors[0] || data.message || 'Could not update that row.');
            }
            flipToggle(form);
            showAlert(data.message || 'Updated.', 'success');
            refreshHistory('rate_history');
        }).catch((error) => {
            showAlert(error.message || 'Could not update that row.', 'danger');
        });
    });

    confirmModalEl?.addEventListener('hidden.bs.modal', () => {
        pendingForm = null;
    });

    const rateModalEl = document.getElementById('rr-rate-modal');
    const rateForm = document.getElementById('rr-rate-edit-form');
    const rateModal = rateModalEl && rateForm && window.bootstrap ? new window.bootstrap.Modal(rateModalEl) : null;
    document.addEventListener('click', (event) => {
        const button = event.target.closest?.('.rr-edit-rate');
        if (!button || !rateModal || !rateForm) {
            return;
        }
        rateForm.action = button.dataset.action;
        const locationId = button.dataset.location && button.dataset.location !== 'all' ? button.dataset.location : '';
        window.RMSelect?.setValue('rr-edit-location', locationId, locationId ? (button.dataset.locationLabel || '') : 'All locations');
        window.RMSelect?.setValue('rr-edit-category', button.dataset.category || '', button.dataset.categoryLabel || 'Select category');
        window.RMSelect?.setValue('rr-edit-type', button.dataset.type || '', button.dataset.typeLabel || 'Select type');
        document.getElementById('rr-edit-daily').value = button.dataset.daily || '0';
        document.getElementById('rr-edit-half-day').value = button.dataset.halfDay || '0';
        formatCurrencyInput(document.getElementById('rr-edit-daily'));
        formatCurrencyInput(document.getElementById('rr-edit-half-day'));
        window.RMSelect?.setValue('rr-edit-status', button.dataset.active === '1' ? 'active' : 'inactive', button.dataset.active === '1' ? 'Active' : 'Inactive');
        document.getElementById('rr-edit-title').textContent = button.dataset.label || 'Edit rate';
        rateModal.show();
    });

    page.querySelectorAll('.rsv-auto-alert').forEach((alert) => {
        setTimeout(() => {
            alert.style.transition = 'opacity .3s ease';
            alert.style.opacity = '0';
            setTimeout(() => alert.remove(), 300);
        }, 5000);
    });

    function escapeHtml(value) {
        return String(value ?? '').replace(/[&<>"']/g, (char) => ({
            '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
        }[char]));
    }

    const infoModalEl = document.getElementById('rr-info-modal');
    const infoModal = infoModalEl && window.bootstrap ? new window.bootstrap.Modal(infoModalEl) : null;

    document.addEventListener('click', (event) => {
        const button = event.target.closest?.('[data-rr-info]');
        if (!button || !infoModal) {
            return;
        }
        let details = [];
        try {
            details = JSON.parse(button.dataset.details || '[]');
        } catch (error) {
            details = [];
        }
        const title = [button.dataset.action, button.dataset.title].filter(Boolean).join(' · ') || 'Change details';
        const subtitle = [button.dataset.when, button.dataset.actor].filter(Boolean).join(' · ');
        document.getElementById('rr-info-title').textContent = title;
        document.getElementById('rr-info-sub').textContent = subtitle;
        const body = document.getElementById('rr-info-details');
        if (!Array.isArray(details) || details.length === 0) {
            body.innerHTML = '<p class="mb-0 text-muted">No details recorded.</p>';
        } else {
            body.innerHTML = details.map((row) => {
                const label = escapeHtml(row?.label || '');
                const value = escapeHtml(row?.value ?? '—');
                return `<div class="rsv-detail-row"><span class="rsv-detail-label">${label}</span><span class="rsv-detail-value">${value}</span></div>`;
            }).join('');
        }
        infoModal.show();
    });

    document.addEventListener('click', (event) => {
        const link = event.target.closest?.('[data-rr-history]');
        if (!link) {
            return;
        }
        event.preventDefault();
        loadSection(link.dataset.rrHistory, link.href);
    });
})();
