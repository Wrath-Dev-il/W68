{{-- W68_GLOBAL_SOA_AUTO_FEATURE_20260918 --}}
{{-- W68_CUSTOMER_SOA_AUTO_FEATURE_20260918 --}}
@extends('partials.user_account.user_sidebar_navbar')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/Customer_Master-list.css') }}?v={{ time() }}">
@endpush

@section('customer_master_content')
<script>
    // Global function to fix malformed URLs for Customer module
    (function() {
        const originalFetch = window.fetch;
        window.fetch = function(input, init) {
            if (typeof input === 'string') {
                // If the URL starts with /regular/masterlist/customer and we are in /hatdog/public
                if (input.startsWith('/regular/masterlist/customer') && window.location.pathname.includes('/hatdog/public')) {
                    input = '/hatdog/public' + input;
                }
            }
            return originalFetch(input, init);
        };
    })();
</script>
<div id="page-customer-master-root" class="space-y-8 animate-fade-in p-6">

    <!-- HEADER SECTION -->
    <div class="flex flex-col md:flex-row md:items-center justify-between gap-4 bg-white p-5 rounded-2xl border border-slate-100 shadow-sm">
        <div>
            <h2 class="text-lg font-bold text-slate-800 tracking-tight">Customer Master Database</h2>
            <p class="text-xs text-slate-400">Relationship management and transaction monitoring.</p>
        </div>
        
        <div class="flex items-center space-x-3">
            <!-- View Switcher -->
            <div class="flex bg-slate-100 p-1 rounded-xl border border-slate-200">
                <button id="view-table-btn" onclick="toggleView('table')" class="px-3 py-1.5 rounded-lg text-xs font-bold transition-all bg-maroon-gradient text-white shadow-sm">
                    <i data-lucide="list" class="w-4 h-4 inline-block mr-1"></i> Table
                </button>
                <button id="view-card-btn" onclick="toggleView('card')" class="px-3 py-1.5 rounded-lg text-xs font-bold transition-all bg-white text-slate-600">
                    <i data-lucide="layout-grid" class="w-4 h-4 inline-block mr-1"></i> Cards
                </button>
            </div>

            <button onclick="toggleModal('filter-modal', true)" class="px-4 py-2.5 bg-white border border-slate-200 text-slate-700 text-xs font-bold rounded-xl shadow-sm flex items-center space-x-2">
                <i data-lucide="sliders-horizontal" class="w-4 h-4"></i>
                <span>Filter</span>
            </button>
            
            <button onclick="openSoaAutoModal()" class="px-4 py-2.5 bg-amber-50 border border-amber-200 text-amber-800 text-xs font-black rounded-xl shadow-sm flex items-center space-x-2" title="Global SOA(AUTO) Configuration">
                <i data-lucide="mail-clock" class="w-4 h-4"></i>
                <span>SOA(AUTO)</span>
            </button>
            <button onclick="openAddCustomerModal()" class="px-4 py-2.5 bg-maroon-gradient text-white text-xs font-bold rounded-xl shadow-lg flex items-center space-x-2">
                <i data-lucide="plus-circle" class="w-4 h-4 text-gold"></i>
                <span>Add Customer</span>
            </button>
        </div>
    </div>

    <!-- STATS GRID -->
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-6">
        <div id="stat-card-total" onclick="filterWssStatus('')" class="bg-white p-5 rounded-2xl shadow-sm border border-slate-100 flex items-center justify-between cursor-pointer transition-all hover:border-slate-300 hover:shadow-md" title="Click to view all customers">
            <div class="space-y-1">
                <span class="text-[10px] font-bold text-slate-400 uppercase tracking-widest">Total Customer</span>
                <h3 id="stat-total-customers" class="text-2xl font-extrabold text-slate-800">0</h3>
            </div>
            <div class="w-12 h-12 rounded-xl bg-maroon-gradient flex items-center justify-center shadow-lg">
                <i data-lucide="users" class="w-6 h-6 text-gold"></i>
            </div>
        </div>
        <div id="stat-card-auth-no-acct" onclick="filterWssStatus('auth_no_account')" class="bg-white p-5 rounded-2xl shadow-sm border border-slate-100 flex items-center justify-between cursor-pointer transition-all hover:border-blue-500 hover:shadow-md group relative" title="Click to filter customers with QR authorization but no Special Store account">
            <div class="space-y-1">
                <div class="flex items-center gap-1.5">
                    <span class="text-[10px] font-bold text-slate-400 uppercase tracking-widest">WSS AUTH W/O ACCT</span>
                    <span id="badge-auth-no-acct-active" class="hidden px-1.5 py-0.5 text-[8px] font-bold uppercase rounded-full bg-blue-100 text-blue-700">Active</span>
                </div>
                <h3 id="stat-total-auth-no-account" class="text-2xl font-extrabold text-blue-600">0</h3>
            </div>
            <div class="w-12 h-12 rounded-xl bg-maroon-gradient flex items-center justify-center shadow-lg group-hover:scale-105 transition-transform">
                <i data-lucide="key" class="w-6 h-6 text-gold"></i>
            </div>
        </div>
        <div id="stat-card-wss" onclick="filterWssStatus('wss')" class="bg-white p-5 rounded-2xl shadow-sm border border-slate-100 flex items-center justify-between cursor-pointer transition-all hover:border-emerald-500 hover:shadow-md group relative" title="Click to filter WSS customers (Registered)">
            <div class="space-y-1">
                <div class="flex items-center gap-1.5">
                    <span class="text-[10px] font-bold text-slate-400 uppercase tracking-widest">WSS CUSTOMER</span>
                    <span id="badge-wss-active" class="hidden px-1.5 py-0.5 text-[8px] font-bold uppercase rounded-full bg-emerald-100 text-emerald-700">Active</span>
                </div>
                <h3 id="stat-total-wss" class="text-2xl font-extrabold text-emerald-600">0</h3>
            </div>
            <div class="w-12 h-12 rounded-xl bg-maroon-gradient flex items-center justify-center shadow-lg group-hover:scale-105 transition-transform">
                <i data-lucide="store" class="w-6 h-6 text-gold"></i>
            </div>
        </div>
        <div id="stat-card-non-wss" onclick="filterWssStatus('non_wss')" class="bg-white p-5 rounded-2xl shadow-sm border border-slate-100 flex items-center justify-between cursor-pointer transition-all hover:border-amber-500 hover:shadow-md group relative" title="Click to filter Non WSS customers (Not Registered)">
            <div class="space-y-1">
                <div class="flex items-center gap-1.5">
                    <span class="text-[10px] font-bold text-slate-400 uppercase tracking-widest">NON WSS CUSTOMER</span>
                    <span id="badge-non-wss-active" class="hidden px-1.5 py-0.5 text-[8px] font-bold uppercase rounded-full bg-amber-100 text-amber-700">Active</span>
                </div>
                <h3 id="stat-total-non-wss" class="text-2xl font-extrabold text-amber-600">0</h3>
            </div>
            <div class="w-12 h-12 rounded-xl bg-maroon-gradient flex items-center justify-center shadow-lg group-hover:scale-105 transition-transform">
                <i data-lucide="user-x" class="w-6 h-6 text-gold"></i>
            </div>
        </div>
    </div>

    <!-- MAIN SEARCH & FILTER FOR LIST -->
    <div class="flex flex-col sm:flex-row items-center justify-between gap-4">
        <div id="wss-filter-indicator" class="hidden flex items-center gap-2 px-3.5 py-1.5 bg-slate-100 rounded-full border border-slate-200 text-xs font-semibold text-slate-700">
            <span class="w-2 h-2 rounded-full bg-emerald-500 animate-pulse"></span>
            <span id="wss-filter-indicator-text">Filtered: WSS Customer</span>
            <button onclick="filterWssStatus('')" class="ml-1 text-slate-400 hover:text-slate-600 font-bold leading-none" title="Clear filter">&times;</button>
        </div>
        <div class="relative w-full max-w-md ml-auto">
            <input type="text" id="main-search-input" onkeyup="filterMainSearch()" placeholder="Search by name, person or address..." class="w-full px-5 py-3 pl-12 bg-white border border-slate-200 rounded-2xl text-sm shadow-sm outline-none focus:border-maroon focus:ring-4 focus:ring-maroon/5 transition-all">
            <i data-lucide="search" class="w-5 h-5 absolute left-4 top-3 text-slate-400"></i>
        </div>
    </div>

    <!-- TABLE VIEW -->
    <div id="customer-table-container" class="bg-white rounded-3xl border border-slate-100 shadow-sm overflow-hidden">
        <div class="overflow-x-auto custom-scrollbar">
            <table class="w-full text-left border-collapse">
                <thead>
                    <tr class="bg-slate-50/50 text-slate-400 text-[10px] font-bold uppercase tracking-widest">
                        <th class="py-5 px-6">QR Code Picture</th>
                        <th class="py-5 px-6">Name</th>
                        <th class="py-5 px-6 cursor-pointer select-none hover:text-slate-600" onclick="toggleSortWss()" title="Click to sort by Pricelist Account">Pricelist Account <i data-lucide="arrow-up-down" class="inline w-3 h-3 ml-1 text-slate-400"></i></th>
                        <th class="py-5 px-6">QR Validation</th>
                        <th class="py-5 px-6">QR Remaining Time</th>
                        <th class="py-5 px-6">Contact No#</th>
                        <th class="py-5 px-6">Contact Person</th>
                        <th class="py-5 px-6">Address</th>
                        <th class="py-5 px-6 text-center">Action</th>
                    </tr>
                    <tr class="bg-white border-b border-slate-100">
                        <th class="p-2 px-6"></th>
                        <th class="p-2 px-6"><input type="text" id="col-search-name" name="name" onkeyup="filterColumnSearch()" placeholder="Search Name..." class="column-search-input text-[10px]"></th>
                        <th class="p-2 px-6"><input type="text" id="col-search-portal-account" name="portal_account" onkeyup="filterColumnSearch()" placeholder="Username / Email..." class="column-search-input text-[10px]"></th>
                        <th class="p-2 px-6"></th>
                        <th class="p-2 px-6"></th>
                        <th class="p-2 px-6"><input type="text" id="col-search-contact" name="contact_number" onkeyup="filterColumnSearch()" placeholder="Search Contact..." class="column-search-input text-[10px]"></th>
                        <th class="p-2 px-6"><input type="text" id="col-search-person" name="contact_person" onkeyup="filterColumnSearch()" placeholder="Search Person..." class="column-search-input text-[10px]"></th>
                        <th class="p-2 px-6"><input type="text" id="col-search-address" name="address" onkeyup="filterColumnSearch()" placeholder="Search Address..." class="column-search-input text-[10px]"></th>
                        <th class="p-2 px-6"></th>
                    </tr>
                </thead>
                <tbody id="customer-tbody" class="divide-y divide-slate-100 text-sm text-slate-600">
                    <!-- JS Rendered -->
                </tbody>
            </table>
        </div>
    </div>
    <div id="customer-table-pagination" class="p-4 border-t border-slate-100"></div>

    <!-- CARD VIEW -->
    <div id="customer-card-container" class="hidden">
        <div id="customer-card-grid" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-6">
            <!-- JS Rendered -->
        </div>
    </div>
    <div id="customer-card-pagination" class="p-4"></div>

    <!-- ================= MODALS ================= -->

    <!-- VIEW MODAL (30/70 SPLIT) -->
    <div id="view-customer-modal" class="fixed inset-0 z-[900] overflow-y-auto hidden">
        <div class="flex items-center justify-center min-h-screen p-4">
            <div onclick="toggleModal('view-customer-modal', false)" class="fixed inset-0 bg-maroon-900/60 backdrop-blur-sm"></div>
            <div class="modal-animate-in relative bg-white rounded-3xl shadow-2xl max-w-[95vw] w-full h-[90vh] overflow-hidden flex flex-col">
                <!-- Header -->
                <div class="bg-maroon-gradient px-8 py-4 flex items-center justify-between">
                    <div class="flex items-center space-x-3 text-white">
                        <i data-lucide="user-check" class="w-6 h-6 text-gold"></i>
                        <h3 class="text-sm font-bold uppercase tracking-widest">Customer Dashboard Profile</h3>
                    </div>
                    <button onclick="toggleModal('view-customer-modal', false)" class="text-white/70 hover:text-white p-2 hover:bg-white/10 rounded-full">
                        <i data-lucide="x" class="w-6 h-6"></i>
                    </button>
                </div>

                <div class="flex flex-1 overflow-hidden">
                    <!-- RIGHT SIDE (30%): CUSTOMER INFO -->
                    <div class="w-[30%] bg-slate-50 border-r border-slate-200 p-6 overflow-y-auto custom-scrollbar">
                        <!-- Detail Tabs -->
                        <div class="flex p-1 bg-white border border-slate-200 rounded-xl mb-6 shadow-sm">
                            <button onclick="switchDetailTab('info')" id="detail-tab-info" class="flex-1 py-2 rounded-lg text-[10px] font-bold uppercase tracking-widest transition-all bg-maroon text-white">Customer Info</button>
                            <button onclick="switchDetailTab('portal')" id="detail-tab-portal" class="flex-1 py-2 rounded-lg text-[10px] font-bold uppercase tracking-widest transition-all text-slate-400">Portal Access</button>
                        </div>

                        <!-- Tab 1: Customer + Bank Info -->
                        <div id="detail-content-info" class="space-y-6">
                            <div class="text-center pb-6 border-b border-slate-200">
                                <div class="w-24 h-24 rounded-3xl bg-white shadow-md mx-auto mb-3 flex items-center justify-center border border-slate-100">
                                    <i data-lucide="user" class="w-10 h-10 text-maroon/20"></i>
                                </div>
                                <h4 id="view-cust-name" class="text-lg font-extrabold text-slate-800">Name</h4>
                                <span id="view-cust-type" class="px-3 py-1 rounded-full text-[9px] font-bold uppercase tracking-tighter bg-slate-200">Type</span>
                            </div>

                            <div class="grid gap-4">
                                <div><p class="text-[10px] font-bold text-slate-400 uppercase tracking-widest">Contact No#</p><p id="view-cust-contact" class="text-sm text-slate-700 font-semibold"></p></div>
                                <div><p class="text-[10px] font-bold text-slate-400 uppercase tracking-widest">Contact Person</p><p id="view-cust-person" class="text-sm text-slate-700 font-semibold"></p></div>
                                <div><p class="text-[10px] font-bold text-slate-400 uppercase tracking-widest">Address</p><p id="view-cust-address" class="text-sm text-slate-700 font-semibold leading-relaxed"></p></div>
                                <div><p class="text-[10px] font-bold text-slate-400 uppercase tracking-widest">TIN</p><p id="view-cust-tin" class="text-sm text-slate-700 font-mono"></p></div>
                                <div><p class="text-[10px] font-bold text-slate-400 uppercase tracking-widest">Pricing Remarks</p><p id="view-cust-remarks" class="text-sm text-maroon font-bold italic"></p></div>
                                <div><p class="text-[10px] font-bold text-slate-400 uppercase tracking-widest">Terms</p><p id="view-cust-terms" class="text-sm text-slate-700 font-semibold"></p></div>
                            </div>

                            <div class="pt-2">
                                <h5 class="text-xs font-bold text-slate-800 uppercase tracking-widest border-b pb-2 mb-4">Bank Information</h5>
                                <div class="grid gap-4 bg-white p-4 rounded-2xl border border-slate-100 shadow-sm">
                                    <div><p class="text-[10px] font-bold text-slate-400 uppercase tracking-widest">Bank Code</p><p id="view-bank-code" class="text-sm text-slate-700 font-bold"></p></div>
                                    <div><p class="text-[10px] font-bold text-slate-400 uppercase tracking-widest">Account No</p><p id="view-bank-acc" class="text-sm text-slate-700 font-mono"></p></div>
                                    <div><p class="text-[10px] font-bold text-slate-400 uppercase tracking-widest">Bank Name</p><p id="view-bank-name" class="text-sm text-slate-700 font-bold"></p></div>
                                    <div><p class="text-[10px] font-bold text-slate-400 uppercase tracking-widest">Bank Phone</p><p id="view-bank-contact" class="text-sm text-slate-700"></p></div>
                                    <div><p class="text-[10px] font-bold text-slate-400 uppercase tracking-widest">Bank Person</p><p id="view-bank-person" class="text-sm text-slate-700"></p></div>
                                    <div><p class="text-[10px] font-bold text-slate-400 uppercase tracking-widest">Bank Address</p><p id="view-bank-address" class="text-sm text-slate-700"></p></div>
                                </div>
                            </div>
                        </div>

                        <!-- Tab 2: Pricelist Portal Access -->
                        <div id="detail-content-portal" class="hidden space-y-5 animate-fade-in">
                            <div>
                                <h5 class="text-xs font-bold text-slate-800 uppercase tracking-widest">Pricelist Portal Access</h5>
                                <p class="mt-1 text-[9px] font-semibold leading-relaxed text-slate-400">Generate one secure authorization for this customer. The link and QR stop working when expired or deleted.</p>
                            </div>

                            <div id="portal-access-loading" class="hidden rounded-2xl border border-slate-100 bg-white p-6 text-center text-xs font-bold text-slate-400">
                                Loading portal authorization...
                            </div>

                            <div id="portal-access-empty" class="hidden rounded-2xl border border-dashed border-slate-300 bg-white p-5 text-center">
                                <div class="mx-auto mb-3 flex h-12 w-12 items-center justify-center rounded-2xl bg-slate-50">
                                    <i data-lucide="qr-code" class="h-6 w-6 text-maroon"></i>
                                </div>
                                <p id="portal-access-empty-title" class="text-xs font-extrabold text-slate-700">No Active Authorization</p>
                                <p id="portal-access-empty-message" class="mt-1 text-[9px] font-medium leading-relaxed text-slate-400">Generate a customer-specific link and QR code.</p>
                                <button type="button" onclick="openPortalValidityModal('generate')" class="mt-4 w-full rounded-xl bg-maroon px-4 py-3 text-[9px] font-bold uppercase tracking-widest text-white shadow-lg">
                                    Generate Authorization
                                </button>
                                <button id="portal-delete-expired-btn" type="button" onclick="deletePortalAuthorization()" class="mt-2 hidden w-full rounded-xl border border-red-200 bg-red-50 px-4 py-2.5 text-[9px] font-bold uppercase tracking-widest text-red-600">
                                    Delete Expired Authorization
                                </button>
                            </div>

                            <div id="portal-access-active" class="hidden space-y-4">
                                <div class="rounded-2xl border border-emerald-100 bg-emerald-50/60 p-3">
                                    <div class="flex items-center justify-between gap-2">
                                        <span class="text-[9px] font-black uppercase tracking-widest text-emerald-700">Active Authorization</span>
                                        <span id="portal-validity-label" class="rounded-full bg-white px-2 py-1 text-[8px] font-bold text-emerald-700"></span>
                                    </div>
                                    <p id="portal-expiry-label" class="mt-2 text-[9px] font-semibold text-slate-500"></p>
                                </div>

                                <div class="rounded-2xl border border-slate-100 bg-white p-4 shadow-sm">
                                    <div id="portal-qr-code" class="mx-auto flex min-h-[180px] items-center justify-center"></div>
                                    <button type="button" onclick="downloadPortalQr()" class="mt-3 w-full rounded-xl border border-slate-200 bg-slate-50 px-3 py-2.5 text-[9px] font-bold uppercase tracking-widest text-slate-600">
                                        Download QR PNG
                                    </button>
                                </div>

                                <div class="rounded-2xl border border-slate-100 bg-white p-4 shadow-sm">
                                    <p class="mb-2 text-[9px] font-bold uppercase tracking-widest text-slate-400">Authorization Link</p>
                                    <textarea id="portal-access-url" readonly rows="4" class="w-full resize-none rounded-xl border border-slate-200 bg-slate-50 p-3 text-[9px] leading-relaxed text-slate-600 outline-none"></textarea>
                                    <button type="button" onclick="copyPortalLink()" class="mt-2 w-full rounded-xl bg-slate-800 px-3 py-2.5 text-[9px] font-bold uppercase tracking-widest text-white">
                                        Copy Link
                                    </button>
                                </div>

                                <div id="portal-linked-account" class="hidden rounded-2xl border border-blue-100 bg-blue-50/60 p-4">
                                    <div class="flex items-center justify-between">
                                        <p class="text-[9px] font-black uppercase tracking-widest text-blue-700">Registered Pricelist Account</p>
                                        <span class="rounded-full border border-emerald-200 bg-emerald-50 px-2 py-0.5 text-[8px] font-black uppercase tracking-widest text-emerald-700">Registered</span>
                                    </div>
                                    <p id="portal-linked-username" class="mt-2 text-xs font-extrabold text-slate-700"></p>
                                    <p id="portal-linked-email" class="mt-1 break-all text-[9px] font-semibold text-slate-500"></p>

                                    <!-- W68_CUSTOMER_PORTAL_VIEW_PASSWORD_20261007 -->
                                    <div class="mt-3 pt-3 border-t border-blue-100/80">
                                        <div class="flex items-center justify-between">
                                            <div class="flex items-center gap-1.5">
                                                <i data-lucide="key" class="h-3.5 w-3.5 text-slate-500"></i>
                                                <p class="text-[9px] font-black uppercase tracking-widest text-slate-500">Customer Password</p>
                                            </div>
                                            <span id="portal-linked-pwd-badge" class="text-[8px] font-bold uppercase tracking-widest text-slate-400"></span>
                                        </div>
                                        <p id="portal-linked-pwd-hint" class="mt-1 text-[8px] font-medium text-amber-700 hidden"></p>
                                        <div class="mt-1.5 flex items-center justify-between rounded-xl border border-slate-200 bg-white p-2">
                                            <span id="portal-linked-password-val" class="font-mono text-xs font-bold text-slate-700 break-all select-all">••••••••</span>
                                            <div class="flex items-center gap-1 shrink-0 ml-2">
                                                <button type="button" id="portal-linked-pwd-toggle" onclick="togglePortalLinkedPasswordDisplay()" class="rounded-lg border border-slate-200 bg-slate-50 px-2 py-1 text-[9px] font-bold text-slate-600 hover:bg-slate-100">Show</button>
                                                <button type="button" onclick="copyPortalLinkedPasswordText()" class="rounded-lg bg-slate-800 px-2 py-1 text-[9px] font-bold text-white hover:bg-slate-700">Copy</button>
                                            </div>
                                        </div>
                                    </div>

                                    <button id="portal-linked-account-delete" type="button" onclick="deletePortalLinkedAccount()" class="mt-3 w-full rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-[9px] font-black uppercase tracking-widest text-red-600 hover:bg-red-100">
                                        Delete Portal Account
                                    </button>
                                    <p class="mt-1.5 text-[8px] font-semibold leading-relaxed text-slate-400">Deleting the portal account removes only the registered Pricelist login/link. The Customer Master record and authorization/QR are kept so the customer can re-register.</p>
                                </div>

                                <div class="grid grid-cols-1 gap-2">
                                    <button type="button" onclick="openPortalValidityModal('update')" class="rounded-xl border border-amber-200 bg-amber-50 px-3 py-2.5 text-[9px] font-bold uppercase tracking-widest text-amber-700">
                                        Change Validity
                                    </button>
                                    <button type="button" onclick="deletePortalAuthorization()" class="rounded-xl border border-red-200 bg-red-50 px-3 py-2.5 text-[9px] font-bold uppercase tracking-widest text-red-600">
                                        Delete Authorization
                                    </button>
                                </div>
                            </div>

                            <div id="portal-access-error" class="hidden rounded-2xl border border-red-100 bg-red-50 p-4 text-[9px] font-semibold leading-relaxed text-red-600"></div>
                        </div>
                    </div>

                    <!-- LEFT SIDE (70%): TABLES -->
                    <div class="w-[70%] bg-white flex flex-col overflow-hidden">
                        <div class="flex items-center px-6 border-b border-slate-100 bg-slate-50/30">
                            <button onclick="switchViewTab('purchase')" id="tab-btn-purchase" class="px-8 py-5 text-[10px] font-bold uppercase tracking-widest border-b-2 border-maroon text-maroon">Purchase History</button>
                            <button onclick="switchViewTab('ledger')" id="tab-btn-ledger" class="px-8 py-5 text-[10px] font-bold uppercase tracking-widest border-b-2 border-transparent text-slate-400">Ledger / Payment History</button>
                            <button onclick="switchViewTab('brand-discount')" id="tab-btn-brand-discount" class="px-8 py-5 text-[10px] font-bold uppercase tracking-widest border-b-2 border-transparent text-slate-400">Discount</button>
                            <button onclick="switchViewTab('notes')" id="tab-btn-notes" class="px-8 py-5 text-[10px] font-bold uppercase tracking-widest border-b-2 border-transparent text-slate-400">Notes</button>
                        </div>

                        <div class="flex-1 p-6 overflow-hidden flex flex-col space-y-4">
                            <!-- Filters -->
                            <div id="customer-history-filters" class="flex items-center gap-4 bg-slate-50 p-4 rounded-2xl border border-slate-200 shadow-sm">
                                <div class="flex items-center gap-2"><span class="text-[10px] font-bold text-slate-400">From</span><input type="date" id="customer-history-from" class="px-3 py-1.5 bg-white border border-slate-200 rounded-lg text-xs outline-none"></div>
                                <div class="flex items-center gap-2"><span class="text-[10px] font-bold text-slate-400">To</span><input type="date" id="customer-history-to" class="px-3 py-1.5 bg-white border border-slate-200 rounded-lg text-xs outline-none"></div>
                                <button onclick="applyCustomerHistoryDateRange()" class="px-4 py-1.5 bg-maroon text-white text-[10px] font-bold rounded-lg shadow-md">Apply</button>
                            </div>

                            <!-- Tab 1 Content: Purchase History -->
                            <div id="view-container-purchase" class="flex-1 overflow-hidden border border-slate-100 rounded-2xl shadow-sm flex flex-col">
                                <div class="overflow-x-auto flex-1 custom-scrollbar">
                                    <table class="w-full text-left border-collapse min-w-[1200px]">
                                        <thead class="sticky top-0 bg-slate-50 text-slate-400 text-[9px] font-bold uppercase tracking-widest z-10">
                                            <tr class="border-b">
                                                <th class="py-3 px-4">SO No.</th><th class="py-3 px-4">Date</th><th class="py-3 px-4">Inv No</th><th class="py-3 px-4">Item Code</th><th class="py-3 px-4">Description</th><th class="py-3 px-4 text-center">QTY</th><th class="py-3 px-4 text-center">QTY+</th><th class="py-3 px-4">Unit</th><th class="py-3 px-4 text-right">Unit Price</th><th class="py-3 px-4 text-center">%Disc</th><th class="py-3 px-4 text-right">Sub Total</th><th class="py-3 px-4">Particulars</th>
                                            </tr>
                                            <tr class="bg-white border-b">
                                                <th class="p-1.5 px-4"><input type="text" id="purchase-search-onhand" onkeyup="filterPurchaseSearch()" class="column-search-input text-[8px]" placeholder="..."></th>
                                                <th class="p-1.5 px-4"><input type="text" id="purchase-search-date" onkeyup="filterPurchaseSearch()" class="column-search-input text-[8px]" placeholder="..."></th>
                                                <th class="p-1.5 px-4"><input type="text" id="purchase-search-inv" onkeyup="filterPurchaseSearch()" class="column-search-input text-[8px]" placeholder="..."></th>
                                                <th class="p-1.5 px-4"><input type="text" id="purchase-search-code" onkeyup="filterPurchaseSearch()" class="column-search-input text-[8px]" placeholder="..."></th>
                                                <th class="p-1.5 px-4"><input type="text" id="purchase-search-desc" onkeyup="filterPurchaseSearch()" class="column-search-input text-[8px]" placeholder="..."></th>
                                                <th class="p-1.5 px-4"><input type="text" id="purchase-search-qty" onkeyup="filterPurchaseSearch()" class="column-search-input text-[8px]" placeholder="..."></th>
                                                <th class="p-1.5 px-4"><input type="text" id="purchase-search-qplus" onkeyup="filterPurchaseSearch()" class="column-search-input text-[8px]" placeholder="..."></th>
                                                <th class="p-1.5 px-4"><input type="text" id="purchase-search-unit" onkeyup="filterPurchaseSearch()" class="column-search-input text-[8px]" placeholder="..."></th>
                                                <th class="p-1.5 px-4"><input type="text" id="purchase-search-price" onkeyup="filterPurchaseSearch()" class="column-search-input text-[8px]" placeholder="..."></th>
                                                <th class="p-1.5 px-4"><input type="text" id="purchase-search-disc" onkeyup="filterPurchaseSearch()" class="column-search-input text-[8px]" placeholder="..."></th>
                                                <th class="p-1.5 px-4"><input type="text" id="purchase-search-total" onkeyup="filterPurchaseSearch()" class="column-search-input text-[8px]" placeholder="..."></th>
                                                <th class="p-1.5 px-4"><input type="text" id="purchase-search-part" onkeyup="filterPurchaseSearch()" class="column-search-input text-[8px]" placeholder="..."></th>
                                            </tr>
                                        </thead>
                                        <tbody id="purchase-history-tbody" class="divide-y text-[11px] text-slate-600"></tbody>
                                        <tfoot class="sticky bottom-0 bg-slate-100 font-extrabold text-slate-800 text-[11px]">
                                            <tr>
                                                <td colspan="10" class="py-3 px-4 text-right uppercase tracking-widest">Total Purchase History:</td>
                                                <td id="purchase-total-amount" class="py-3 px-4 text-right text-maroon">0.00</td>
                                                <td class="py-3 px-4"></td>
                                            </tr>
                                        </tfoot>
                                    </table>
                                </div>
                            </div>

                            <div id="view-container-ledger" class="hidden flex-1 overflow-hidden border border-slate-100 rounded-2xl shadow-sm flex flex-col">
                                <div class="overflow-x-auto flex-1 custom-scrollbar">
                                    <table class="w-full text-left border-collapse min-w-[1000px]">
                                        <thead class="sticky top-0 bg-slate-50 text-slate-400 text-[9px] font-bold uppercase tracking-widest z-10">
                                            <tr class="border-b">
                                                <th class="py-3 px-4">Date</th>
                                                <th class="py-3 px-4">Code</th>
                                                <th class="py-3 px-4">Module Type</th>
                                                <th class="py-3 px-4">Payment Status</th>
                                                <th class="py-3 px-4 text-right">Debit Amount</th>
                                                <th class="py-3 px-4 text-right">Credit Amount</th>
                                                <th class="py-3 px-4 text-right">Balance</th>
                                            </tr>
                                            <tr class="bg-white border-b">
                                                <th class="p-1.5 px-4"><input type="text" id="ledger-search-date" onkeyup="filterLedgerSearch()" class="column-search-input text-[8px]" placeholder="Search..."></th>
                                                <th class="p-1.5 px-4"><input type="text" id="ledger-search-code" onkeyup="filterLedgerSearch()" class="column-search-input text-[8px]" placeholder="Search..."></th>
                                                <th class="p-1.5 px-4"><input type="text" id="ledger-search-module" onkeyup="filterLedgerSearch()" class="column-search-input text-[8px]" placeholder="Search..."></th>
                                                <th class="p-1.5 px-4"><input type="text" id="ledger-search-title" onkeyup="filterLedgerSearch()" class="column-search-input text-[8px]" placeholder="Search..."></th>
                                                <th class="p-1.5 px-4"><input type="text" id="ledger-search-debit" onkeyup="filterLedgerSearch()" class="column-search-input text-[8px]" placeholder="Search..."></th>
                                                <th class="p-1.5 px-4"><input type="text" id="ledger-search-credit" onkeyup="filterLedgerSearch()" class="column-search-input text-[8px]" placeholder="Search..."></th>
                                                <th class="p-1.5 px-4"><input type="text" id="ledger-search-balance" onkeyup="filterLedgerSearch()" class="column-search-input text-[8px]" placeholder="Search..."></th>
                                            </tr>
                                        </thead>
                                        <tbody id="ledger-tbody" class="divide-y text-[11px] text-slate-600"></tbody>
                                        <tfoot class="sticky bottom-0 bg-slate-100 font-extrabold text-slate-800 text-[11px]">
                                            <tr>
                                                <td colspan="4" class="py-3 px-4 text-right uppercase tracking-widest">Total Ledger:</td>
                                                <td id="ledger-total-debit" class="py-3 px-4 text-right text-red-600">0.00</td>
                                                <td id="ledger-total-credit" class="py-3 px-4 text-right text-emerald-600">0.00</td>
                                                <td id="ledger-total-balance" class="py-3 px-4 text-right text-maroon">0.00</td>
                                            </tr>
                                        </tfoot>
                                    </table>
                                </div>
                            </div>
                            <!-- Tab 3 Content: Customer Discounts (Item / Description / Brand) -->
                            <div id="view-container-brand-discount" class="hidden flex-1 overflow-hidden border border-slate-100 rounded-2xl shadow-sm flex flex-col bg-slate-50/40">
                                <!-- Top Bar with Priority Banner -->
                                <div class="flex flex-wrap items-center justify-between gap-3 px-5 py-3.5 border-b border-slate-100 bg-white">
                                    <div class="flex flex-col gap-1">
                                        <div class="flex items-center gap-2">
                                            <p class="text-[10px] font-black uppercase tracking-[0.18em] text-slate-700">Customer Discounts</p>
                                            <span class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-[8.5px] font-extrabold uppercase tracking-wider bg-amber-50 text-amber-700 border border-amber-200">
                                                Priority: 1. Item &rarr; 2. Description &rarr; 3. Brand
                                            </span>
                                        </div>
                                        <p class="text-[9px] font-semibold text-slate-400">Values autosave while editing. Priority dictates which discount applies during sales.</p>
                                    </div>
                                    <div class="flex items-center gap-3">
                                        <div id="brand-discount-status" class="text-[9px] font-black uppercase tracking-widest text-slate-400">Not loaded</div>
                                        <button id="discount-add-btn" type="button" onclick="openCurrentDiscountModal()" class="rounded-xl bg-maroon px-4 py-2 text-[9px] font-bold uppercase tracking-widest text-white shadow-lg flex items-center gap-1.5 hover:bg-maroon-800 transition-all">
                                            <i data-lucide="plus" class="w-3.5 h-3.5"></i>
                                            <span id="discount-add-btn-label">Add Item</span>
                                        </button>
                                    </div>
                                </div>

                                <!-- Subtabs (Pills) for Item, Description, Brand -->
                                <div class="flex items-center gap-2 px-5 py-2.5 bg-slate-100/70 border-b border-slate-200/60">
                                    <button type="button" onclick="switchDiscountSubtab('product')" id="subtab-btn-product" class="px-4 py-1.5 rounded-xl text-[9.5px] font-bold uppercase tracking-wider transition-all bg-maroon text-white shadow-sm flex items-center gap-1.5">
                                        <span class="w-4 h-4 rounded-full bg-white/20 text-white flex items-center justify-center text-[9px]">1</span>
                                        <span>Per Item</span>
                                    </button>
                                    <button type="button" onclick="switchDiscountSubtab('description')" id="subtab-btn-description" class="px-4 py-1.5 rounded-xl text-[9.5px] font-bold uppercase tracking-wider transition-all bg-white text-slate-600 hover:text-slate-900 border border-slate-200 flex items-center gap-1.5">
                                        <span class="w-4 h-4 rounded-full bg-slate-100 text-slate-700 flex items-center justify-center text-[9px]">2</span>
                                        <span>Per Description</span>
                                    </button>
                                    <button type="button" onclick="switchDiscountSubtab('brand')" id="subtab-btn-brand" class="px-4 py-1.5 rounded-xl text-[9.5px] font-bold uppercase tracking-wider transition-all bg-white text-slate-600 hover:text-slate-900 border border-slate-200 flex items-center gap-1.5">
                                        <span class="w-4 h-4 rounded-full bg-slate-100 text-slate-700 flex items-center justify-center text-[9px]">3</span>
                                        <span>Brand</span>
                                    </button>
                                </div>

                                <!-- Subtab 1: Per Item Discount Table -->
                                <div id="subtab-container-product" class="overflow-x-auto flex-1 custom-scrollbar bg-white">
                                    <table class="w-full text-left border-collapse min-w-[720px]">
                                        <thead class="sticky top-0 bg-slate-50 text-slate-400 text-[9px] font-bold uppercase tracking-widest z-10">
                                            <tr class="border-b">
                                                <th class="py-3 px-4">Product Code</th>
                                                <th class="py-3 px-4">Description</th>
                                                <th class="py-3 px-4">Brand</th>
                                                <th class="py-3 px-4">Discount (Percentage)</th>
                                                <th class="py-3 px-4 text-center">Action</th>
                                            </tr>
                                        </thead>
                                        <tbody id="product-discount-tbody" class="divide-y text-[11px] text-slate-600"></tbody>
                                    </table>
                                </div>

                                <!-- Subtab 2: Per Description Discount Table -->
                                <div id="subtab-container-description" class="hidden overflow-x-auto flex-1 custom-scrollbar bg-white">
                                    <table class="w-full text-left border-collapse min-w-[600px]">
                                        <thead class="sticky top-0 bg-slate-50 text-slate-400 text-[9px] font-bold uppercase tracking-widest z-10">
                                            <tr class="border-b">
                                                <th class="py-3 px-4">Description</th>
                                                <th class="py-3 px-4">Discount (Percentage)</th>
                                                <th class="py-3 px-4 text-center">Action</th>
                                            </tr>
                                        </thead>
                                        <tbody id="description-discount-tbody" class="divide-y text-[11px] text-slate-600"></tbody>
                                    </table>
                                </div>

                                <!-- Subtab 3: Brand Discount Table -->
                                <div id="subtab-container-brand" class="hidden overflow-x-auto flex-1 custom-scrollbar bg-white">
                                    <table class="w-full text-left border-collapse min-w-[600px]">
                                        <thead class="sticky top-0 bg-slate-50 text-slate-400 text-[9px] font-bold uppercase tracking-widest z-10">
                                            <tr class="border-b">
                                                <th class="py-3 px-4">Brand</th>
                                                <th class="py-3 px-4">Discount (Percentage)</th>
                                                <th class="py-3 px-4 text-center">Action</th>
                                            </tr>
                                        </thead>
                                        <tbody id="brand-discount-tbody" class="divide-y text-[11px] text-slate-600"></tbody>
                                    </table>
                                </div>
                            </div>
                            <!-- Tab 4 Content: Customer Notes -->
                            <div id="view-container-notes" class="hidden flex-1 overflow-hidden border border-slate-100 rounded-2xl shadow-sm flex flex-col bg-slate-50/40">
                                <div class="flex items-center justify-between px-5 py-4 border-b border-slate-100 bg-white">
                                    <div>
                                        <p class="text-[10px] font-black uppercase tracking-[0.18em] text-slate-700">Customer Notes</p>
                                        <p class="mt-1 text-[9px] font-semibold text-slate-400">The note saves automatically when you leave the text box.</p>
                                    </div>
                                    <div id="customer-notes-status" class="text-[9px] font-black uppercase tracking-widest text-slate-400">Not loaded</div>
                                </div>
                                <div class="flex-1 p-5 overflow-hidden">
                                    <textarea id="customer-notes-textarea" maxlength="16000" onblur="saveCustomerNotes()" class="w-full h-full min-h-[260px] resize-none rounded-2xl border border-slate-200 bg-white p-5 text-sm leading-relaxed text-slate-700 outline-none transition-all focus:border-maroon focus:ring-4 focus:ring-maroon/5" placeholder="Write notes for this customer..."></textarea>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- ADD CUSTOMER MODAL (WIZARD) -->
    <div id="add-customer-modal" class="fixed inset-0 z-[900] overflow-y-auto hidden">
        <div class="flex items-center justify-center min-h-screen p-4">
            <div onclick="toggleModal('add-customer-modal', false)" class="fixed inset-0 bg-maroon-900/60 backdrop-blur-sm"></div>
            <div class="modal-animate-in relative bg-white rounded-3xl shadow-2xl max-w-2xl w-full max-h-[90vh] overflow-hidden flex flex-col">
                <!-- Header -->
                <div class="bg-maroon-gradient px-8 py-5 flex items-center justify-between">
                    <div class="flex items-center space-x-3 text-white">
                        <i data-lucide="plus-circle" class="w-6 h-6 text-gold"></i>
                        <div>
                            <h3 id="customer-modal-title" class="text-sm font-bold uppercase tracking-widest">Register New Customer</h3>
                            <p id="wizard-step-title" class="text-[10px] text-white/60 font-medium uppercase tracking-tighter">Step 1: Customer Information</p>
                        </div>
                    </div>
                    <button onclick="toggleModal('add-customer-modal', false)" class="text-white/70 hover:text-white p-2 hover:bg-white/10 rounded-full transition-all">
                        <i data-lucide="x" class="w-6 h-6"></i>
                    </button>
                </div>

                <!-- Wizard Progress -->
                <div class="px-8 pt-6">
                    <div class="flex items-center justify-between relative">
                        <div class="absolute top-1/2 left-0 w-full h-0.5 bg-slate-100 -translate-y-1/2 z-0"></div>
                        <div id="wizard-progress-bar" class="absolute top-1/2 left-0 w-0 h-0.5 bg-maroon -translate-y-1/2 z-0 transition-all duration-500"></div>
                        
                        <div class="relative z-10 flex flex-col items-center">
                            <div id="step-dot-1" class="w-8 h-8 rounded-full bg-maroon text-white flex items-center justify-center text-xs font-bold transition-all duration-300 shadow-lg shadow-maroon/20">1</div>
                            <span class="text-[8px] font-bold text-maroon uppercase mt-1 tracking-tighter">Info</span>
                        </div>
                        <div class="relative z-10 flex flex-col items-center">
                            <div id="step-dot-2" class="w-8 h-8 rounded-full bg-slate-100 text-slate-400 flex items-center justify-center text-xs font-bold transition-all duration-300">2</div>
                            <span class="text-[8px] font-bold text-slate-400 uppercase mt-1 tracking-tighter">Bank</span>
                        </div>
                        <div class="relative z-10 flex flex-col items-center">
                            <div id="step-dot-3" class="w-8 h-8 rounded-full bg-slate-100 text-slate-400 flex items-center justify-center text-xs font-bold transition-all duration-300">3</div>
                            <span class="text-[8px] font-bold text-slate-400 uppercase mt-1 tracking-tighter">Review</span>
                        </div>
                    </div>
                </div>

                <!-- Form Content -->
                <form id="add-customer-form" onsubmit="handleWizardSubmit(event)" class="flex-1 overflow-y-auto custom-scrollbar p-8">
                    <!-- Step 1: Customer Information -->
                    <div id="wizard-step-1" class="space-y-6 animate-fade-in">
                        <div class="space-y-4">
                            <div class="group">
                                <label class="block text-[10px] font-bold text-slate-400 uppercase tracking-widest mb-1.5 ml-1">Name</label>
                                <input type="text" name="name" id="wizard-name" required class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl text-sm outline-none focus:border-maroon focus:ring-4 focus:ring-maroon/5 transition-all" placeholder="Enter full name or company">
                            </div>
                            <div class="grid grid-cols-2 gap-4">
                                <div>
                                    <label class="block text-[10px] font-bold text-slate-400 uppercase tracking-widest mb-1.5 ml-1">Contact No#</label>
                                    <input type="text" name="contactNo" id="wizard-contactNo" class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl text-sm outline-none focus:border-maroon focus:ring-4 focus:ring-maroon/5 transition-all" placeholder="09xx-xxx-xxxx">
                                </div>
                                <div>
                                    <label class="block text-[10px] font-bold text-slate-400 uppercase tracking-widest mb-1.5 ml-1">Contact Person</label>
                                    <input type="text" name="contactPerson" id="wizard-contactPerson" class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl text-sm outline-none focus:border-maroon focus:ring-4 focus:ring-maroon/5 transition-all" placeholder="PIC Name">
                                </div>
                            </div>
                            <div>
                                <label class="block text-[10px] font-bold text-slate-400 uppercase tracking-widest mb-1.5 ml-1">Address</label>
                                <textarea name="address" id="wizard-address" rows="2" class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl text-sm outline-none focus:border-maroon focus:ring-4 focus:ring-maroon/5 transition-all resize-none" placeholder="Complete address..."></textarea>
                            </div>
                            <div class="grid grid-cols-2 gap-4">
                                <div>
                                    <label class="block text-[10px] font-bold text-slate-400 uppercase tracking-widest mb-1.5 ml-1">TIN</label>
                                    <input type="text" name="tin" id="wizard-tin" class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl text-sm outline-none focus:border-maroon focus:ring-4 focus:ring-maroon/5 transition-all" placeholder="xxx-xxx-xxx-xxx">
                                </div>
                                <div>
                                    <label class="block text-[10px] font-bold text-slate-400 uppercase tracking-widest mb-1.5 ml-1">Type</label>
                                    <select name="type" id="wizard-type" required class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl text-sm outline-none focus:border-maroon focus:ring-4 focus:ring-maroon/5 transition-all appearance-none">
                                        <option value="Regular">Regular</option>
                                        <option value="B2B Customer">B2B Customer</option>
                                        <option value="Casual">Casual</option>
                                    </select>
                                </div>
                            </div>
                            <div>
                                <label class="block text-[10px] font-bold text-slate-400 uppercase tracking-widest mb-1.5 ml-1">Pricing Remarks</label>
                                <input type="text" name="pricingRemarks" id="wizard-remarks" class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl text-sm outline-none focus:border-maroon focus:ring-4 focus:ring-maroon/5 transition-all" placeholder="e.g. VIP 10% Discount">
                            </div>
                            <div>
                                <label class="block text-[10px] font-bold text-slate-400 uppercase tracking-widest mb-1.5 ml-1">Terms</label>
                                <input type="text" name="terms" id="wizard-terms" class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl text-sm outline-none focus:border-maroon focus:ring-4 focus:ring-maroon/5 transition-all" placeholder="e.g. Net 30 Days">
                            </div>
                        </div>
                    </div>

                    <!-- Step 2: Bank Information -->
                    <div id="wizard-step-2" class="hidden space-y-6 animate-fade-in">
                        <div class="space-y-4">
                            <div class="grid grid-cols-2 gap-4">
                                <div>
                                    <label class="block text-[10px] font-bold text-slate-400 uppercase tracking-widest mb-1.5 ml-1">Bank Code</label>
                                    <input type="text" name="bankCode" id="wizard-bankCode" class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl text-sm outline-none focus:border-maroon focus:ring-4 focus:ring-maroon/5 transition-all" placeholder="e.g. BPI-001">
                                </div>
                                <div>
                                    <label class="block text-[10px] font-bold text-slate-400 uppercase tracking-widest mb-1.5 ml-1">Account No</label>
                                    <input type="text" name="bankAccNo" id="wizard-bankAccNo" class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl text-sm outline-none focus:border-maroon focus:ring-4 focus:ring-maroon/5 transition-all font-mono" placeholder="xxxx-xxxx-xx">
                                </div>
                            </div>
                            <div>
                                <label class="block text-[10px] font-bold text-slate-400 uppercase tracking-widest mb-1.5 ml-1">Bank Name</label>
                                <input type="text" name="bankName" id="wizard-bankName" class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl text-sm outline-none focus:border-maroon focus:ring-4 focus:ring-maroon/5 transition-all" placeholder="Bank branch/name">
                            </div>
                            <div class="grid grid-cols-2 gap-4">
                                <div>
                                    <label class="block text-[10px] font-bold text-slate-400 uppercase tracking-widest mb-1.5 ml-1">Bank Contact</label>
                                    <input type="text" name="bankContact" id="wizard-bankContact" class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl text-sm outline-none focus:border-maroon focus:ring-4 focus:ring-maroon/5 transition-all" placeholder="Phone">
                                </div>
                                <div>
                                    <label class="block text-[10px] font-bold text-slate-400 uppercase tracking-widest mb-1.5 ml-1">Bank Person</label>
                                    <input type="text" name="bankPerson" id="wizard-bankPerson" class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl text-sm outline-none focus:border-maroon focus:ring-4 focus:ring-maroon/5 transition-all" placeholder="Bank Manager/Teller">
                                </div>
                            </div>
                            <div>
                                <label class="block text-[10px] font-bold text-slate-400 uppercase tracking-widest mb-1.5 ml-1">Bank Address</label>
                                <textarea name="bankAddress" id="wizard-bankAddress" rows="2" class="w-full px-4 py-3 bg-slate-50 border border-slate-200 rounded-xl text-sm outline-none focus:border-maroon focus:ring-4 focus:ring-maroon/5 transition-all resize-none" placeholder="Bank branch address..."></textarea>
                            </div>
                        </div>
                    </div>

                    <!-- Step 3: Review -->
                    <div id="wizard-step-3" class="hidden space-y-6 animate-fade-in">
                        <div class="bg-slate-50 rounded-2xl p-6 border border-slate-100 space-y-6">
                            <div>
                                <h4 class="text-[10px] font-bold text-maroon uppercase tracking-widest border-b border-maroon/10 pb-2 mb-4">Customer Details</h4>
                                <div class="grid grid-cols-2 gap-y-4 text-xs">
                                    <div><p class="text-slate-400 font-bold uppercase text-[8px]">Name</p><p id="review-name" class="text-slate-700 font-extrabold"></p></div>
                                    <div><p class="text-slate-400 font-bold uppercase text-[8px]">Type</p><p id="review-type" class="text-slate-700 font-extrabold"></p></div>
                                    <div><p class="text-slate-400 font-bold uppercase text-[8px]">Contact</p><p id="review-contact" class="text-slate-700"></p></div>
                                    <div><p class="text-slate-400 font-bold uppercase text-[8px]">Person</p><p id="review-person" class="text-slate-700"></p></div>
                                    <div class="col-span-2"><p class="text-slate-400 font-bold uppercase text-[8px]">Address</p><p id="review-address" class="text-slate-700 leading-relaxed"></p></div>
                                    <div><p class="text-slate-400 font-bold uppercase text-[8px]">Terms</p><p id="review-terms" class="text-slate-700"></p></div>
                                </div>
                            </div>
                            <div>
                                <h4 class="text-[10px] font-bold text-maroon uppercase tracking-widest border-b border-maroon/10 pb-2 mb-4">Bank Details</h4>
                                <div class="grid grid-cols-2 gap-y-4 text-xs">
                                    <div><p class="text-slate-400 font-bold uppercase text-[8px]">Bank</p><p id="review-bankName" class="text-slate-700 font-extrabold"></p></div>
                                    <div><p class="text-slate-400 font-bold uppercase text-[8px]">Account</p><p id="review-bankAcc" class="text-slate-700 font-mono"></p></div>
                                    <div><p class="text-slate-400 font-bold uppercase text-[8px]">Bank Code</p><p id="review-bankCode" class="text-slate-700"></p></div>
                                    <div><p class="text-slate-400 font-bold uppercase text-[8px]">Bank Person</p><p id="review-bankPerson" class="text-slate-700"></p></div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Footer Buttons -->
                    <div class="mt-10 pt-6 border-t border-slate-100 flex items-center justify-between">
                        <button type="button" id="wizard-prev-btn" onclick="wizardMove(-1)" class="invisible px-6 py-3 bg-slate-100 text-slate-600 text-[10px] font-bold rounded-xl hover:bg-slate-200 transition-all uppercase tracking-widest flex items-center space-x-2">
                            <i data-lucide="chevron-left" class="w-4 h-4"></i>
                            <span>Previous</span>
                        </button>
                        
                        <div class="flex items-center space-x-3">
                            <button type="button" onclick="toggleModal('add-customer-modal', false)" class="px-6 py-3 text-slate-400 text-[10px] font-bold hover:text-slate-600 transition-all uppercase tracking-widest">Cancel</button>
                            <button type="button" id="wizard-next-btn" onclick="handleWizardNext()" class="px-10 py-3 bg-maroon text-white text-[10px] font-bold rounded-xl shadow-lg hover:shadow-maroon/20 transition-all flex items-center space-x-2 uppercase tracking-widest">
                                <span id="next-btn-text">Next Step</span>
                                <i data-lucide="chevron-right" id="next-btn-icon" class="w-4 h-4"></i>
                            </button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>


    <!-- PORTAL AUTHORIZATION VALIDITY MODAL -->
    <div id="portal-validity-modal" class="fixed inset-0 z-[940] hidden overflow-y-auto">
        <div class="flex min-h-screen items-center justify-center p-4">
            <div onclick="closePortalValidityModal()" class="fixed inset-0 bg-maroon-900/40 backdrop-blur-[2px]"></div>
            <div class="modal-animate-in relative w-full max-w-md rounded-3xl bg-white p-8 shadow-2xl">
                <div class="mb-6 flex items-start justify-between gap-4">
                    <div>
                        <h3 id="portal-validity-title" class="text-lg font-extrabold tracking-tight text-slate-800">Generate Portal Authorization</h3>
                        <p class="mt-1 text-xs font-medium leading-relaxed text-slate-400">Choose how long this customer's link and QR code will remain valid.</p>
                    </div>
                    <button type="button" onclick="closePortalValidityModal()" class="rounded-full p-2 text-slate-400 hover:bg-slate-100">
                        <i data-lucide="x" class="h-5 w-5"></i>
                    </button>
                </div>

                <div class="grid grid-cols-[1fr_150px] gap-3">
                    <div>
                        <label for="portal-validity-value" class="mb-1.5 ml-1 block text-[9px] font-bold uppercase tracking-widest text-slate-400">Validity</label>
                        <input id="portal-validity-value" type="number" min="1" max="525600" value="30" class="w-full rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-sm font-bold text-slate-700 outline-none focus:border-maroon">
                    </div>
                    <div>
                        <label for="portal-validity-unit" class="mb-1.5 ml-1 block text-[9px] font-bold uppercase tracking-widest text-slate-400">Unit</label>
                        <select id="portal-validity-unit" class="w-full rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-sm font-bold text-slate-700 outline-none focus:border-maroon">
                            <option value="minutes">Minutes</option>
                            <option value="hours">Hours</option>
                            <option value="days" selected>Days</option>
                        </select>
                    </div>
                </div>

                <div id="portal-validity-error" class="mt-3 hidden rounded-xl bg-red-50 p-3 text-[10px] font-semibold text-red-600"></div>

                <div class="mt-7 flex items-center gap-3">
                    <button type="button" onclick="closePortalValidityModal()" class="flex-1 rounded-xl bg-slate-100 py-3 text-[10px] font-bold uppercase tracking-widest text-slate-600">Cancel</button>
                    <button type="button" id="portal-validity-submit" onclick="submitPortalValidity()" class="flex-1 rounded-xl bg-maroon py-3 text-[10px] font-bold uppercase tracking-widest text-white shadow-lg">Generate</button>
                </div>
            </div>
        </div>
    </div>

    <!-- CONFIRMATION MODAL -->
    <div id="confirm-modal" class="fixed inset-0 z-[950] overflow-y-auto hidden">
        <div class="flex items-center justify-center min-h-screen p-4">
            <div onclick="closeConfirmModal()" class="fixed inset-0 bg-maroon-900/40 backdrop-blur-[2px]"></div>
            <div class="modal-animate-in relative bg-white rounded-3xl shadow-2xl max-w-sm w-full p-8 text-center space-y-6">
                <div id="confirm-icon-container" class="w-20 h-20 rounded-full bg-slate-50 mx-auto flex items-center justify-center shadow-inner">
                    <i id="confirm-icon" data-lucide="help-circle" class="w-10 h-10 text-slate-400"></i>
                </div>
                <div>
                    <h3 id="confirm-title" class="text-lg font-extrabold text-slate-800 tracking-tight">Are you sure?</h3>
                    <p id="confirm-message" class="text-xs text-slate-400 font-medium leading-relaxed mt-2">This action will update the database records.</p>
                </div>
                <div class="flex items-center gap-3">
                    <button onclick="closeConfirmModal()" class="flex-1 py-3 bg-slate-100 text-slate-600 text-[10px] font-bold rounded-xl hover:bg-slate-200 transition-all uppercase tracking-widest">Cancel</button>
                    <button id="confirm-action-btn" class="flex-1 py-3 bg-maroon text-white text-[10px] font-bold rounded-xl shadow-lg hover:shadow-maroon/20 transition-all uppercase tracking-widest">Confirm</button>
                </div>
            </div>
        </div>
    </div>

    <!-- ADD PRODUCT (ITEM) DISCOUNT MODAL -->
    <div id="product-discount-modal" class="fixed inset-0 z-[960] hidden overflow-y-auto">
        <div class="flex min-h-screen items-center justify-center p-4">
            <div onclick="toggleModal('product-discount-modal', false)" class="fixed inset-0 bg-maroon-900/50 backdrop-blur-sm"></div>
            <div class="modal-animate-in relative flex max-h-[85vh] w-full max-w-4xl flex-col overflow-hidden rounded-3xl bg-white shadow-2xl">
                <div class="bg-maroon-gradient px-6 py-5 text-white">
                    <div class="flex items-center justify-between">
                        <div>
                            <h3 class="text-sm font-bold uppercase tracking-widest">Add Item Discount (Per Item)</h3>
                            <p class="mt-1 text-[10px] font-medium text-white/60">Select Product Master items for this customer. (Priority 1)</p>
                        </div>
                        <button type="button" onclick="toggleModal('product-discount-modal', false)" class="rounded-full p-2 text-white/70 hover:bg-white/10 hover:text-white">
                            <i data-lucide="x" class="h-5 w-5"></i>
                        </button>
                    </div>
                </div>
                <div class="border-b border-slate-100 bg-slate-50 p-4">
                    <div class="flex gap-3">
                        <input id="product-discount-search" type="text" onkeyup="filterProductDiscountModal()" placeholder="Search product code, description, brand, part number..." class="flex-1 rounded-xl border border-slate-200 bg-white px-4 py-3 text-xs font-semibold outline-none focus:border-maroon">
                        <button type="button" onclick="addSelectedProductDiscounts()" class="rounded-xl bg-maroon px-5 py-3 text-[10px] font-bold uppercase tracking-widest text-white shadow-lg">Add Selected</button>
                    </div>
                </div>
                <div class="flex-1 overflow-auto custom-scrollbar">
                    <table class="w-full text-left">
                        <thead class="sticky top-0 bg-white text-[9px] font-black uppercase tracking-widest text-slate-400">
                            <tr class="border-b border-slate-100">
                                <th class="px-5 py-3 w-20 text-center">Checkbox</th>
                                <th class="px-5 py-3">Product Code</th>
                                <th class="px-5 py-3">Description</th>
                                <th class="px-5 py-3">Brand</th>
                                <th class="px-5 py-3 text-center">Action</th>
                            </tr>
                        </thead>
                        <tbody id="product-discount-product-tbody" class="divide-y divide-slate-100 text-xs"></tbody>
                    </table>
                </div>
                <div id="product-discount-modal-status" class="border-t border-slate-100 px-5 py-3 text-[9px] font-black uppercase tracking-widest text-slate-400">Not loaded</div>
            </div>
        </div>
    </div>

    <!-- ADD DESCRIPTION DISCOUNT MODAL -->
    <div id="description-discount-modal" class="fixed inset-0 z-[960] hidden overflow-y-auto">
        <div class="flex min-h-screen items-center justify-center p-4">
            <div onclick="toggleModal('description-discount-modal', false)" class="fixed inset-0 bg-maroon-900/50 backdrop-blur-sm"></div>
            <div class="modal-animate-in relative flex max-h-[85vh] w-full max-w-3xl flex-col overflow-hidden rounded-3xl bg-white shadow-2xl">
                <div class="bg-maroon-gradient px-6 py-5 text-white">
                    <div class="flex items-center justify-between">
                        <div>
                            <h3 class="text-sm font-bold uppercase tracking-widest">Add Description Discount</h3>
                            <p class="mt-1 text-[10px] font-medium text-white/60">Select Product Master descriptions for this customer. (Priority 2)</p>
                        </div>
                        <button type="button" onclick="toggleModal('description-discount-modal', false)" class="rounded-full p-2 text-white/70 hover:bg-white/10 hover:text-white">
                            <i data-lucide="x" class="h-5 w-5"></i>
                        </button>
                    </div>
                </div>
                <div class="border-b border-slate-100 bg-slate-50 p-4">
                    <div class="flex gap-3">
                        <input id="description-discount-search" type="text" onkeyup="filterDescriptionDiscountModal()" placeholder="Search description..." class="flex-1 rounded-xl border border-slate-200 bg-white px-4 py-3 text-xs font-semibold outline-none focus:border-maroon">
                        <button type="button" onclick="addSelectedDescriptionDiscounts()" class="rounded-xl bg-maroon px-5 py-3 text-[10px] font-bold uppercase tracking-widest text-white shadow-lg">Add Selected</button>
                    </div>
                </div>
                <div class="flex-1 overflow-auto custom-scrollbar">
                    <table class="w-full text-left">
                        <thead class="sticky top-0 bg-white text-[9px] font-black uppercase tracking-widest text-slate-400">
                            <tr class="border-b border-slate-100">
                                <th class="px-5 py-3 w-20 text-center">Checkbox</th>
                                <th class="px-5 py-3">Description</th>
                                <th class="px-5 py-3 text-center">Action</th>
                            </tr>
                        </thead>
                        <tbody id="description-discount-tbody-modal" class="divide-y divide-slate-100 text-xs"></tbody>
                    </table>
                </div>
                <div id="description-discount-modal-status" class="border-t border-slate-100 px-5 py-3 text-[9px] font-black uppercase tracking-widest text-slate-400">Not loaded</div>
            </div>
        </div>
    </div>

    <!-- ADD BRAND DISCOUNT MODAL -->
    <div id="brand-discount-modal" class="fixed inset-0 z-[960] hidden overflow-y-auto">
        <div class="flex min-h-screen items-center justify-center p-4">
            <div onclick="toggleModal('brand-discount-modal', false)" class="fixed inset-0 bg-maroon-900/50 backdrop-blur-sm"></div>
            <div class="modal-animate-in relative flex max-h-[85vh] w-full max-w-3xl flex-col overflow-hidden rounded-3xl bg-white shadow-2xl">
                <div class="bg-maroon-gradient px-6 py-5 text-white">
                    <div class="flex items-center justify-between">
                        <div>
                            <h3 class="text-sm font-bold uppercase tracking-widest">Add Brand Discount</h3>
                            <p class="mt-1 text-[10px] font-medium text-white/60">Select Product Master brands for this customer.</p>
                        </div>
                        <button type="button" onclick="toggleModal('brand-discount-modal', false)" class="rounded-full p-2 text-white/70 hover:bg-white/10 hover:text-white">
                            <i data-lucide="x" class="h-5 w-5"></i>
                        </button>
                    </div>
                </div>
                <div class="border-b border-slate-100 bg-slate-50 p-4">
                    <div class="flex gap-3">
                        <input id="brand-discount-brand-search" type="text" onkeyup="filterBrandDiscountModal()" placeholder="Search brand..." class="flex-1 rounded-xl border border-slate-200 bg-white px-4 py-3 text-xs font-semibold outline-none focus:border-maroon">
                        <button type="button" onclick="addSelectedBrandDiscounts()" class="rounded-xl bg-maroon px-5 py-3 text-[10px] font-bold uppercase tracking-widest text-white shadow-lg">Add Selected</button>
                    </div>
                </div>
                <div class="flex-1 overflow-auto custom-scrollbar">
                    <table class="w-full text-left">
                        <thead class="sticky top-0 bg-white text-[9px] font-black uppercase tracking-widest text-slate-400">
                            <tr class="border-b border-slate-100">
                                <th class="px-5 py-3 w-20 text-center">Checkbox</th>
                                <th class="px-5 py-3">Brand</th>
                                <th class="px-5 py-3 text-center">Action</th>
                            </tr>
                        </thead>
                        <tbody id="brand-discount-brand-tbody" class="divide-y divide-slate-100 text-xs"></tbody>
                    </table>
                </div>
                <div id="brand-discount-modal-status" class="border-t border-slate-100 px-5 py-3 text-[9px] font-black uppercase tracking-widest text-slate-400">Not loaded</div>
            </div>
        </div>
    </div>

    <!-- SUCCESS MODAL -->
    <div id="success-modal" class="fixed inset-0 z-[1000] overflow-y-auto hidden">
        <div class="flex items-center justify-center min-h-screen p-4">
            <div onclick="toggleModal('success-modal', false)" class="fixed inset-0 bg-emerald-900/20 backdrop-blur-[2px]"></div>
            <div class="modal-animate-in relative bg-white rounded-3xl shadow-2xl max-w-sm w-full p-8 text-center space-y-6 border-b-8 border-emerald-500">
                <div class="w-20 h-20 rounded-full bg-emerald-50 mx-auto flex items-center justify-center shadow-inner animate-bounce">
                    <i data-lucide="check-circle-2" class="w-10 h-10 text-emerald-500"></i>
                </div>
                <div>
                    <h3 id="success-title" class="text-lg font-extrabold text-slate-800 tracking-tight">Success!</h3>
                    <p id="success-message" class="text-xs text-slate-400 font-medium leading-relaxed mt-2">Customer has been registered successfully.</p>
                </div>
                <button onclick="toggleModal('success-modal', false)" class="w-full py-3 bg-emerald-500 text-white text-[10px] font-bold rounded-xl shadow-lg shadow-emerald-500/20 hover:bg-emerald-600 transition-all uppercase tracking-widest">Great, thanks!</button>
            </div>
        </div>
    </div>

