<div id="page-inventory-reports" class="pi-page space-y-6">
    <!-- Title Card -->
    <div class="flex flex-col xl:flex-row xl:items-center justify-between gap-4 bg-white border border-slate-200 rounded-xl p-5 shadow-sm no-print">
        <div>
            <p class="text-[10px] font-black uppercase tracking-widest text-maroon-700">Reports Engine</p>
            <h2 class="mt-1 text-xl font-black text-slate-900">Paid Invoice Reports</h2>
            <p class="text-xs font-semibold text-slate-500 mt-1">Generate reports for customer and supplier invoices that have already been fully paid.</p>
        </div>
        <div class="inline-flex items-center gap-2 self-start xl:self-center rounded-full border border-emerald-200 bg-emerald-50 px-4 py-2 text-[10px] font-black uppercase tracking-widest text-emerald-700">
            <i data-lucide="badge-check" class="h-4 w-4"></i>
            <span>Paid Invoices Only</span>
        </div>
    </div>

    <!-- Report Type -->
    <div class="bg-white border border-slate-200 rounded-xl p-6 shadow-sm no-print">
        <div class="flex items-center justify-between gap-3 pb-3 border-b border-slate-100">
            <h3 class="text-xs font-black uppercase tracking-widest text-slate-700 flex items-center gap-2">
                <i data-lucide="layout-list" class="w-4 h-4 text-maroon-700"></i>
                Report Type
            </h3>
            <span class="text-[10px] font-bold uppercase tracking-widest text-slate-400">Choose one</span>
        </div>

        <div class="mt-4 grid grid-cols-1 sm:grid-cols-2 gap-4">
            <label class="pi-mode-card is-active" data-mode-card="sales">
                <input type="radio" name="pi-report-type" value="sales" class="sr-only" checked>
                <span class="pi-mode-icon">
                    <i data-lucide="shopping-cart" class="h-5 w-5"></i>
                </span>
                <span class="min-w-0">
                    <span class="block text-sm font-black uppercase tracking-wide text-slate-900">Sales Order</span>
                    <span class="block text-[11px] font-semibold text-slate-500 mt-1">Paid customer invoices</span>
                </span>
                <span class="pi-mode-check">
                    <i data-lucide="check" class="h-3.5 w-3.5"></i>
                </span>
            </label>

            <label class="pi-mode-card" data-mode-card="purchase">
                <input type="radio" name="pi-report-type" value="purchase" class="sr-only">
                <span class="pi-mode-icon">
                    <i data-lucide="truck" class="h-5 w-5"></i>
                </span>
                <span class="min-w-0">
                    <span class="block text-sm font-black uppercase tracking-wide text-slate-900">Purchase Order</span>
                    <span class="block text-[11px] font-semibold text-slate-500 mt-1">Paid supplier invoices</span>
                </span>
                <span class="pi-mode-check">
                    <i data-lucide="check" class="h-3.5 w-3.5"></i>
                </span>
            </label>
        </div>
    </div>

    <!-- Report Configuration -->
    <div class="bg-white border border-slate-200 rounded-xl p-6 shadow-sm no-print">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 pb-4 border-b border-slate-100">
            <h3 class="text-xs font-black uppercase tracking-widest text-slate-700 flex items-center gap-2">
                <i data-lucide="filter" class="w-4 h-4 text-maroon-700"></i>
                Report Configuration
            </h3>
            <span id="pi-mode-badge" class="inline-flex w-fit items-center rounded-full bg-maroon-50 px-3 py-1.5 text-[10px] font-black uppercase tracking-widest text-maroon-800">
                Sales Order
            </span>
        </div>

        <div class="mt-5 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-5">
            <div class="space-y-2">
                <label for="pi-date-type" class="block text-[10px] font-black uppercase tracking-widest text-slate-400">Date Type</label>
                <div class="relative">
                    <select id="pi-date-type" class="w-full bg-slate-50 border border-slate-200 rounded-xl px-4 py-3 text-xs font-semibold text-slate-700 outline-none focus:ring-2 focus:ring-maroon-900/10 focus:border-maroon-900 transition-all appearance-none cursor-pointer">
                        <option value="annual">Annual</option>
                        <option value="range">From To</option>
                        <option value="asof">As Of</option>
                    </select>
                    <div class="absolute inset-y-0 right-0 pr-4 flex items-center pointer-events-none text-slate-400">
                        <i data-lucide="chevron-down" class="h-4 w-4"></i>
                    </div>
                </div>
            </div>

            <div id="pi-annual-wrap" class="space-y-2">
                <label for="pi-year" class="block text-[10px] font-black uppercase tracking-widest text-slate-400">Year</label>
                <input type="number" id="pi-year" min="2000" max="2100" step="1" value="{{ now()->year }}"
                    class="w-full bg-slate-50 border border-slate-200 rounded-xl px-4 py-3 text-xs font-semibold text-slate-700 outline-none focus:ring-2 focus:ring-maroon-900/10 focus:border-maroon-900 transition-all">
            </div>

            <div id="pi-range-wrap" class="hidden sm:col-span-2 space-y-2">
                <label class="block text-[10px] font-black uppercase tracking-widest text-slate-400">Date Range</label>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <span class="mb-1 block text-[9px] font-bold uppercase tracking-widest text-slate-400">From</span>
                        <input type="date" id="pi-date-from"
                            class="w-full bg-slate-50 border border-slate-200 rounded-xl px-4 py-3 text-xs font-semibold text-slate-700 outline-none focus:ring-2 focus:ring-maroon-900/10 focus:border-maroon-900 transition-all">
                    </div>
                    <div>
                        <span class="mb-1 block text-[9px] font-bold uppercase tracking-widest text-slate-400">To</span>
                        <input type="date" id="pi-date-to"
                            class="w-full bg-slate-50 border border-slate-200 rounded-xl px-4 py-3 text-xs font-semibold text-slate-700 outline-none focus:ring-2 focus:ring-maroon-900/10 focus:border-maroon-900 transition-all">
                    </div>
                </div>
            </div>

            <div id="pi-asof-wrap" class="hidden space-y-2">
                <label for="pi-date-asof" class="block text-[10px] font-black uppercase tracking-widest text-slate-400">As Of Date</label>
                <input type="date" id="pi-date-asof"
                    class="w-full bg-slate-50 border border-slate-200 rounded-xl px-4 py-3 text-xs font-semibold text-slate-700 outline-none focus:ring-2 focus:ring-maroon-900/10 focus:border-maroon-900 transition-all">
            </div>
        </div>

        <!-- Sales fields -->
        <div id="pi-sales-fields" class="mt-6 pt-6 border-t border-slate-100">
            <div class="flex flex-col sm:flex-row sm:items-start justify-between gap-3">
                <div>
                    <label class="block text-[10px] font-black uppercase tracking-widest text-slate-400">Customers</label>
                    <p class="mt-1 text-[11px] font-semibold text-slate-400">Add one or more customers. Leave all blank to include every customer.</p>
                </div>
                <button type="button" id="pi-add-customer"
                    class="inline-flex items-center justify-center gap-2 rounded-xl border border-maroon-200 bg-maroon-50 px-4 py-2.5 text-[10px] font-black uppercase tracking-widest text-maroon-800 hover:bg-maroon-100 transition-all">
                    <i data-lucide="plus" class="h-4 w-4"></i>
                    <span>Add Customer</span>
                </button>
            </div>

            <div id="pi-customer-rows" class="mt-4 space-y-3"></div>

            <div class="mt-5 max-w-xl">
                <label for="pi-salesman" class="block text-[10px] font-black uppercase tracking-widest text-slate-400">Sales Man</label>
                <div class="pi-picker relative mt-2">
                    <input type="text" id="pi-salesman" autocomplete="off" placeholder="Search salesman or leave blank for all"
                        class="w-full bg-slate-50 border border-slate-200 rounded-xl px-4 py-3 pr-10 text-xs font-semibold text-slate-700 outline-none focus:ring-2 focus:ring-maroon-900/10 focus:border-maroon-900 transition-all">
                    <input type="hidden" id="pi-salesman-value">
                    <div id="pi-salesman-suggestions" class="pi-suggestion-list hidden"></div>
                    <button type="button" id="pi-clear-salesman" class="absolute inset-y-0 right-3 flex items-center text-slate-400 hover:text-maroon-800" title="Clear salesman">
                        <i data-lucide="x" class="h-4 w-4"></i>
                    </button>
                </div>
                <p class="mt-1.5 text-[10px] font-semibold text-slate-400">Search and select a salesman, or leave blank to include all salesmen.</p>
            </div>
        </div>

        <!-- Purchase fields -->
        <div id="pi-purchase-fields" class="hidden mt-6 pt-6 border-t border-slate-100">
            <div class="flex flex-col sm:flex-row sm:items-start justify-between gap-3">
                <div>
                    <label class="block text-[10px] font-black uppercase tracking-widest text-slate-400">Suppliers</label>
                    <p class="mt-1 text-[11px] font-semibold text-slate-400">Add one or more suppliers. Leave all blank to include every supplier.</p>
                </div>
                <button type="button" id="pi-add-supplier"
                    class="inline-flex items-center justify-center gap-2 rounded-xl border border-maroon-200 bg-maroon-50 px-4 py-2.5 text-[10px] font-black uppercase tracking-widest text-maroon-800 hover:bg-maroon-100 transition-all">
                    <i data-lucide="plus" class="h-4 w-4"></i>
                    <span>Add Supplier</span>
                </button>
            </div>

            <div id="pi-supplier-rows" class="mt-4 space-y-3"></div>
        </div>

        <!-- Actions -->
        <div class="mt-6 pt-5 border-t border-slate-100 flex flex-col-reverse sm:flex-row sm:items-center justify-between gap-3">
            <button type="button" id="pi-clear-btn"
                class="inline-flex items-center justify-center gap-2 rounded-xl border border-slate-200 bg-white px-5 py-3 text-[10px] font-black uppercase tracking-widest text-slate-500 hover:bg-slate-50 transition-all">
                <i data-lucide="rotate-ccw" class="h-4 w-4"></i>
                <span>Clear Filters</span>
            </button>

            <div class="flex flex-col sm:flex-row gap-3 sm:justify-end">
                <button type="button" id="pi-export-btn"
                    class="inline-flex items-center justify-center gap-2 rounded-xl border border-emerald-200 bg-emerald-50 px-5 py-3 text-[10px] font-black uppercase tracking-widest text-emerald-700 hover:bg-emerald-100 transition-all">
                    <i data-lucide="file-spreadsheet" class="h-4 w-4"></i>
                    <span>Export to Excel</span>
                </button>
                <button type="button" id="pi-print-btn"
                    class="inline-flex items-center justify-center gap-2 rounded-xl bg-maroon-900 px-6 py-3 text-[10px] font-black uppercase tracking-widest text-white shadow-md hover:bg-maroon-800 transition-all">
                    <i data-lucide="printer" class="h-4 w-4 text-goldlining-400"></i>
                    <span>Print Report</span>
                </button>
            </div>
        </div>
    </div>

    <div id="pi-message" class="hidden no-print rounded-xl border px-4 py-3 text-xs font-bold"></div>

    <!-- PRINT LAYOUT CONTAINER (Completely isolated for printer layouts) -->
    <div id="print-report-area" class="hidden"></div>
