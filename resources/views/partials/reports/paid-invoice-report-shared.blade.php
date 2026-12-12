@php
    $manilaNow = \Carbon\Carbon::now('Asia/Manila');
    $defaultYear = $manilaNow->format('Y');
    $defaultDate = $manilaNow->format('Y-m-d');
    $defaultFromDate = $manilaNow->copy()->startOfMonth()->format('Y-m-d');
@endphp

{{-- W68_PAID_UNPAID_REPORT_TYPE_20261212 --}}
<div id="page-paid-invoice-report" class="pir-page space-y-6">
    <!-- Title Card -->
    <div class="pir-card no-print">
        <p class="pir-header-eyebrow">Orders Report</p>
        <h2 class="pir-header-title">Sales Order &amp; Purchase Order Report</h2>
        <p class="pir-header-subtitle">Generate, print, and export paid, partially paid, or unpaid invoices for Customers and Suppliers.</p>
    </div>

    <!-- Filters Card -->
    <div class="pir-card no-print">
        <h3 class="pir-section-title">Report Configuration</h3>

        <form id="pir-filter-form" autocomplete="off" onsubmit="return false;">
            <div class="pir-form-grid">
                <!-- Order Type Radio Buttons -->
                <div class="pir-col-6">
                    <label class="pir-label" style="margin-bottom: 8px;">Order Type</label>
                    <div class="pir-radio-group" role="radiogroup" aria-label="Order Type">
                        <label class="pir-radio-card is-active" data-radio-card="sales_order">
                            <input type="radio" name="pir_report_type" value="sales_order" checked>
                            <span>SALES ORDER</span>
                        </label>
                        <label class="pir-radio-card" data-radio-card="purchase_order">
                            <input type="radio" name="pir_report_type" value="purchase_order">
                            <span>PURCHASE ORDER</span>
                        </label>
                    </div>

                    <div style="margin-top: 12px;">
                        <label for="pir-payment-status" class="pir-label" style="margin-bottom: 8px;">Report Type</label>
                        <select id="pir-payment-status" class="pir-control">
                            <option value="both" selected>Both (Unpaid &amp; Paid)</option>
                            <option value="paid">Paid Only</option>
                        </select>
                    </div>
                </div>

                <!-- Date Type Controls -->
                <div class="pir-col-6">
                    <div class="pir-date-row">
                        <div class="pir-col-4">
                            <label for="pir-date-type" class="pir-label" style="margin-bottom: 8px;">Date Type</label>
                            <select id="pir-date-type" class="pir-control">
                                <option value="annual" selected>Annual</option>
                                <option value="from-to">From TO</option>
                                <option value="as-of">As of</option>
                            </select>
                        </div>

                        <div id="pir-wrap-annual" class="pir-col-8" style="grid-column: span 8;">
                            <label for="pir-date-year" class="pir-label" style="margin-bottom: 8px;">Year</label>
                            <input type="number" id="pir-date-year" class="pir-control" min="2000" max="2099" step="1" value="{{ $defaultYear }}">
                        </div>

                        <div id="pir-wrap-from-to" class="pir-col-8 pir-hidden" style="grid-column: span 8;">
                            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px;">
                                <div>
                                    <label for="pir-date-from" class="pir-label" style="margin-bottom: 8px;">From</label>
                                    <input type="date" id="pir-date-from" class="pir-control" value="{{ $defaultFromDate }}">
                                </div>
                                <div>
                                    <label for="pir-date-to" class="pir-label" style="margin-bottom: 8px;">To</label>
                                    <input type="date" id="pir-date-to" class="pir-control" value="{{ $defaultDate }}">
                                </div>
                            </div>
                        </div>

                        <div id="pir-wrap-as-of" class="pir-col-8 pir-hidden" style="grid-column: span 8;">
                            <label for="pir-date-asof" class="pir-label" style="margin-bottom: 8px;">As Of Date</label>
                            <input type="date" id="pir-date-asof" class="pir-control" value="{{ $defaultDate }}">
                        </div>
                    </div>
                </div>

                <!-- SALES ORDER FILTERS -->
                <div id="pir-sales-filters" class="pir-col-12">
                    <div class="pir-form-grid">
                        <!-- Customers (Multiple searchable dropdowns via Add button) -->
                        <div class="pir-col-6">
                            <div class="pir-label-row">
                                <label class="pir-label">Customer</label>
                                <button type="button" id="pir-add-customer-btn" class="pir-btn-add">+ Add Customer</button>
                            </div>
                            <div id="pir-customer-list" class="pir-multi-list"></div>
                        </div>

                        <!-- Salesman Searchable Dropdown -->
                        <div class="pir-col-6">
                            <div class="pir-label-row">
                                <label for="pir-salesman-input" class="pir-label">Sales Man</label>
                            </div>
                            <div id="pir-salesman-box" class="pir-searchable">
                                <input type="text" id="pir-salesman-input" class="pir-searchable-input" placeholder="Search Salesman (All if blank)..." autocomplete="off">
                                <button type="button" id="pir-salesman-clear" class="pir-clear-btn" aria-label="Clear salesman">&times;</button>
                                <button type="button" id="pir-salesman-caret" class="pir-caret-btn" aria-label="Toggle salesman list">&#9662;</button>
                                <div id="pir-salesman-menu" class="pir-dropdown-menu"></div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- PURCHASE ORDER FILTERS -->
                <div id="pir-purchase-filters" class="pir-col-12 pir-hidden">
                    <div class="pir-form-grid">
                        <!-- Suppliers (Multiple searchable dropdowns via Add button) -->
                        <div class="pir-col-6">
                            <div class="pir-label-row">
                                <label class="pir-label">Supplier</label>
                                <button type="button" id="pir-add-supplier-btn" class="pir-btn-add">+ Add Supplier</button>
                            </div>
                            <div id="pir-supplier-list" class="pir-multi-list"></div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="pir-actions-bar">
                <button type="button" id="pir-preview-btn" class="pir-btn pir-btn-secondary">Preview Report</button>
                <button type="button" id="pir-print-btn" class="pir-btn pir-btn-print">Print</button>
                <button type="button" id="pir-excel-btn" class="pir-btn pir-btn-excel">Export to Excel</button>
            </div>

            <div id="pir-status-banner" class="pir-status-banner" role="alert"></div>
        </form>
    </div>

    <!-- Live On-Screen Preview Card -->
    <div id="pir-preview-card" class="pir-card no-print">
        <div id="pir-preview-container" class="pir-empty-state">
            Select filters above and click <strong>Preview Report</strong>, <strong>Print</strong>, or <strong>Export to Excel</strong>.
        </div>
    </div>

    <!-- Dedicated Print Output Area -->
    <div id="pir-print-area"></div>
</div>
