(function (globalScope) {
    'use strict';

    // W68_PAID_UNPAID_REPORT_TYPE_20261212

    function escapeHtml(value) {
        return String(value == null ? '' : value)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function normalizeEntityName(value) {
        return String(value == null ? '' : value)
            .replace(/\s+/g, ' ')
            .trim()
            .toUpperCase();
    }

    function formatMoney(amount) {
        var num = Number(amount || 0);
        if (!Number.isFinite(num)) {
            num = 0;
        }
        return num.toLocaleString('en-US', {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2
        });
    }

    function formatCount(count) {
        var num = parseInt(count || 0, 10);
        if (!Number.isFinite(num)) {
            num = 0;
        }
        return num.toLocaleString('en-US');
    }

    function renderReportSheetHtml(data) {
        if (!data || !data.success) {
            return '<div class="pir-empty-state">Unable to load report data.</div>';
        }

        var isPurchase = data.report_type === 'purchase_order';
        var title = data.report_title || (isPurchase ? 'PURCHASE ORDER REPORT' : 'SALES ORDER REPORT');
        var dateLabel = String(data.date_type_label || 'ANNUAL');
        var dateVal = String(data.date_value_label || '');
        var paymentStatus = data.payment_status === 'paid' ? 'paid' : 'both';
        var paymentStatusLabel = String(
            data.payment_status_label
            || (paymentStatus === 'paid' ? 'PAID ONLY' : 'BOTH (PAID & UNPAID)')
        );
        var baseSubtitle = dateVal ? (dateLabel + ' : ' + dateVal) : dateLabel;
        var subtitle = baseSubtitle + '  |  ' + paymentStatusLabel;
        var groups = Array.isArray(data.groups) ? data.groups : [];

        var html = [];
        html.push('<div class="pir-sheet-wrap">');
        html.push('<div class="pir-sheet-header">');
        html.push('<h2 class="pir-sheet-title">' + escapeHtml(title) + '</h2>');
        html.push('<p class="pir-sheet-subtitle">' + escapeHtml(subtitle) + '</p>');
        html.push('</div>');

        if (groups.length === 0) {
            var emptyText = paymentStatus === 'paid'
                ? 'No paid invoices found for the selected filters.'
                : 'No paid, partially paid, or unpaid orders found for the selected filters.';
            html.push('<div class="pir-empty-state">' + escapeHtml(emptyText) + '</div>');
            html.push('</div>');
            return html.join('');
        }

        groups.forEach(function (group) {
            var entityLabel = isPurchase ? 'SUPPLIER NAME:' : 'CUSTOMER NAME:';
            var entityName = isPurchase
                ? (group.supplier_name || 'Unknown Supplier')
                : (group.customer_name || 'Unknown Customer');
            var totalAmount = formatMoney(group.total_amount || 0);
            var totalPaid = formatMoney(group.total_paid || 0);
            var totalBalance = formatMoney(group.total_balance || 0);
            var totalInvoices = formatCount(group.total_invoices || 0);
            var rows = Array.isArray(group.rows) ? group.rows : [];

            html.push('<div class="pir-group-block">');
            html.push('<div class="pir-group-meta">');
            html.push('<div class="pir-group-meta-line"><span><span class="pir-group-meta-label">' + escapeHtml(entityLabel) + '</span> <span class="pir-group-meta-value">' + escapeHtml(entityName) + '</span></span></div>');
            html.push('<div class="pir-group-meta-line"><span><span class="pir-group-meta-label">Total Amount:</span> <span class="pir-group-meta-value">' + escapeHtml(totalAmount) + '</span></span></div>');
            html.push('<div class="pir-group-meta-line"><span><span class="pir-group-meta-label">Total Paid:</span> <span class="pir-group-meta-value">' + escapeHtml(totalPaid) + '</span></span></div>');
            html.push('<div class="pir-group-meta-line"><span><span class="pir-group-meta-label">Total Balance:</span> <span class="pir-group-meta-value">' + escapeHtml(totalBalance) + '</span></span></div>');
            html.push('<div class="pir-group-meta-line"><span><span class="pir-group-meta-label">TOTAL INVOICE:</span> <span class="pir-group-meta-value">' + escapeHtml(totalInvoices) + '</span></span></div>');
            html.push('</div>');

            html.push('<table class="pir-sheet-table">');
            html.push('<thead><tr>');
            html.push('<th>date</th>');
            html.push('<th>invoice</th>');
            if (!isPurchase) {
                html.push('<th>salesman</th>');
            }
            html.push('<th class="pir-num">AMOUNT</th>');
            html.push('<th class="pir-num">BALANCE</th>');
            html.push('<th>STATUS</th>');
            html.push('</tr></thead>');
            html.push('<tbody>');

            rows.forEach(function (row) {
                html.push('<tr>');
                html.push('<td>' + escapeHtml(row.date || '---') + '</td>');
                html.push('<td>' + escapeHtml(row.invoice || '---') + '</td>');
                if (!isPurchase) {
                    html.push('<td>' + escapeHtml(row.salesman || 'Unassigned') + '</td>');
                }
                html.push('<td class="pir-num">' + escapeHtml(formatMoney(row.amount || 0)) + '</td>');
                html.push('<td class="pir-num">' + escapeHtml(formatMoney(row.balance || 0)) + '</td>');
                html.push('<td>' + escapeHtml(String(row.status || 'PAID').toUpperCase()) + '</td>');
                html.push('</tr>');
            });

            html.push('</tbody>');
            html.push('</table>');
            html.push('</div>');
        });

        html.push('<div class="pir-grand-total">');
        html.push('<span>OVERALL TOTAL INVOICE: ' + escapeHtml(formatCount(data.grand_total_invoices || 0)) + '</span>');
        html.push('<span>OVERALL TOTAL AMOUNT: ' + escapeHtml(formatMoney(data.grand_total_amount || 0)) + '</span>');
        html.push('<span>OVERALL TOTAL PAID: ' + escapeHtml(formatMoney(data.grand_total_paid || 0)) + '</span>');
        html.push('<span>OVERALL TOTAL BALANCE: ' + escapeHtml(formatMoney(data.grand_total_balance || 0)) + '</span>');
        html.push('</div>');
        html.push('</div>');

        return html.join('');
    }

    function initPaidInvoiceReport(rootDoc, cfgOverride) {
        var doc = rootDoc || document;
        var rootEl = doc.getElementById('page-paid-invoice-report');
        if (!rootEl) {
            return null;
        }

        var cfg = cfgOverride || (globalScope && globalScope.paidInvoiceReportConfig) || {};
        var routes = cfg.routes || {};
        var csrfToken = cfg.csrfToken || '';

        // Promote #pir-print-area directly under <body> so @media print prints all pages cleanly
        // without sidebar margin indentation or fixed-position multi-page clipping.
        var printArea = doc.getElementById('pir-print-area');
        if (printArea && doc.body && printArea.parentNode !== doc.body) {
            doc.body.appendChild(printArea);
        }

        var previewContainer = doc.getElementById('pir-preview-container');
        var statusBanner = doc.getElementById('pir-status-banner');
        var paymentStatusSelect = doc.getElementById('pir-payment-status');
        var dateTypeSelect = doc.getElementById('pir-date-type');
        var wrapAnnual = doc.getElementById('pir-wrap-annual');
        var wrapFromTo = doc.getElementById('pir-wrap-from-to');
        var wrapAsOf = doc.getElementById('pir-wrap-as-of');
        var yearInput = doc.getElementById('pir-date-year');
        var fromInput = doc.getElementById('pir-date-from');
        var toInput = doc.getElementById('pir-date-to');
        var asOfInput = doc.getElementById('pir-date-asof');
        var salesFilters = doc.getElementById('pir-sales-filters');
        var purchaseFilters = doc.getElementById('pir-purchase-filters');
        var customerListEl = doc.getElementById('pir-customer-list');
        var supplierListEl = doc.getElementById('pir-supplier-list');
        var addCustomerBtn = doc.getElementById('pir-add-customer-btn');
        var addSupplierBtn = doc.getElementById('pir-add-supplier-btn');
        var previewBtn = doc.getElementById('pir-preview-btn');
        var printBtn = doc.getElementById('pir-print-btn');
        var excelBtn = doc.getElementById('pir-excel-btn');

        var caches = {
            customers: null,
            suppliers: null,
            agents: null
        };
        var activeMenus = [];

        function setStatus(kind, message) {
            if (!statusBanner) {
                return;
            }
            statusBanner.className = 'pir-status-banner' + (kind ? (' is-' + kind) : '');
            statusBanner.textContent = message || '';
        }

        function setLoadingState(isLoading, activeSource) {
            [previewBtn, printBtn, excelBtn].forEach(function (btn) {
                if (btn) {
                    btn.disabled = !!isLoading;
                }
            });
            if (isLoading) {
                var label = activeSource === 'excel'
                    ? 'Generating Excel file...'
                    : (activeSource === 'print' ? 'Preparing Print Report...' : 'Loading Report...');
                setStatus('info', label);
            }
        }

        function closeAllMenus(exceptMenu) {
            activeMenus.forEach(function (menu) {
                if (menu !== exceptMenu) {
                    menu.classList.remove('is-open');
                }
            });
        }

        doc.addEventListener('click', function (ev) {
            var insidePicker = ev.target && typeof ev.target.closest === 'function'
                ? ev.target.closest('.pir-searchable')
                : null;
            if (!insidePicker) {
                closeAllMenus(null);
            }
        });

        async function loadOptions(cacheKey, url, mapFn) {
            if (Array.isArray(caches[cacheKey])) {
                return caches[cacheKey];
            }
            if (!url) {
                return [];
            }
            var response = await fetch(url, {
                method: 'GET',
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json' }
            });
            if (!response.ok) {
                throw new Error('Failed to load options (' + response.status + ')');
            }
            var payload = await response.json();
            var list = mapFn(payload);
            caches[cacheKey] = list;
            return list;
        }

        function createSearchableControl(opts) {
            var box = doc.createElement('div');
            box.className = 'pir-searchable';

            var input = doc.createElement('input');
            input.type = 'text';
            input.className = 'pir-searchable-input';
            input.placeholder = opts.placeholder || 'Search...';
            input.autocomplete = 'off';

            var clearBtn = doc.createElement('button');
            clearBtn.type = 'button';
            clearBtn.className = 'pir-clear-btn';
            clearBtn.innerHTML = '&times;';
            clearBtn.title = 'Clear';

            var caretBtn = doc.createElement('button');
            caretBtn.type = 'button';
            caretBtn.className = 'pir-caret-btn';
            caretBtn.innerHTML = '&#9662;';
            caretBtn.title = 'Toggle options';

            var menu = doc.createElement('div');
            menu.className = 'pir-dropdown-menu';
            menu.addEventListener('mousedown', function (ev) {
                // Keep input focus intact until item click handlers run.
                ev.preventDefault();
            });

            box.appendChild(input);
            box.appendChild(clearBtn);
            box.appendChild(caretBtn);
            box.appendChild(menu);

            activeMenus.push(menu);

            var selected = { id: 0, name: '' };
            var highlightedIndex = -1;

            function syncClearVisibility() {
                if (input.value.trim() !== '' || selected.id > 0 || selected.name !== '') {
                    clearBtn.classList.add('is-visible');
                } else {
                    clearBtn.classList.remove('is-visible');
                }
            }

            function getNavigableButtons() {
                return Array.prototype.slice.call(menu.querySelectorAll('.pir-dropdown-item'));
            }

            function setHighlight(nextIdx) {
                var btns = getNavigableButtons();
                if (btns.length === 0) {
                    highlightedIndex = -1;
                    return;
                }
                if (nextIdx < 0) nextIdx = 0;
                if (nextIdx >= btns.length) nextIdx = btns.length - 1;
                highlightedIndex = nextIdx;
                btns.forEach(function (btn, idx) {
                    btn.classList.toggle('is-selected', idx === highlightedIndex);
                });
                if (btns[highlightedIndex] && typeof btns[highlightedIndex].scrollIntoView === 'function') {
                    btns[highlightedIndex].scrollIntoView({ block: 'nearest' });
                }
            }

            function renderMenuItems(items, term) {
                menu.innerHTML = '';
                highlightedIndex = -1;
                var qNorm = normalizeEntityName(term);

                var allBtn = doc.createElement('button');
                allBtn.type = 'button';
                allBtn.className = 'pir-dropdown-item is-all';
                allBtn.textContent = opts.allLabel || 'Select All';
                allBtn.addEventListener('click', function () {
                    selected = { id: 0, name: '' };
                    input.value = '';
                    syncClearVisibility();
                    menu.classList.remove('is-open');
                });
                if (!qNorm) {
                    menu.appendChild(allBtn);
                }

                var filtered = qNorm
                    ? items.filter(function (it) {
                        return normalizeEntityName(it.name).indexOf(qNorm) !== -1;
                    })
                    : items;

                var visible = filtered.slice(0, 150);
                if (visible.length === 0) {
                    var empty = doc.createElement('div');
                    empty.className = 'pir-dropdown-empty';
                    empty.textContent = 'No matches found.';
                    menu.appendChild(empty);
                    return;
                }

                visible.forEach(function (it) {
                    var itemBtn = doc.createElement('button');
                    itemBtn.type = 'button';
                    itemBtn.className = 'pir-dropdown-item';
                    if (
                        (selected.id > 0 && it.id === selected.id) ||
                        (selected.id === 0 && selected.name !== '' && normalizeEntityName(selected.name) === normalizeEntityName(it.name))
                    ) {
                        itemBtn.classList.add('is-selected');
                    }
                    itemBtn.textContent = it.name;
                    itemBtn.addEventListener('click', function () {
                        selected = { id: Number(it.id || 0), name: String(it.name || '') };
                        input.value = selected.name;
                        syncClearVisibility();
                        menu.classList.remove('is-open');
                    });
                    menu.appendChild(itemBtn);
                });

                if (filtered.length > visible.length) {
                    var moreNote = doc.createElement('div');
                    moreNote.className = 'pir-dropdown-empty';
                    moreNote.textContent = 'Showing first ' + visible.length + ' of ' + filtered.length + ' — type to filter further.';
                    menu.appendChild(moreNote);
                }
            }

            async function openMenu() {
                closeAllMenus(menu);
                menu.classList.add('is-open');
                menu.innerHTML = '<div class="pir-dropdown-empty">Loading...</div>';
                try {
                    var items = await opts.fetchItems();
                    renderMenuItems(items, input.value);
                } catch (err) {
                    menu.innerHTML = '<div class="pir-dropdown-empty">' + escapeHtml(err.message || 'Error loading options') + '</div>';
                }
            }

            input.addEventListener('focus', function () {
                openMenu();
            });

            input.addEventListener('input', function () {
                selected = { id: 0, name: '' };
                syncClearVisibility();
                if (!menu.classList.contains('is-open')) {
                    openMenu();
                } else {
                    opts.fetchItems().then(function (items) {
                        renderMenuItems(items, input.value);
                    }).catch(function () {});
                }
            });

            input.addEventListener('keydown', function (ev) {
                if (ev.key === 'Escape') {
                    menu.classList.remove('is-open');
                    return;
                }
                if (ev.key === 'ArrowDown') {
                    ev.preventDefault();
                    if (!menu.classList.contains('is-open')) {
                        openMenu().then(function () {
                            setHighlight(0);
                        });
                    } else {
                        setHighlight(highlightedIndex + 1);
                    }
                    return;
                }
                if (ev.key === 'ArrowUp') {
                    if (menu.classList.contains('is-open')) {
                        ev.preventDefault();
                        setHighlight(highlightedIndex - 1);
                    }
                    return;
                }
                if (ev.key === 'Enter') {
                    if (menu.classList.contains('is-open')) {
                        var btns = getNavigableButtons().filter(function (b) {
                            return !b.classList.contains('is-all');
                        });
                        var targetBtn = (highlightedIndex >= 0 && getNavigableButtons()[highlightedIndex])
                            ? getNavigableButtons()[highlightedIndex]
                            : (btns.length === 1 ? btns[0] : null);
                        if (targetBtn) {
                            ev.preventDefault();
                            targetBtn.click();
                        }
                    }
                }
            });

            caretBtn.addEventListener('click', function () {
                if (menu.classList.contains('is-open')) {
                    menu.classList.remove('is-open');
                } else {
                    openMenu();
                }
            });

            clearBtn.addEventListener('click', function () {
                selected = { id: 0, name: '' };
                input.value = '';
                syncClearVisibility();
                menu.classList.remove('is-open');
            });

            return {
                element: box,
                focusInput: function () {
                    input.focus();
                },
                getSelection: function () {
                    var typed = input.value.trim();
                    if (selected.id > 0) {
                        return { id: selected.id, name: selected.name };
                    }
                    if (selected.name !== '') {
                        return { id: 0, name: selected.name };
                    }
                    if (typed !== '') {
                        return { id: 0, name: typed };
                    }
                    return { id: 0, name: '' };
                },
                resolveSelectionWithCache: function () {
                    var current = this.getSelection();
                    var list = opts.getCachedItems();
                    if (current.id === 0 && current.name !== '' && Array.isArray(list)) {
                        var norm = normalizeEntityName(current.name);
                        var partialMatches = list.filter(function (it) {
                            return normalizeEntityName(it.name).indexOf(norm) !== -1;
                        });
                        if (partialMatches.length === 1) {
                            return { id: Number(partialMatches[0].id || 0), name: String(partialMatches[0].name || '') };
                        }
                        if (partialMatches.length > 1) {
                            var allSameExactName = partialMatches.every(function (it) {
                                return normalizeEntityName(it.name) === norm;
                            });
                            if (allSameExactName) {
                                return { id: Number(partialMatches[0].id || 0), name: String(partialMatches[0].name || '') };
                            }
                        }
                    }
                    return current;
                },
                destroy: function () {
                    var idx = activeMenus.indexOf(menu);
                    if (idx !== -1) {
                        activeMenus.splice(idx, 1);
                    }
                }
            };
        }

        // Bind existing static Salesman control
        var salesmanCtrl = (function () {
            var box = doc.getElementById('pir-salesman-box');
            var input = doc.getElementById('pir-salesman-input');
            var clearBtn = doc.getElementById('pir-salesman-clear');
            var caretBtn = doc.getElementById('pir-salesman-caret');
            var menu = doc.getElementById('pir-salesman-menu');
            if (!box || !input || !menu) {
                return {
                    getValue: function () { return ''; }
                };
            }

            activeMenus.push(menu);
            var selectedName = '';

            function fetchAgents() {
                return loadOptions('agents', routes.agents, function (payload) {
                    var raw = Array.isArray(payload.agents) ? payload.agents : [];
                    return raw.map(function (name) {
                        return { id: 0, name: String(name || '') };
                    }).filter(function (x) { return x.name !== ''; });
                });
            }

            function syncClear() {
                if (!clearBtn) return;
                if (input.value.trim() !== '') {
                    clearBtn.classList.add('is-visible');
                } else {
                    clearBtn.classList.remove('is-visible');
                }
            }

            function renderAgents(items, term) {
                menu.innerHTML = '';
                var q = String(term || '').trim().toLowerCase();
                if (!q) {
                    var allBtn = doc.createElement('button');
                    allBtn.type = 'button';
                    allBtn.className = 'pir-dropdown-item is-all';
                    allBtn.textContent = 'Select All Salesmen';
                    allBtn.addEventListener('click', function () {
                        selectedName = '';
                        input.value = '';
                        syncClear();
                        menu.classList.remove('is-open');
                    });
                    menu.appendChild(allBtn);
                }

                var filtered = q
                    ? items.filter(function (it) { return it.name.toLowerCase().indexOf(q) !== -1; })
                    : items;

                if (filtered.length === 0) {
                    var empty = doc.createElement('div');
                    empty.className = 'pir-dropdown-empty';
                    empty.textContent = 'No salesmen found.';
                    menu.appendChild(empty);
                    return;
                }

                filtered.slice(0, 150).forEach(function (it) {
                    var btn = doc.createElement('button');
                    btn.type = 'button';
                    btn.className = 'pir-dropdown-item';
                    if (selectedName && selectedName === it.name) {
                        btn.classList.add('is-selected');
                    }
                    btn.textContent = it.name;
                    btn.addEventListener('click', function () {
                        selectedName = it.name;
                        input.value = it.name;
                        syncClear();
                        menu.classList.remove('is-open');
                    });
                    menu.appendChild(btn);
                });
            }

            async function openAgentMenu() {
                closeAllMenus(menu);
                menu.classList.add('is-open');
                menu.innerHTML = '<div class="pir-dropdown-empty">Loading...</div>';
                try {
                    var items = await fetchAgents();
                    renderAgents(items, input.value);
                } catch (err) {
                    menu.innerHTML = '<div class="pir-dropdown-empty">' + escapeHtml(err.message || 'Error loading salesmen') + '</div>';
                }
            }

            input.addEventListener('focus', openAgentMenu);
            input.addEventListener('input', function () {
                selectedName = '';
                syncClear();
                if (!menu.classList.contains('is-open')) {
                    openAgentMenu();
                } else {
                    fetchAgents().then(function (items) {
                        renderAgents(items, input.value);
                    }).catch(function () {});
                }
            });
            input.addEventListener('keydown', function (ev) {
                if (ev.key === 'Escape') menu.classList.remove('is-open');
            });
            if (caretBtn) {
                caretBtn.addEventListener('click', function () {
                    if (menu.classList.contains('is-open')) {
                        menu.classList.remove('is-open');
                    } else {
                        openAgentMenu();
                    }
                });
            }
            if (clearBtn) {
                clearBtn.addEventListener('click', function () {
                    selectedName = '';
                    input.value = '';
                    syncClear();
                    menu.classList.remove('is-open');
                });
            }

            return {
                getValue: function () {
                    return input.value.trim();
                }
            };
        })();

        // Multi-row management for Customers & Suppliers
        var customerRows = [];
        var supplierRows = [];

        function updateRemoveButtons(rowList) {
            var showRemove = rowList.length > 1;
            rowList.forEach(function (entry) {
                if (entry.removeBtn) {
                    entry.removeBtn.style.display = showRemove ? 'inline-flex' : 'none';
                }
            });
        }

        function addEntityRow(listEl, rowList, pickerOpts, options) {
            if (!listEl) return;
            var rowWrap = doc.createElement('div');
            rowWrap.className = 'pir-multi-row';

            var picker = createSearchableControl(pickerOpts);

            var removeBtn = doc.createElement('button');
            removeBtn.type = 'button';
            removeBtn.className = 'pir-btn-remove';
            removeBtn.textContent = 'Remove';

            var entry = { rowWrap: rowWrap, picker: picker, removeBtn: removeBtn };
            removeBtn.addEventListener('click', function () {
                if (rowList.length <= 1) return;
                picker.destroy();
                rowWrap.remove();
                var idx = rowList.indexOf(entry);
                if (idx !== -1) rowList.splice(idx, 1);
                updateRemoveButtons(rowList);
            });

            rowWrap.appendChild(picker.element);
            rowWrap.appendChild(removeBtn);
            listEl.appendChild(rowWrap);
            rowList.push(entry);
            updateRemoveButtons(rowList);
            if (options && options.autoFocus) {
                picker.focusInput();
            }
        }

        function addCustomerRow(options) {
            addEntityRow(customerListEl, customerRows, {
                placeholder: 'Search Customer (All Customers if blank)...',
                allLabel: 'Select All Customers',
                fetchItems: function () {
                    return loadOptions('customers', routes.customers, function (payload) {
                        return Array.isArray(payload.customers) ? payload.customers : [];
                    });
                },
                getCachedItems: function () {
                    return caches.customers;
                }
            }, options);
        }

        function addSupplierRow(options) {
            addEntityRow(supplierListEl, supplierRows, {
                placeholder: 'Search Supplier (All Suppliers if blank)...',
                allLabel: 'Select All Suppliers',
                fetchItems: function () {
                    return loadOptions('suppliers', routes.suppliers, function (payload) {
                        return Array.isArray(payload.suppliers) ? payload.suppliers : [];
                    });
                },
                getCachedItems: function () {
                    return caches.suppliers;
                }
            }, options);
        }

        function getReportType() {
            var checked = rootEl.querySelector('input[name="pir_report_type"]:checked');
            return checked ? checked.value : 'sales_order';
        }

        function syncReportTypeUI() {
            var type = getReportType();
            var cards = rootEl.querySelectorAll('[data-radio-card]');
            cards.forEach(function (card) {
                var cardType = card.getAttribute('data-radio-card');
                card.classList.toggle('is-active', cardType === type);
            });
            if (salesFilters) {
                salesFilters.classList.toggle('pir-hidden', type !== 'sales_order');
            }
            if (purchaseFilters) {
                purchaseFilters.classList.toggle('pir-hidden', type !== 'purchase_order');
            }
        }

        function syncDateTypeUI() {
            var dateType = dateTypeSelect ? dateTypeSelect.value : 'annual';
            if (wrapAnnual) wrapAnnual.classList.toggle('pir-hidden', dateType !== 'annual');
            if (wrapFromTo) wrapFromTo.classList.toggle('pir-hidden', dateType !== 'from-to');
            if (wrapAsOf) wrapAsOf.classList.toggle('pir-hidden', dateType !== 'as-of');
        }

        async function ensureCacheForTypedRows(rows, cacheKey, url, mapFn) {
            if (Array.isArray(caches[cacheKey])) {
                return;
            }
            var hasUnresolvedTyped = rows.some(function (entry) {
                var sel = entry.picker.getSelection();
                return sel.id === 0 && sel.name !== '';
            });
            if (hasUnresolvedTyped) {
                try {
                    await loadOptions(cacheKey, url, mapFn);
                } catch (_) {
                    // Fall back to server-side name matching if lookup fetch fails.
                }
            }
        }

        async function collectPayload() {
            var reportType = getReportType();
            var dateType = dateTypeSelect ? dateTypeSelect.value : 'annual';
            var payload = {
                report_type: reportType,
                payment_status: paymentStatusSelect ? paymentStatusSelect.value : 'both',
                date_type: dateType,
                date: '',
                date_from: '',
                date_to: ''
            };

            if (dateType === 'annual') {
                var year = yearInput ? yearInput.value.trim() : '';
                if (!/^\d{4}$/.test(year)) {
                    throw new Error('Please enter a valid 4-digit year (e.g. 2026).');
                }
                payload.date = year;
            } else if (dateType === 'from-to') {
                var df = fromInput ? fromInput.value.trim() : '';
                var dt = toInput ? toInput.value.trim() : '';
                if (!df || !dt) {
                    throw new Error('Please select both From Date and To Date.');
                }
                if (df > dt) {
                    throw new Error('From Date cannot be later than To Date.');
                }
                payload.date_from = df;
                payload.date_to = dt;
            } else if (dateType === 'as-of') {
                var ao = asOfInput ? asOfInput.value.trim() : '';
                if (!ao) {
                    throw new Error('Please select an As Of date.');
                }
                payload.date = ao;
            }

            if (reportType === 'sales_order') {
                await ensureCacheForTypedRows(customerRows, 'customers', routes.customers, function (res) {
                    return Array.isArray(res.customers) ? res.customers : [];
                });
                var custIds = [];
                var custNames = [];
                customerRows.forEach(function (entry) {
                    var sel = entry.picker.resolveSelectionWithCache();
                    if (sel.id > 0 && custIds.indexOf(sel.id) === -1) {
                        custIds.push(sel.id);
                    }
                    if (sel.name !== '' && custNames.indexOf(sel.name) === -1) {
                        custNames.push(sel.name);
                    }
                });
                payload.customer_ids = custIds;
                payload.customer_names = custNames;
                payload.salesman = salesmanCtrl.getValue();
            } else {
                await ensureCacheForTypedRows(supplierRows, 'suppliers', routes.suppliers, function (res) {
                    return Array.isArray(res.suppliers) ? res.suppliers : [];
                });
                var supIds = [];
                var supNames = [];
                supplierRows.forEach(function (entry) {
                    var sel = entry.picker.resolveSelectionWithCache();
                    if (sel.id > 0 && supIds.indexOf(sel.id) === -1) {
                        supIds.push(sel.id);
                    }
                    if (sel.name !== '' && supNames.indexOf(sel.name) === -1) {
                        supNames.push(sel.name);
                    }
                });
                payload.supplier_ids = supIds;
                payload.supplier_names = supNames;
            }

            return payload;
        }

        async function fetchReportData(payload) {
            var response = await fetch(routes.data, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrfToken
                },
                body: JSON.stringify(payload)
            });

            var json = await response.json();
            if (!response.ok || !json.success) {
                throw new Error((json && json.message) ? json.message : 'Failed to generate report.');
            }

            return json;
        }

        function updateRenderedReport(data) {
            var sheetHtml = renderReportSheetHtml(data);
            if (previewContainer) {
                previewContainer.className = '';
                previewContainer.innerHTML = sheetHtml;
            }
            if (printArea) {
                printArea.innerHTML = sheetHtml;
            }
        }

        async function handlePreviewOrPrint(shouldPrint) {
            setStatus('', '');
            var payload;
            try {
                payload = await collectPayload();
            } catch (valErr) {
                setStatus('error', valErr.message);
                return;
            }

            setLoadingState(true, shouldPrint ? 'print' : 'preview');
            try {
                var data = await fetchReportData(payload);
                updateRenderedReport(data);

                var totalInv = Number(data.grand_total_invoices || 0);
                var isPaidOnly = data.payment_status === 'paid';
                var totalAmount = formatMoney(data.grand_total_amount || 0);
                var totalBalance = formatMoney(data.grand_total_balance || 0);
                var statusMessage;
                if (totalInv > 0) {
                    statusMessage = isPaidOnly
                        ? ('Loaded ' + formatCount(totalInv) + ' paid invoice(s) totaling ' + totalAmount + '.')
                        : ('Loaded ' + formatCount(totalInv) + ' order(s) totaling ' + totalAmount + '; outstanding balance ' + totalBalance + '.');
                } else {
                    statusMessage = isPaidOnly
                        ? 'No paid invoices found for the selected filters.'
                        : 'No paid, partially paid, or unpaid orders found for the selected filters.';
                }
                setStatus('info', statusMessage);

                if (shouldPrint) {
                    setTimeout(function () {
                        globalScope.print();
                    }, 60);
                }
            } catch (err) {
                setStatus('error', err.message || 'Failed to generate report.');
            } finally {
                setLoadingState(false);
            }
        }

        function parseFilenameFromDisposition(disposition, fallback) {
            if (!disposition) return fallback;
            var utf8Match = /filename\*=UTF-8''([^;]+)/i.exec(disposition);
            if (utf8Match && utf8Match[1]) {
                try {
                    return decodeURIComponent(utf8Match[1].replace(/["']/g, ''));
                } catch (_) {}
            }
            var asciiMatch = /filename="?([^";\n]+)"?/i.exec(disposition);
            if (asciiMatch && asciiMatch[1]) {
                return asciiMatch[1].trim();
            }
            return fallback;
        }

        async function handleExportExcel() {
            setStatus('', '');
            var payload;
            try {
                payload = await collectPayload();
            } catch (valErr) {
                setStatus('error', valErr.message);
                return;
            }

            setLoadingState(true, 'excel');
            try {
                var response = await fetch(routes.exportExcel, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet, application/json',
                        'X-CSRF-TOKEN': csrfToken
                    },
                    body: JSON.stringify(payload)
                });

                var contentType = String(response.headers.get('content-type') || '').toLowerCase();
                if (!response.ok || contentType.indexOf('application/json') !== -1) {
                    var errJson = await response.json().catch(function () { return {}; });
                    throw new Error(errJson.message || ('Excel export failed (' + response.status + ').'));
                }

                var blob = await response.blob();
                var isPaidOnlyExport = payload.payment_status === 'paid';
                var defaultName;
                if (payload.report_type === 'purchase_order') {
                    defaultName = isPaidOnlyExport ? 'purchase-order-paid-report.xlsx' : 'purchase-order-report.xlsx';
                } else {
                    defaultName = isPaidOnlyExport ? 'sales-order-paid-report.xlsx' : 'sales-order-report.xlsx';
                }
                var filename = parseFilenameFromDisposition(response.headers.get('content-disposition'), defaultName);

                var urlCreator = globalScope.URL || globalScope.webkitURL;
                var blobUrl = urlCreator.createObjectURL(blob);
                var link = doc.createElement('a');
                link.href = blobUrl;
                link.download = filename;
                doc.body.appendChild(link);
                link.click();
                link.remove();
                setTimeout(function () {
                    urlCreator.revokeObjectURL(blobUrl);
                }, 1500);

                setStatus('info', 'Excel report downloaded: ' + filename);
            } catch (err) {
                setStatus('error', err.message || 'Excel export failed.');
            } finally {
                setLoadingState(false);
            }
        }

        // Bind events
        rootEl.querySelectorAll('input[name="pir_report_type"]').forEach(function (radio) {
            radio.addEventListener('change', syncReportTypeUI);
        });

        if (dateTypeSelect) {
            dateTypeSelect.addEventListener('change', syncDateTypeUI);
        }

        if (addCustomerBtn) {
            addCustomerBtn.addEventListener('click', function () {
                addCustomerRow({ autoFocus: true });
            });
        }

        if (addSupplierBtn) {
            addSupplierBtn.addEventListener('click', function () {
                addSupplierRow({ autoFocus: true });
            });
        }

        if (previewBtn) {
            previewBtn.addEventListener('click', function () {
                handlePreviewOrPrint(false);
            });
        }

        if (printBtn) {
            printBtn.addEventListener('click', function () {
                handlePreviewOrPrint(true);
            });
        }

        if (excelBtn) {
            excelBtn.addEventListener('click', handleExportExcel);
        }

        // Initialize with 1 Customer row and 1 Supplier row
        addCustomerRow();
        addSupplierRow();
        syncReportTypeUI();
        syncDateTypeUI();

        return {
            collectPayload: collectPayload,
            addCustomerRow: addCustomerRow,
            addSupplierRow: addSupplierRow,
            syncReportTypeUI: syncReportTypeUI,
            syncDateTypeUI: syncDateTypeUI,
            renderReportSheetHtml: renderReportSheetHtml
        };
    }

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = {
            initPaidInvoiceReport: initPaidInvoiceReport,
            renderReportSheetHtml: renderReportSheetHtml
        };
    }

    if (typeof document !== 'undefined') {
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', function () {
                initPaidInvoiceReport(document);
            });
        } else {
            initPaidInvoiceReport(document);
        }
    }
})(typeof window !== 'undefined' ? window : globalThis);