</div>

<template id="pi-customer-row-template">
    <div class="pi-entity-row" data-entity-row>
        <div class="pi-picker relative flex-1">
            <input type="text" class="pi-entity-input w-full bg-slate-50 border border-slate-200 rounded-xl px-4 py-3 pr-10 text-xs font-semibold text-slate-700 outline-none focus:ring-2 focus:ring-maroon-900/10 focus:border-maroon-900 transition-all"
                autocomplete="off" placeholder="Search customer...">
            <input type="hidden" class="pi-entity-id">
            <div class="pi-suggestion-list hidden"></div>
            <span class="pointer-events-none absolute inset-y-0 right-3 flex items-center text-slate-400">
                <i data-lucide="search" class="h-4 w-4"></i>
            </span>
        </div>
        <button type="button" class="pi-remove-entity" title="Remove customer">
            <i data-lucide="x" class="h-4 w-4"></i>
        </button>
    </div>
</template>

<template id="pi-supplier-row-template">
    <div class="pi-entity-row" data-entity-row>
        <div class="pi-picker relative flex-1">
            <input type="text" class="pi-entity-input w-full bg-slate-50 border border-slate-200 rounded-xl px-4 py-3 pr-10 text-xs font-semibold text-slate-700 outline-none focus:ring-2 focus:ring-maroon-900/10 focus:border-maroon-900 transition-all"
                autocomplete="off" placeholder="Search supplier...">
            <input type="hidden" class="pi-entity-id">
            <div class="pi-suggestion-list hidden"></div>
            <span class="pointer-events-none absolute inset-y-0 right-3 flex items-center text-slate-400">
                <i data-lucide="search" class="h-4 w-4"></i>
            </span>
        </div>
        <button type="button" class="pi-remove-entity" title="Remove supplier">
            <i data-lucide="x" class="h-4 w-4"></i>
        </button>
    </div>
</template>

@push('styles')
    <style>
        {!! file_get_contents(resource_path('css/paid_invoice_report.css')) !!}
    </style>
@endpush

@push('scripts')
    <script>
        window.paidInvoiceReportRoutes = {
            customers: "{{ route('invoice-report.customers') }}",
            suppliers: "{{ route('invoice-report.suppliers') }}",
            salesmen: "{{ route('invoice-report.salesmen') }}",
            data: "{{ route('invoice-report.data') }}"
        };
    </script>
    <script>
        {!! file_get_contents(resource_path('js/paid_invoice_report.js')) !!}
    </script>
@endpush