</div>
    @include('partials.customer-soa-auto-modal')

@endsection

@push('scripts')
    <script>
        window.customerRoutes = {
            data: '{{ route("regular.customer-master.data") }}',
            create: '{{ route("regular.customer-master.create") }}',
            update: '{{ route("regular.customer-master.update", ["id" => ":id"]) }}',
            delete: '{{ route("regular.customer-master.delete", ["id" => ":id"]) }}',
            purchaseHistory: '{{ route("regular.customer-master.purchase-history", ["id" => ":id"]) }}',
            paymentHistory: '{{ route("regular.customer-master.payment-history", ["id" => ":id"]) }}',
            paymentHistoryDetail: '{{ route("regular.customer-master.payment-history-detail", ["id" => ":id", "salesOrderId" => ":salesOrderId"]) }}',
            notes: '{{ url("/regular/master-list/customer-master/notes/:id") }}',
            portalStatus: '{{ route("regular.customer-master.portal.status", ["id" => ":id"]) }}',
            portalGenerate: '{{ route("regular.customer-master.portal.generate", ["id" => ":id"]) }}',
            portalValidity: '{{ route("regular.customer-master.portal.validity", ["id" => ":id"]) }}',
            portalDelete: '{{ route("regular.customer-master.portal.delete", ["id" => ":id"]) }}',
            brandDiscounts: '{{ route("regular.customer-master.brand-discounts.index", ["id" => ":id"]) }}',
            brandDiscountBrands: '{{ route("regular.customer-master.brand-discounts.brands", ["id" => ":id"]) }}',
            brandDiscountAdd: '{{ route("regular.customer-master.brand-discounts.add", ["id" => ":id"]) }}',
            brandDiscountSave: '{{ route("regular.customer-master.brand-discounts.save", ["id" => ":id"]) }}',
            brandDiscountDelete: '{{ route("regular.customer-master.brand-discounts.delete", ["id" => ":id"]) }}',
            productDiscounts: '{{ route("regular.customer-master.product-discounts.index", ["id" => ":id"]) }}',
            productDiscountProducts: '{{ route("regular.customer-master.product-discounts.products", ["id" => ":id"]) }}',
            productDiscountAdd: '{{ route("regular.customer-master.product-discounts.add", ["id" => ":id"]) }}',
            productDiscountSave: '{{ route("regular.customer-master.product-discounts.save", ["id" => ":id"]) }}',
            productDiscountDelete: '{{ route("regular.customer-master.product-discounts.delete", ["id" => ":id"]) }}',
            descriptionDiscounts: '{{ route("regular.customer-master.description-discounts.index", ["id" => ":id"]) }}',
            descriptionDiscountDescriptions: '{{ route("regular.customer-master.description-discounts.descriptions", ["id" => ":id"]) }}',
            descriptionDiscountAdd: '{{ route("regular.customer-master.description-discounts.add", ["id" => ":id"]) }}',
            descriptionDiscountSave: '{{ route("regular.customer-master.description-discounts.save", ["id" => ":id"]) }}',
            descriptionDiscountDelete: '{{ route("regular.customer-master.description-discounts.delete", ["id" => ":id"]) }}',
            effectiveDiscount: '{{ route("regular.customer-master.effective-discount", ["id" => ":id"]) }}',
            soaAutoStatus: '{{ route("regular.customer-master.soa-auto.status") }}',
            soaAutoSave: '{{ route("regular.customer-master.soa-auto.save") }}',
        };
    </script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
    <script src="{{ asset('js/Customer_Master-list.js') }}?v={{ time() }}"></script>
@endpush
