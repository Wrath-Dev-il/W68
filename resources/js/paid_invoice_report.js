(function () {
    'use strict';

    const $ = (id) => document.getElementById(id);
    const money = new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' });
    const fallbackRoutes = {
        customers: '/reports/invoice-report/customers',
        suppliers: '/reports/invoice-report/suppliers',
        salesmen: '/reports/invoice-report/salesmen',
        data: '/reports/invoice-report/data',
    };

    let routes = Object.assign({}, fallbackRoutes, window.paidInvoiceReportRoutes || {});
    let entitySequence = 0;

    document.addEventListener('DOMContentLoaded', init);

    function init() {
        if (!$('page-inventory-reports')) {
            return;
        }

        routes = Object.assign({}, fallbackRoutes, window.paidInvoiceReportRoutes || {});

        document.querySelectorAll('input[name="pi-report-type"]').forEach((radio) => {
            radio.addEventListener('change', (event) => setMode(event.target.value));
        });

        $('pi-date-type')?.addEventListener('change', updateDateInputs);

        $('pi-add-customer')?.addEventListener('click', () => {
            focusNewRow(createEntityRow('customer'));
        });
        $('pi-add-supplier')?.addEventListener('click', () => {
            focusNewRow(createEntityRow('supplier'));
        });

        $('pi-clear-btn')?.addEventListener('click', resetAll);
        $('pi-print-btn')?.addEventListener('click', handlePrint);
        $('pi-export-btn')?.addEventListener('click', handleExport);
        $('pi-clear-salesman')?.addEventListener('click', clearSalesman);

        bindSalesmanPicker();
        document.addEventListener('click', handleDocumentClick);

        createEntityRow('customer');
        createEntityRow('supplier');
        setMode(selectedMode());
        updateDateInputs();

        if (window.lucide && typeof window.lucide.createIcons === 'function') {
            window.lucide.createIcons();
        }
    }

    function selectedMode() {
        return document.querySelector('input[name="pi-report-type"]:checked')?.value || 'sales';
    }

    function setMode(type) {
        document.querySelectorAll('[data-mode-card]').forEach((card) => {
            card.classList.toggle('is-active', card.dataset.modeCard === type);
        });

        const isSales = type === 'sales';
        $('pi-sales-fields')?.classList.toggle('hidden', !isSales);
        $('pi-purchase-fields')?.classList.toggle('hidden', isSales);

        const badge = $('pi-mode-badge');
        if (badge) {
            badge.textContent = isSales ? 'Sales Order' : 'Purchase Order';
        }

        hideMessage();
        closeAllSuggestions();
    }

    function updateDateInputs() {
        const type = $('pi-date-type')?.value || 'annual';

        $('pi-annual-wrap')?.classList.toggle('hidden', type !== 'annual');
        $('pi-range-wrap')?.classList.toggle('hidden', type !== 'range');
        $('pi-asof-wrap')?.classList.toggle('hidden', type !== 'asof');
    }

    function createEntityRow(type) {
        const isCustomer = type === 'customer';
        const container = $(isCustomer ? 'pi-customer-rows' : 'pi-supplier-rows');
        const template = $(isCustomer ? 'pi-customer-row-template' : 'pi-supplier-row-template');

        if (!container || !template) {
            return null;
        }

        container.appendChild(template.content.cloneNode(true));
        const row = container.lastElementChild;
        initEntityRow(row, type);

        if (window.lucide && typeof window.lucide.createIcons === 'function') {
            window.lucide.createIcons();
        }

        return row;
    }

    function initEntityRow(row, type) {
        if (!row) {
            return;
        }

        const input = row.querySelector('.pi-entity-input');
        const hidden = row.querySelector('.pi-entity-id');
        const list = row.querySelector('.pi-suggestion-list');
        const removeButton = row.querySelector('.pi-remove-entity');
        const endpoint = type === 'customer' ? routes.customers : routes.suppliers;
        const label = type === 'customer' ? 'customer' : 'supplier';

        row.dataset.entityType = type;
        row.dataset.entityRowId = String(++entitySequence);

        const loadSuggestions = debounce(() => {
            loadEntitySuggestions(endpoint, input.value.trim(), list);
        }, 180);

        input.addEventListener('input', () => {
            hidden.value = '';
            row.classList.remove('is-selected');
            list.dataset.loaded = '';
            loadSuggestions();
        });

        input.addEventListener('focus', () => {
            list.classList.remove('hidden');
            if (list.dataset.loaded !== '1') {
                loadEntitySuggestions(endpoint, input.value.trim(), list);
            }
        });

        input.addEventListener('keydown', (event) => handleSuggestionKeydown(event, list));

        list.addEventListener('mousedown', (event) => event.preventDefault());
        list.addEventListener('click', (event) => {
            const item = event.target.closest('.pi-suggestion-item');
            if (!item) {
                return;
            }

            input.value = item.dataset.name || '';
            hidden.value = item.dataset.id || '';
            row.classList.add('is-selected');
            list.classList.add('hidden');
            input.focus();
        });

        removeButton?.addEventListener('click', () => {
            const siblingRows = row.parentElement
                ? row.parentElement.querySelectorAll('[data-entity-row]')
                : [];

            if (siblingRows.length > 1) {
                row.remove();
                return;
            }

            input.value = '';
            hidden.value = '';
            row.classList.remove('is-selected');
            list.classList.add('hidden');
            list.innerHTML = '';
            list.dataset.loaded = '';
            input.focus();
            showMessage('', 'info');
        });

        input.placeholder = `Search ${label}...`;
        removeButton?.setAttribute('title', `Remove ${label}`);
    }

    async function loadEntitySuggestions(endpoint, query, list) {
        if (!list) {
            return;
        }

        list.classList.remove('hidden');
        list.innerHTML = '<div class="pi-suggestion-empty">Searching...</div>';

        try {
            const response = await fetch(`${endpoint}?query=${encodeURIComponent(query)}`, {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            });

            if (!response.ok) {
                throw new Error('Search failed');
            }

            const items = await response.json();
            list.dataset.loaded = '1';

            if (!Array.isArray(items) || items.length === 0) {
                list.innerHTML = '<div class="pi-suggestion-empty">No matching results.</div>';
                return;
            }

            list.innerHTML = items.map((item) => {
                const name = escapeHtml(item.name || '');
                const code = item.supplier_code ? `<span class="pi-suggestion-code">${escapeHtml(item.supplier_code)}</span>` : '';
                return `<button type="button" class="pi-suggestion-item" data-id="${escapeHtml(item.id)}" data-name="${escapeHtml(item.name || '')}">
                    <span>${name}</span>
                    ${code}
                </button>`;
            }).join('');
        } catch (error) {
            list.dataset.loaded = '';
            list.innerHTML = '<div class="pi-suggestion-empty">Unable to load results. Please try again.</div>';
        }
    }

    function bindSalesmanPicker() {
        const input = $('pi-salesman');
        const hidden = $('pi-salesman-value');
        const list = $('pi-salesman-suggestions');

        if (!input || !hidden || !list) {
            return;
        }

        const loadSuggestions = debounce(() => {
            loadSalesmanSuggestions(input.value.trim(), list);
        }, 180);

        input.addEventListener('input', () => {
            hidden.value = '';
            list.dataset.loaded = '';
            loadSuggestions();
        });

        input.addEventListener('focus', () => {
            list.classList.remove('hidden');
            if (list.dataset.loaded !== '1') {
                loadSalesmanSuggestions(input.value.trim(), list);
            }
        });

        input.addEventListener('keydown', (event) => handleSuggestionKeydown(event, list));

        list.addEventListener('mousedown', (event) => event.preventDefault());
        list.addEventListener('click', (event) => {
            const item = event.target.closest('.pi-suggestion-item');
            if (!item) {
                return;
            }

            input.value = item.dataset.name || '';
            hidden.value = item.dataset.name || '';
            list.classList.add('hidden');
            input.focus();
        });
    }

    async function loadSalesmanSuggestions(query, list) {
        if (!list) {
            return;
        }

        list.classList.remove('hidden');
        list.innerHTML = '<div class="pi-suggestion-empty">Searching...</div>';

        try {
            const response = await fetch(`${routes.salesmen}?query=${encodeURIComponent(query)}`, {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            });

            if (!response.ok) {
                throw new Error('Search failed');
            }

            const items = await response.json();
            list.dataset.loaded = '1';

            if (!Array.isArray(items) || items.length === 0) {
                list.innerHTML = '<div class="pi-suggestion-empty">No matching salesmen.</div>';
                return;
            }

            list.innerHTML = items.map((name) => `
                <button type="button" class="pi-suggestion-item" data-name="${escapeHtml(name)}">
                    <span>${escapeHtml(name)}</span>
                </button>
            `).join('');
        } catch (error) {
            list.dataset.loaded = '';
            list.innerHTML = '<div class="pi-suggestion-empty">Unable to load salesmen.</div>';
        }
    }

    function clearSalesman() {
        const input = $('pi-salesman');
        const hidden = $('pi-salesman-value');
        const list = $('pi-salesman-suggestions');

        if (input) input.value = '';
        if (hidden) hidden.value = '';
        if (list) {
            list.classList.add('hidden');
            list.innerHTML = '';
            list.dataset.loaded = '';
        }
    }

    function handleSuggestionKeydown(event, list) {
        if (!list) {
            return;
        }

        if (event.key === 'Escape') {
            list.classList.add('hidden');
            return;
        }

        if (list.classList.contains('hidden')) {
            return;
        }

        const items = Array.from(list.querySelectorAll('.pi-suggestion-item'));

        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            if (items.length === 0) {
                return;
            }

            event.preventDefault();
            let activeIndex = items.findIndex((item) => item.classList.contains('is-active'));

            if (event.key === 'ArrowDown') {
                activeIndex = activeIndex < 0 ? 0 : Math.min(activeIndex + 1, items.length - 1);
            } else {
                activeIndex = activeIndex < 0 ? items.length - 1 : Math.max(activeIndex - 1, 0);
            }

            items.forEach((item, index) => item.classList.toggle('is-active', index === activeIndex));
            items[activeIndex].scrollIntoView({ block: 'nearest' });
            return;
        }

        if (event.key === 'Enter') {
            const activeItem = items.find((item) => item.classList.contains('is-active'));
            if (activeItem) {
                event.preventDefault();
                activeItem.click();
            }
        }
    }

    function handleDocumentClick(event) {
        if (event.target.closest('.pi-picker')) {
            return;
        }

        closeAllSuggestions();
    }

    function closeAllSuggestions() {
        document.querySelectorAll('.pi-suggestion-list').forEach((list) => {
            list.classList.add('hidden');
        });
    }

    function focusNewRow(row) {
        if (!row) {
            return;
        }

        const input = row.querySelector('.pi-entity-input');
        if (input) {
            input.focus();
            input.dispatchEvent(new Event('focus'));
        }
    }

    function resetAll() {
        const salesRadio = document.querySelector('input[name="pi-report-type"][value="sales"]');
        if (salesRadio) {
            salesRadio.checked = true;
        }

        setMode('sales');

        const dateType = $('pi-date-type');
        if (dateType) {
            dateType.value = 'annual';
        }
        updateDateInputs();

        const year = $('pi-year');
        if (year) {
            year.value = String(new Date().getFullYear());
        }

        ['pi-date-from', 'pi-date-to', 'pi-date-asof'].forEach((id) => {
            const input = $(id);
            if (input) input.value = '';
        });

        resetEntityRows('customer');
        resetEntityRows('supplier');
        clearSalesman();
        hideMessage();
    }

    function resetEntityRows(type) {
        const container = $(type === 'customer' ? 'pi-customer-rows' : 'pi-supplier-rows');
        if (!container) {
            return;
        }

        container.innerHTML = '';
        createEntityRow(type);
    }

    function buildPayload() {
        const reportType = selectedMode();
        const dateType = $('pi-date-type')?.value || 'annual';
        const payload = {
            report_type: reportType,
            date_type: dateType,
        };

        if (dateType === 'annual') {
            const year = parseInt($('pi-year')?.value || '', 10);
            if (!Number.isInteger(year) || year < 2000 || year > 2100) {
                throw new Error('Please enter a valid year between 2000 and 2100.');
            }
            payload.year = year;
        } else if (dateType === 'range') {
            const from = $('pi-date-from')?.value || '';
            const to = $('pi-date-to')?.value || '';
            if (!from || !to) {
                throw new Error('Please provide both the From and To dates.');
            }
            payload.date_from = from;
            payload.date_to = to;
        } else {
            const asOf = $('pi-date-asof')?.value || '';
            if (!asOf) {
                throw new Error('Please provide an As Of date.');
            }
            payload.date_as_of = asOf;
        }

        if (reportType === 'sales') {
            payload.customer_ids = collectEntityIds('customer');

            const salesmanInput = ($('pi-salesman')?.value || '').trim();
            const salesmanValue = ($('pi-salesman-value')?.value || '').trim();
            if (salesmanInput !== '' && salesmanValue === '') {
                throw new Error('Please choose a salesman from the search results or clear the salesman field.');
            }
            if (salesmanValue !== '') {
                payload.salesman = salesmanValue;
            }
        } else {
            payload.supplier_ids = collectEntityIds('supplier');
        }

        return payload;
    }

    function collectEntityIds(type) {
        const container = $(type === 'customer' ? 'pi-customer-rows' : 'pi-supplier-rows');
        if (!container) {
            return [];
        }

        const ids = [];
        const label = type === 'customer' ? 'customer' : 'supplier';

        container.querySelectorAll('[data-entity-row]').forEach((row) => {
            const input = row.querySelector('.pi-entity-input');
            const hidden = row.querySelector('.pi-entity-id');
            const text = (input?.value || '').trim();
            const id = parseInt(hidden?.value || '', 10);

            if (text !== '' && (!Number.isInteger(id) || id <= 0)) {
                throw new Error(`Please choose a valid ${label} from the search results, or clear that ${label} field.`);
            }

            if (Number.isInteger(id) && id > 0) {
                ids.push(id);
            }
        });

        return Array.from(new Set(ids));
    }

    async function requestReport() {
        const payload = buildPayload();
        const response = await fetch(routes.data, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': csrfToken(),
            },
            body: JSON.stringify(payload),
        });

        let data;
        try {
            data = await response.json();
        } catch (error) {
            throw new Error('The report server returned an invalid response.');
        }

        if (!response.ok || !data.success) {
            let message = data.message || 'Unable to generate the report.';
            if (data.errors) {
                const firstError = Object.values(data.errors)[0];
                if (Array.isArray(firstError) && firstError.length > 0) {
                    message = firstError[0];
                }
            }
            throw new Error(message);
        }

        return data;
    }

    async function handlePrint() {
        const button = $('pi-print-btn');

        await runWithBusy(button, async () => {
            try {
                const data = await requestReport();
                if (!Array.isArray(data.groups) || data.groups.length === 0) {
                    showMessage('No paid invoices were found for the selected filters.', 'info');
                    return;
                }

                renderPrintArea(data);

                const originalTitle = document.title;
                document.title = data.report_type === 'sales' ? 'SALES ORDER REPORT' : 'PURCHASE ORDER REPORT';

                setTimeout(() => {
                    window.print();
                    setTimeout(() => {
                        document.title = originalTitle;
                    }, 600);
                }, 120);
            } catch (error) {
                showMessage(error.message || 'Unable to print the report.', 'error');
            }
        });
    }

    async function handleExport() {
        const button = $('pi-export-btn');

        await runWithBusy(button, async () => {
            try {
                const data = await requestReport();
                if (!Array.isArray(data.groups) || data.groups.length === 0) {
                    showMessage('No paid invoices were found for the selected filters.', 'info');
                    return;
                }

                downloadExcel(data);
                showMessage('Excel export is ready. Check your downloads.', 'success');
            } catch (error) {
                showMessage(error.message || 'Unable to export the report.', 'error');
            }
        });
    }

    function renderPrintArea(data) {
        const container = $('print-report-area');
        if (!container) {
            return;
        }

        const isSales = data.report_type === 'sales';
        const title = isSales ? 'SALES ORDER REPORT' : 'PURCHASE ORDER REPORT';
        const groupLabel = isSales ? 'CUSTOMER NAME' : 'SUPPLIER NAME';
        const period = prettyPeriod(data);
        const columnCount = isSales ? 4 : 3;

        const groupsHtml = (data.groups || []).map((group) => {
            const rows = Array.isArray(group.rows) ? group.rows : [];
            const body = rows.length > 0
                ? rows.map((row) => `
                    <tr>
                        <td>${escapeHtml(formatDate(row.date))}</td>
                        <td>${escapeHtml(row.invoice_no || '')}</td>
                        ${isSales ? `<td>${escapeHtml(row.salesman || '')}</td>` : ''}
                        <td class="col-amount">${escapeHtml(money.format(Number(row.amount) || 0))}</td>
                    </tr>
                `).join('')
                : `<tr><td colspan="${columnCount}" class="pi-print-no-data">No paid invoices for this period.</td></tr>`;

            return `
                <section class="pi-print-group">
                    <div class="pi-print-company">W68 Autoparts &amp; Service Center</div>
                    <div class="pi-print-title">${title}</div>
                    <div class="pi-print-period">${escapeHtml(period)}</div>

                    <div class="pi-print-meta">
                        <div class="pi-print-meta-name">${groupLabel}: <strong>${escapeHtml(group.name || '---')}</strong></div>
                        <div class="pi-print-meta-totals">
                            <span>Total Amount <strong>${escapeHtml(money.format(Number(group.total_amount) || 0))}</strong></span>
                            <span>TOTAL INVOICE: <strong>${escapeHtml(String(group.total_invoices || 0))}</strong></span>
                        </div>
                    </div>

                    <table class="pi-print-table">
                        <thead>
                            <tr>
                                <th class="col-date">Date</th>
                                <th class="col-invoice">Invoice</th>
                                ${isSales ? '<th class="col-salesman">Salesman</th>' : ''}
                                <th class="col-amount">Amount</th>
                            </tr>
                        </thead>
                        <tbody>${body}</tbody>
                    </table>
                </section>
            `;
        }).join('');

        container.innerHTML = groupsHtml;
    }

    function downloadExcel(data) {
        const isSales = data.report_type === 'sales';
        const title = isSales ? 'SALES ORDER REPORT' : 'PURCHASE ORDER REPORT';
        const groupLabel = isSales ? 'CUSTOMER NAME' : 'SUPPLIER NAME';
        const period = prettyPeriod(data);
        const columnCount = isSales ? 4 : 3;

        const rows = [];
        const merged = (text, className = '') => {
            rows.push(`<tr><td colspan="${columnCount}" class="${className}">${escapeHtml(text)}</td></tr>`);
        };

        merged(title, 'title');
        merged(period, 'center');
        merged('');

        (data.groups || []).forEach((group) => {
            merged(`${groupLabel}: ${group.name || '---'}`, 'label');
            merged(`Total Amount: ${money.format(Number(group.total_amount) || 0)}    TOTAL INVOICE: ${group.total_invoices || 0}`, 'label');
            rows.push(`
                <tr>
                    <th>DATE</th>
                    <th>INVOICE</th>
                    ${isSales ? '<th>SALESMAN</th>' : ''}
                    <th>AMOUNT</th>
                </tr>
            `);

            const groupRows = Array.isArray(group.rows) ? group.rows : [];
            if (groupRows.length === 0) {
                rows.push(`<tr><td colspan="${columnCount}" class="center">No paid invoices for this period.</td></tr>`);
            } else {
                groupRows.forEach((row) => {
                    rows.push(`
                        <tr>
                            <td class="text">${escapeHtml(formatDate(row.date))}</td>
                            <td class="text">${escapeHtml(row.invoice_no || '')}</td>
                            ${isSales ? `<td class="text">${escapeHtml(row.salesman || '')}</td>` : ''}
                            <td class="amount">${Number(row.amount) || 0}</td>
                        </tr>
                    `);
                });
            }

            merged('');
        });

        const html = `
            <html>
                <head>
                    <meta charset="utf-8">
                    <style>
                        table { border-collapse: collapse; }
                        td, th { border: 1px solid #999; padding: 4px 6px; font-family: Arial, sans-serif; font-size: 10pt; }
                        .title { font-size: 14pt; font-weight: bold; text-align: center; }
                        .center { text-align: center; }
                        .label { font-weight: bold; }
                        .amount { mso-number-format: '#,##0.00'; text-align: right; }
                        .text { mso-number-format: '\\@'; }
                    </style>
                </head>
                <body>
                    <table>${rows.join('')}</table>
                </body>
            </html>
        `;

        const periodPart = String(data.period_label || '')
            .replace(/[^a-z0-9\-]+/gi, '-')
            .replace(/^-+|-+$/g, '');
        const filename = `${isSales ? 'SALES-ORDER-REPORT' : 'PURCHASE-ORDER-REPORT'}_${periodPart || new Date().toISOString().slice(0, 10)}.xls`;

        const blob = new Blob(['\ufeff', html], { type: 'application/vnd.ms-excel;charset=utf-8' });
        const url = URL.createObjectURL(blob);
        const anchor = document.createElement('a');
        anchor.href = url;
        anchor.download = filename;
        document.body.appendChild(anchor);
        anchor.click();
        anchor.remove();
        setTimeout(() => URL.revokeObjectURL(url), 1500);
    }

    function prettyPeriod(data) {
        const label = String(data.period_label || '').trim();

        if (data.date_type === 'annual') {
            return `ANNUAL - ${label}`;
        }

        if (data.date_type === 'range') {
            return `FROM TO - ${label}`;
        }

        if (data.date_type === 'asof') {
            return `AS OF - ${label.replace(/^as of\s+/i, '')}`;
        }

        return label;
    }

    function formatDate(value) {
        const raw = String(value || '').trim();
        if (!raw) {
            return '';
        }

        const parts = raw.split('-').map((part) => parseInt(part, 10));
        if (parts.length !== 3 || parts.some((part) => !Number.isInteger(part))) {
            return raw;
        }

        const date = new Date(parts[0], parts[1] - 1, parts[2]);
        return date.toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
    }

    async function runWithBusy(button, task) {
        if (!button || button.dataset.busy === '1') {
            return;
        }

        const originalHtml = button.innerHTML;
        button.dataset.busy = '1';
        button.disabled = true;
        button.classList.add('pi-is-busy');

        try {
            await task();
        } finally {
            button.dataset.busy = '0';
            button.disabled = false;
            button.classList.remove('pi-is-busy');
            button.innerHTML = originalHtml;

            if (window.lucide && typeof window.lucide.createIcons === 'function') {
                window.lucide.createIcons();
            }
        }
    }

    function showMessage(text, type) {
        const element = $('pi-message');
        if (!element) {
            return;
        }

        if (!text) {
            hideMessage();
            return;
        }

        const styles = {
            error: 'border-red-200 bg-red-50 text-red-700',
            success: 'border-emerald-200 bg-emerald-50 text-emerald-700',
            info: 'border-slate-200 bg-slate-50 text-slate-700',
        };

        element.className = `no-print rounded-xl border px-4 py-3 text-xs font-bold ${styles[type] || styles.info}`;
        element.textContent = text;
        element.classList.remove('hidden');

        if (type !== 'error') {
            const currentText = text;
            setTimeout(() => {
                if (element.textContent === currentText) {
                    hideMessage();
                }
            }, 4500);
        }
    }

    function hideMessage() {
        const element = $('pi-message');
        if (!element) {
            return;
        }

        element.textContent = '';
        element.classList.add('hidden');
    }

    function csrfToken() {
        return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
    }

    function debounce(callback, wait) {
        let timer = null;
        return function (...args) {
            clearTimeout(timer);
            timer = setTimeout(() => callback.apply(this, args), wait);
        };
    }

    function escapeHtml(value) {
        return String(value ?? '').replace(/[&<>"']/g, (character) => ({
            '&': '&amp;',
            '<': '&lt;',
            '>': '&gt;',
            '"': '&quot;',
            "'": '&#039;',
        }[character]));
    }
})();
