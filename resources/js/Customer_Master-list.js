/**
 * Customer Master List Client Logic
 */

let customers = [];
let ledgerData = [];
let currentView = 'table'; // 'table' or 'card'
let currentActiveViewTab = 'purchase';
let currentActiveDetailTab = 'info';
let currentPage = 1;
let perPage = 50;
let pagination = null;
let searchValues = {};
let generalSearch = '';
let activeWssFilter = '';
let wssSortDir = '';
let currentCustomerHistoryId = null;
let currentCustomerNotesOriginal = '';
let customerNotesSaveRequest = 0;
let currentPortalCustomerId = null;
let currentPortalAuthorization = null;
let currentPortalLoadId = null;
let portalValidityMode = 'generate';
let currentDiscountSubtab = 'product';
let productDiscounts = [];
let availableProductDiscountProducts = [];
let currentProductDiscountLoadId = null;
let productDiscountSaveTimers = {};
let productDiscountModalSearchTimer = null;

let descriptionDiscounts = [];
let availableDescriptionDiscountDescriptions = [];
let currentDescriptionDiscountLoadId = null;
let descriptionDiscountSaveTimers = {};
let descriptionDiscountModalSearchTimer = null;

let brandDiscounts = [];
let availableBrandDiscountBrands = [];
let currentBrandDiscountLoadId = null;
let brandDiscountSaveTimers = {};
let brandDiscountModalSearchTimer = null;

let currentWizardStep = 1;
let customerFormMode = 'create';
let editingCustomerId = null;
const CUSTOMER_ENDPOINTS = (() => {
    const r = window.customerRoutes || {
        data: '/admin/masterlist/customer/data',
        create: '/admin/masterlist/customer/create',
        update: '/admin/masterlist/customer/update/:id',
        delete: '/admin/masterlist/customer/delete/:id'
    };
    return {
        data: r.data,
        create: r.create,
        update: (id) => r.update.replace(':id', id),
        delete: (id) => r.delete.replace(':id', id),
        purchaseHistory: (id) => (r.purchaseHistory || '/admin/masterlist/customer/purchase-history/:id').replace(':id', id),
        paymentHistory: (id) => (r.paymentHistory || '/admin/masterlist/customer/payment-history/:id').replace(':id', id),
        paymentHistoryDetail: (id, salesOrderId) => (r.paymentHistoryDetail || '/admin/masterlist/customer/payment-history/:id/invoice/:salesOrderId')
            .replace(':id', id)
            .replace(':salesOrderId', salesOrderId),
        notes: (id) => (r.notes || '/admin/masterlist/customer/notes/:id').replace(':id', id),
        portalStatus: (id) => (r.portalStatus || '/admin/masterlist/customer/portal-access/:id').replace(':id', id),
        portalGenerate: (id) => (r.portalGenerate || '/admin/masterlist/customer/portal-access/:id/generate').replace(':id', id),
        portalValidity: (id) => (r.portalValidity || '/admin/masterlist/customer/portal-access/:id/validity').replace(':id', id),
        portalDelete: (id) => (r.portalDelete || '/admin/masterlist/customer/portal-access/:id/delete').replace(':id', id),
        brandDiscounts: (id) => (r.brandDiscounts || '/admin/masterlist/customer/brand-discounts/:id').replace(':id', id),
        brandDiscountBrands: (id) => (r.brandDiscountBrands || '/admin/masterlist/customer/brand-discounts/:id/brands').replace(':id', id),
        brandDiscountAdd: (id) => (r.brandDiscountAdd || '/admin/masterlist/customer/brand-discounts/:id/add').replace(':id', id),
        brandDiscountSave: (id) => (r.brandDiscountSave || '/admin/masterlist/customer/brand-discounts/:id/save').replace(':id', id),
        brandDiscountDelete: (id) => (r.brandDiscountDelete || '/admin/masterlist/customer/brand-discounts/:id/delete').replace(':id', id),
        productDiscounts: (id) => (r.productDiscounts || '/admin/masterlist/customer/product-discounts/:id').replace(':id', id),
        productDiscountProducts: (id) => (r.productDiscountProducts || '/admin/masterlist/customer/product-discounts/:id/products').replace(':id', id),
        productDiscountAdd: (id) => (r.productDiscountAdd || '/admin/masterlist/customer/product-discounts/:id/add').replace(':id', id),
        productDiscountSave: (id) => (r.productDiscountSave || '/admin/masterlist/customer/product-discounts/:id/save').replace(':id', id),
        productDiscountDelete: (id) => (r.productDiscountDelete || '/admin/masterlist/customer/product-discounts/:id/delete').replace(':id', id),
        descriptionDiscounts: (id) => (r.descriptionDiscounts || '/admin/masterlist/customer/description-discounts/:id').replace(':id', id),
        descriptionDiscountDescriptions: (id) => (r.descriptionDiscountDescriptions || '/admin/masterlist/customer/description-discounts/:id/descriptions').replace(':id', id),
        descriptionDiscountAdd: (id) => (r.descriptionDiscountAdd || '/admin/masterlist/customer/description-discounts/:id/add').replace(':id', id),
        descriptionDiscountSave: (id) => (r.descriptionDiscountSave || '/admin/masterlist/customer/description-discounts/:id/save').replace(':id', id),
        descriptionDiscountDelete: (id) => (r.descriptionDiscountDelete || '/admin/masterlist/customer/description-discounts/:id/delete').replace(':id', id),
        effectiveDiscount: (id) => (r.effectiveDiscount || '/admin/masterlist/customer/effective-discount/:id').replace(':id', id),
        soaAutoStatus: r.soaAutoStatus || '/admin/master-list/customer-master/soa-auto',
        soaAutoSave: r.soaAutoSave || '/admin/master-list/customer-master/soa-auto'
    };
})();

function getCsrfToken() {
    return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
}

function safeString(value) {
    return String(value ?? '');
}

function escapeHtml(value) {
    return safeString(value).replace(/[&<>"']/g, (char) => ({
        '&': '&amp;',
        '<': '&lt;',
        '>': '&gt;',
        '"': '&quot;',
        "'": '&#039;'
    }[char]));
}

function displayValue(value) {
    const text = safeString(value).trim();
    return text ? escapeHtml(text) : 'N/A';
}

function formatMoney(value) {
    const number = Number(value || 0);
    return number.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

function paymentStatusBadge(status) {
    let value = safeString(status || 'Not Paid').trim() || 'Not Paid';
    const legacyKey = value.toLowerCase();

    // Customer Master uses exactly Paid / Not Paid / Returned.
    // Keep older cached API values visually compatible during deployment.
    if (legacyKey === 'unpaid' || legacyKey === 'partial') {
        value = 'Not Paid';
    }

    const key = value.toLowerCase();
    const classes = key === 'paid'
        ? 'bg-emerald-50 text-emerald-700 border-emerald-200'
        : (key === 'returned'
            ? 'bg-amber-50 text-amber-700 border-amber-200'
            : 'bg-red-50 text-red-700 border-red-200');

    return `<span class="inline-flex items-center rounded-full border px-2 py-0.5 text-[8px] font-black uppercase tracking-widest ${classes}">${escapeHtml(value)}</span>`;
}

function setInputValue(id, value) {
    const input = document.getElementById(id);
    if (input) input.value = value ?? '';
}

const W68_QR_BRAND_BG = '#4b0000';
const W68_QR_BRAND_TEXT = '#f6d34a';

function drawRoundedRect(ctx, x, y, width, height, radius) {
    const r = Math.min(radius, width / 2, height / 2);
    ctx.beginPath();
    ctx.moveTo(x + r, y);
    ctx.lineTo(x + width - r, y);
    ctx.quadraticCurveTo(x + width, y, x + width, y + r);
    ctx.lineTo(x + width, y + height - r);
    ctx.quadraticCurveTo(x + width, y + height, x + width - r, y + height);
    ctx.lineTo(x + r, y + height);
    ctx.quadraticCurveTo(x, y + height, x, y + height - r);
    ctx.lineTo(x, y + r);
    ctx.quadraticCurveTo(x, y, x + r, y);
    ctx.closePath();
}

function stampW68OnQrCanvas(canvas) {
    if (!canvas || canvas.dataset.w68Stamped === '1') return;

    const ctx = canvas.getContext('2d');
    if (!ctx) return;

    const size = Math.min(canvas.width || 0, canvas.height || 0);
    if (!size) return;

    const badgeWidth = Math.max(Math.round(size * 0.3), 18);
    const badgeHeight = Math.max(Math.round(size * 0.16), 10);
    const x = Math.round((canvas.width - badgeWidth) / 2);
    const y = Math.round((canvas.height - badgeHeight) / 2);
    const padding = Math.max(Math.round(size * 0.018), 1);
    const radius = Math.max(Math.round(badgeHeight * 0.22), 2);
    const fontSize = Math.max(Math.round(badgeHeight * 0.56), 7);

    ctx.save();
    ctx.fillStyle = '#ffffff';
    drawRoundedRect(ctx, x - padding, y - padding, badgeWidth + padding * 2, badgeHeight + padding * 2, radius + padding);
    ctx.fill();

    ctx.fillStyle = W68_QR_BRAND_BG;
    drawRoundedRect(ctx, x, y, badgeWidth, badgeHeight, radius);
    ctx.fill();

    ctx.fillStyle = W68_QR_BRAND_TEXT;
    ctx.font = `900 ${fontSize}px Arial, sans-serif`;
    ctx.textAlign = 'center';
    ctx.textBaseline = 'middle';
    ctx.fillText('W68', canvas.width / 2, canvas.height / 2);
    ctx.restore();

    canvas.dataset.w68Stamped = '1';
}

function stampW68OnQrImage(image) {
    if (!image || image.dataset.w68Stamped === '1' || !image.src?.startsWith('data:image/')) return;

    const source = new Image();
    source.onload = () => {
        const canvas = document.createElement('canvas');
        canvas.width = source.naturalWidth || image.naturalWidth || image.width;
        canvas.height = source.naturalHeight || image.naturalHeight || image.height;
        const ctx = canvas.getContext('2d');
        if (!ctx || !canvas.width || !canvas.height) return;

        ctx.drawImage(source, 0, 0, canvas.width, canvas.height);
        stampW68OnQrCanvas(canvas);
        image.src = canvas.toDataURL('image/png');
        image.dataset.w68Stamped = '1';
    };
    source.src = image.src;
}

function stampW68OnQr(container) {
    if (!container) return;

    const canvas = container.querySelector('canvas');
    if (canvas) {
        stampW68OnQrCanvas(canvas);
        return;
    }

    const image = container.querySelector('img');
    if (image) {
        stampW68OnQrImage(image);
    }
}

function qrImageToStampedDataUrl(image) {
    return new Promise((resolve) => {
        if (!image?.src?.startsWith('data:image/')) {
            resolve('');
            return;
        }

        const source = new Image();
        source.onload = () => {
            const canvas = document.createElement('canvas');
            canvas.width = source.naturalWidth || image.naturalWidth || image.width;
            canvas.height = source.naturalHeight || image.naturalHeight || image.height;
            const ctx = canvas.getContext('2d');
            if (!ctx || !canvas.width || !canvas.height) {
                resolve('');
                return;
            }

            ctx.drawImage(source, 0, 0, canvas.width, canvas.height);
            stampW68OnQrCanvas(canvas);
            resolve(canvas.toDataURL('image/png'));
        };
        source.onerror = () => resolve('');
        source.src = image.src;
    });
}

window.addEventListener("DOMContentLoaded", () => {
    // Inject fast animation style to ensure modals are fast
    const style = document.createElement('style');
    style.textContent = `
        @keyframes modalFadeIn {
            from { opacity: 0; transform: scale(0.95) translateY(10px); }
            to { opacity: 1; transform: scale(1) translateY(0); }
        }
        .modal-animate-in { animation: modalFadeIn 0.25s cubic-bezier(0.16, 1, 0.3, 1) forwards !important; }
    `;
    document.head.appendChild(style);
    
    if (typeof lucide !== 'undefined') {
        lucide.createIcons();
    }
    fetchCustomers();
});

async function fetchCustomers(page) {
    if (page !== undefined) currentPage = page;
    try {
        const params = new URLSearchParams();
        params.set('page', currentPage);
        params.set('perPage', perPage);
        for (const [col, val] of Object.entries(searchValues)) {
            if (val) params.set('search[' + col + ']', val);
        }
        if (generalSearch) params.set('search[general]', generalSearch);
        if (activeWssFilter) {
            params.set('wss_status', activeWssFilter);
            params.set('search[wss_status]', activeWssFilter);
        }
        if (wssSortDir) {
            params.set('sort_by', 'wss');
            params.set('sort_dir', wssSortDir);
        }

        const response = await fetch(CUSTOMER_ENDPOINTS.data + '?' + params.toString(), {
            headers: {
                'Accept': 'application/json'
            }
        });
        const result = await response.json();
        customers = result.customers || [];
        pagination = result.pagination || null;
        renderView();
        renderPagination();
        updateStats(result.stats);
        updateWssCardUI();
    } catch (error) {
        console.error('Error fetching customers:', error);
        customers = [];
        pagination = null;
        renderView();
        renderPagination();
        updateStats();
        updateWssCardUI();
    }
}

function initializeCustomers() {
    return fetchCustomers();
}

// Wizard Logic
window.wizardMove = function(delta) {
    const nextStep = currentWizardStep + delta;
    if (nextStep < 1 || nextStep > 3) return;

    // Validation for Step 1
    if (delta > 0 && currentWizardStep === 1) {
        if (!document.getElementById('wizard-name').value) {
            alert('Please enter a customer name.');
            return;
        }
    }

    if (nextStep === 3) {
        populateReview();
    }

    // Hide all steps
    document.getElementById(`wizard-step-${currentWizardStep}`).classList.add('hidden');
    document.getElementById(`wizard-step-${nextStep}`).classList.remove('hidden');

    // Update Progress UI
    updateWizardUI(nextStep);
    currentWizardStep = nextStep;
}

function updateWizardUI(step) {
    const title = document.getElementById('wizard-step-title');
    const bar = document.getElementById('wizard-progress-bar');
    const prevBtn = document.getElementById('wizard-prev-btn');
    const nextText = document.getElementById('next-btn-text');
    const nextIcon = document.getElementById('next-btn-icon');

    // Update Step Dots
    for (let i = 1; i <= 3; i++) {
        const dot = document.getElementById(`step-dot-${i}`);
        const span = dot.nextElementSibling;
        if (dot && span) {
            if (i <= step) {
                dot.classList.add('bg-maroon', 'text-white');
                dot.classList.remove('bg-slate-100', 'text-slate-400');
                span.classList.add('text-maroon');
                span.classList.remove('text-slate-400');
            } else {
                dot.classList.remove('bg-maroon', 'text-white');
                dot.classList.add('bg-slate-100', 'text-slate-400');
                span.classList.remove('text-maroon');
                span.classList.add('text-slate-400');
            }
        }
    }

    // Update Bar
    if (bar) bar.style.width = step === 1 ? '0%' : step === 2 ? '50%' : '100%';

    // Update Title & Buttons
    if (step === 1) {
        if (title) title.textContent = 'Step 1: Customer Information';
        if (prevBtn) prevBtn.classList.add('invisible');
        if (nextText) nextText.textContent = 'Next Step';
        if (nextIcon) nextIcon.setAttribute('data-lucide', 'chevron-right');
    } else if (step === 2) {
        if (title) title.textContent = 'Step 2: Bank Information';
        if (prevBtn) prevBtn.classList.remove('invisible');
        if (nextText) nextText.textContent = 'Review Details';
        if (nextIcon) nextIcon.setAttribute('data-lucide', 'chevron-right');
    } else {
        if (title) title.textContent = 'Step 3: Review & Confirm';
        if (prevBtn) prevBtn.classList.remove('invisible');
        if (nextText) nextText.textContent = customerFormMode === 'edit' ? 'Save Changes' : 'Finalize Registration';
        if (nextIcon) nextIcon.setAttribute('data-lucide', 'check');
    }

    if (typeof lucide !== 'undefined') lucide.createIcons();
}

function populateReview() {
    const fields = {
        name: ['wizard-name', 'review-name'],
        type: ['wizard-type', 'review-type'],
        contactNo: ['wizard-contactNo', 'review-contact'],
        contactPerson: ['wizard-contactPerson', 'review-person'],
        address: ['wizard-address', 'review-address'],
        bankName: ['wizard-bankName', 'review-bankName'],
        bankAccNo: ['wizard-bankAccNo', 'review-bankAcc'],
        bankCode: ['wizard-bankCode', 'review-bankCode'],
        bankPerson: ['wizard-bankPerson', 'review-bankPerson'],
        terms: ['wizard-terms', 'review-terms']
    };

    Object.values(fields).forEach(([inputId, reviewId]) => {
        const input = document.getElementById(inputId);
        const review = document.getElementById(reviewId);
        if (input && review) review.textContent = input.value || '---';
    });
}

window.handleWizardSubmit = function(event) {
    event.preventDefault();
    window.handleWizardNext();
}

window.handleWizardNext = function() {
    if (currentWizardStep < 3) {
        wizardMove(1);
    } else {
        submitCustomerForm();
    }
}

async function submitCustomerForm() {
    const isEdit = customerFormMode === 'edit';
    const title = isEdit ? 'Edit Customer' : 'Add Customer';
    const message = isEdit
        ? 'Are you sure you want to save this customer information?'
        : 'Are you sure you want to register this customer?';

    showConfirmModal(title, message, async () => {
        const form = document.getElementById('add-customer-form');
        const formData = new FormData(form);
        const endpoint = isEdit ? CUSTOMER_ENDPOINTS.update(editingCustomerId) : CUSTOMER_ENDPOINTS.create;

        if (isEdit && !editingCustomerId) {
            alert('No customer selected for editing.');
            return;
        }

        try {
            const response = await fetch(endpoint, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': getCsrfToken()
                },
                body: JSON.stringify(Object.fromEntries(formData.entries()))
            });
            const result = await response.json();

            if (!result.success) {
                throw new Error(result.message || (isEdit ? 'Failed to update customer' : 'Failed to register customer'));
            }

            await fetchCustomers();
            toggleModal('add-customer-modal', false);
            resetCustomerFormState();
            showSuccessModal(isEdit ? 'Updated!' : 'Registered!', isEdit ? 'Customer details have been saved.' : 'Customer has been added to the database.');
        } catch (error) {
            console.error(isEdit ? 'Error updating customer:' : 'Error registering customer:', error);
            alert(error.message || (isEdit ? 'Failed to update customer' : 'Failed to register customer'));
        }
    });
}

function resetWizard(resetForm = true) {
    currentWizardStep = 1;
    const form = document.getElementById('add-customer-form');
    if (form && resetForm) form.reset();
    for (let i = 1; i <= 3; i++) {
        const stepDiv = document.getElementById(`wizard-step-${i}`);
        if (stepDiv) stepDiv.classList.toggle('hidden', i !== 1);
    }
    updateWizardUI(1);
}

function resetCustomerFormState() {
    customerFormMode = 'create';
    editingCustomerId = null;
    setCustomerModalMode();
    resetWizard(true);
}

function setCustomerModalMode() {
    const modalTitle = document.getElementById('customer-modal-title');
    if (modalTitle) {
        modalTitle.textContent = customerFormMode === 'edit' ? 'Edit Customer' : 'Register New Customer';
    }
    updateWizardUI(currentWizardStep);
}

window.openAddCustomerModal = function() {
    customerFormMode = 'create';
    editingCustomerId = null;
    setCustomerModalMode();
    resetWizard(true);
    toggleModal('add-customer-modal', true);
}

// Global Modals
window.showConfirmModal = function(title, message, callback) {
    document.getElementById('confirm-title').textContent = title;
    document.getElementById('confirm-message').textContent = message;
    const actionBtn = document.getElementById('confirm-action-btn');
    actionBtn.onclick = async () => {
        actionBtn.disabled = true;
        try {
            await callback();
            closeConfirmModal();
        } finally {
            actionBtn.disabled = false;
        }
    };
    toggleModal('confirm-modal', true);
}

window.closeConfirmModal = function() {
    toggleModal('confirm-modal', false);
}

window.showSuccessModal = function(title, message) {
    document.getElementById('success-title').textContent = title;
    document.getElementById('success-message').textContent = message;
    toggleModal('success-modal', true);
}

window.openDeleteModal = function(id) {
    showConfirmModal(
        'Delete Customer',
        'Delete this customer and its linked Pricelist login account? Historical sales and payment records will be kept.',
        async () => {
        try {
            const response = await fetch(CUSTOMER_ENDPOINTS.delete(id), {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': getCsrfToken()
                }
            });
            const result = await response.json();
            if (!result.success) {
                throw new Error(result.message || 'Failed to delete customer');
            }

            await fetchCustomers();
            showSuccessModal('Deleted', result.message || 'Customer and linked Pricelist account were removed.');
        } catch (error) {
            console.error('Error deleting customer:', error);
            alert(error.message || 'Failed to delete customer');
        }
    });
}

window.openEditModal = function(id) {
    const customer = customers.find(c => Number(c.id) === Number(id));
    if (!customer) return;

    const bank = customer.bank || {};
    customerFormMode = 'edit';
    editingCustomerId = customer.id;
    resetWizard(true);
    setCustomerModalMode();

    setInputValue('wizard-name', customer.name);
    setInputValue('wizard-type', customer.type || 'Regular');
    setInputValue('wizard-contactNo', customer.contactNo);
    setInputValue('wizard-contactPerson', customer.contactPerson);
    setInputValue('wizard-address', customer.address);
    setInputValue('wizard-tin', customer.tin);
    setInputValue('wizard-remarks', customer.pricingRemarks);
    setInputValue('wizard-terms', customer.terms);
    setInputValue('wizard-bankCode', bank.code);
    setInputValue('wizard-bankAccNo', bank.accNo);
    setInputValue('wizard-bankName', bank.name);
    setInputValue('wizard-bankContact', bank.contactNo);
    setInputValue('wizard-bankPerson', bank.contactPerson);
    setInputValue('wizard-bankAddress', bank.address);

    toggleModal('add-customer-modal', true);
}

function updateStats(stats = null) {
    const totalEl = document.getElementById('stat-total-customers');
    const authNoAcctEl = document.getElementById('stat-total-auth-no-account') || document.getElementById('stat-total-regular');
    const wssEl = document.getElementById('stat-total-wss') || document.getElementById('stat-total-b2b');
    const nonWssEl = document.getElementById('stat-total-non-wss') || document.getElementById('stat-total-casual');

    if (totalEl) totalEl.textContent = stats ? stats.total : customers.length;
    if (authNoAcctEl) authNoAcctEl.textContent = stats ? (stats.auth_no_account ?? stats.regular ?? 0) : customers.filter(c => c?.portal?.active && !c?.portalAccount?.registered).length;
    if (wssEl) wssEl.textContent = stats ? (stats.wss ?? stats.b2b ?? 0) : customers.filter(c => c?.portalAccount?.registered).length;
    if (nonWssEl) nonWssEl.textContent = stats ? (stats.non_wss ?? stats.casual ?? 0) : customers.filter(c => !c?.portalAccount?.registered).length;
}

window.filterWssStatus = function(status) {
    if (activeWssFilter === status) {
        activeWssFilter = '';
    } else {
        activeWssFilter = status || '';
    }
    updateWssCardUI();
    currentPage = 1;
    fetchCustomers(1);
};

window.toggleSortWss = function() {
    if (wssSortDir === 'desc') {
        wssSortDir = 'asc';
    } else if (wssSortDir === 'asc') {
        wssSortDir = '';
    } else {
        wssSortDir = 'desc';
    }
    currentPage = 1;
    fetchCustomers(1);
};

function updateWssCardUI() {
    const cardTotal = document.getElementById('stat-card-total');
    const cardAuthNoAcct = document.getElementById('stat-card-auth-no-acct');
    const cardWss = document.getElementById('stat-card-wss');
    const cardNonWss = document.getElementById('stat-card-non-wss');
    const badgeAuthNoAcct = document.getElementById('badge-auth-no-acct-active');
    const badgeWss = document.getElementById('badge-wss-active');
    const badgeNonWss = document.getElementById('badge-non-wss-active');
    const filterIndicator = document.getElementById('wss-filter-indicator');
    const filterIndicatorText = document.getElementById('wss-filter-indicator-text');

    if (cardTotal) {
        if (!activeWssFilter) {
            cardTotal.classList.add('ring-2', 'ring-slate-400', 'bg-slate-50/50');
        } else {
            cardTotal.classList.remove('ring-2', 'ring-slate-400', 'bg-slate-50/50');
        }
    }

    if (cardAuthNoAcct) {
        const isActive = activeWssFilter === 'auth_no_account';
        cardAuthNoAcct.classList.toggle('ring-2', isActive);
        cardAuthNoAcct.classList.toggle('ring-blue-500', isActive);
        cardAuthNoAcct.classList.toggle('border-blue-500', isActive);
        cardAuthNoAcct.classList.toggle('bg-blue-50/40', isActive);
        if (badgeAuthNoAcct) badgeAuthNoAcct.classList.toggle('hidden', !isActive);
    }

    if (cardWss) {
        const isActive = activeWssFilter === 'wss';
        cardWss.classList.toggle('ring-2', isActive);
        cardWss.classList.toggle('ring-emerald-500', isActive);
        cardWss.classList.toggle('border-emerald-500', isActive);
        cardWss.classList.toggle('bg-emerald-50/40', isActive);
        if (badgeWss) badgeWss.classList.toggle('hidden', !isActive);
    }

    if (cardNonWss) {
        const isActive = activeWssFilter === 'non_wss';
        cardNonWss.classList.toggle('ring-2', isActive);
        cardNonWss.classList.toggle('ring-amber-500', isActive);
        cardNonWss.classList.toggle('border-amber-500', isActive);
        cardNonWss.classList.toggle('bg-amber-50/40', isActive);
        if (badgeNonWss) badgeNonWss.classList.toggle('hidden', !isActive);
    }

    if (filterIndicator && filterIndicatorText) {
        if (activeWssFilter === 'auth_no_account') {
            filterIndicator.classList.remove('hidden');
            filterIndicatorText.textContent = 'Filtered: WSS Auth w/o Acct (Has Token, No Account)';
        } else if (activeWssFilter === 'wss') {
            filterIndicator.classList.remove('hidden');
            filterIndicatorText.textContent = 'Filtered: WSS Customer (Special Store Registered)';
        } else if (activeWssFilter === 'non_wss') {
            filterIndicator.classList.remove('hidden');
            filterIndicatorText.textContent = 'Filtered: Non WSS Customer (Not Yet Registered)';
        } else {
            filterIndicator.classList.add('hidden');
            filterIndicatorText.textContent = '';
        }
    }
}

window.toggleView = function(view) {
    currentView = view;
    const tableBtn = document.getElementById('view-table-btn');
    const cardBtn = document.getElementById('view-card-btn');
    
    if (view === 'table') {
        tableBtn.classList.add('bg-maroon', 'text-white');
        tableBtn.classList.remove('bg-white', 'text-slate-600');
        cardBtn.classList.add('bg-white', 'text-slate-600');
        cardBtn.classList.remove('bg-maroon', 'text-white');
        perPage = 50;
    } else {
        cardBtn.classList.add('bg-maroon', 'text-white');
        cardBtn.classList.remove('bg-white', 'text-slate-600');
        tableBtn.classList.add('bg-white', 'text-slate-600');
        tableBtn.classList.remove('bg-maroon', 'text-white');
        perPage = 12;
    }
    currentPage = 1;
    fetchCustomers(1);
}

function renderView() {
    const tableContainer = document.getElementById('customer-table-container');
    const cardContainer = document.getElementById('customer-card-container');
    
    if (currentView === 'table') {
        tableContainer.classList.remove('hidden');
        cardContainer.classList.add('hidden');
        renderTable();
    } else {
        tableContainer.classList.add('hidden');
        cardContainer.classList.remove('hidden');
        renderCards();
    }
    if (typeof lucide !== 'undefined') lucide.createIcons();
}

function formatQrRemainingFromDate(value) {
    if (!value) return 'N/A';
    const expiresAt = new Date(value);
    if (Number.isNaN(expiresAt.getTime())) return 'N/A';

    const seconds = Math.max(0, Math.floor((expiresAt.getTime() - Date.now()) / 1000));
    if (seconds <= 0) return 'Expired';
    if (seconds < 60) return '< 1 min';

    const days = Math.floor(seconds / 86400);
    const hours = Math.floor((seconds % 86400) / 3600);
    const minutes = Math.floor((seconds % 3600) / 60);

    if (days > 0) return `${days} day${days === 1 ? '' : 's'}${hours > 0 ? ` ${hours} hr` : ''}`;
    if (hours > 0) return `${hours} hr${minutes > 0 ? ` ${minutes} min` : ''}`;
    return `${minutes} min`;
}

function portalSummaryFromAuthorization(authorization) {
    if (!authorization) {
        return {
            active: false,
            expired: false,
            url: null,
            validation_label: 'No QR',
            remaining_label: 'N/A',
            expires_at: null
        };
    }

    const active = Boolean(authorization.active && authorization.url);
    return {
        active,
        expired: Boolean(authorization.expired || (!active && authorization.expires_at)),
        url: active ? authorization.url : null,
        validation_label: active ? 'Active' : (authorization.expired ? 'Expired' : 'No QR'),
        remaining_label: active ? formatQrRemainingFromDate(authorization.expires_at) : (authorization.expired ? 'Expired' : 'N/A'),
        expires_at: authorization.expires_at || null
    };
}

function syncCurrentCustomerPortalSummary(authorization) {
    const id = Number(currentPortalCustomerId || 0);
    if (!id) return;

    const index = customers.findIndex(c => Number(c.id) === id);
    if (index === -1) return;

    customers[index] = {
        ...customers[index],
        portal: portalSummaryFromAuthorization(authorization)
    };

    renderView();
}

function renderQrValidationBadge(portal = {}) {
    const label = safeString(portal.validation_label || (portal.active ? 'Active' : 'No QR'));
    const key = label.toLowerCase();
    const classes = key.includes('active')
        ? 'bg-emerald-50 text-emerald-700 border-emerald-200'
        : (key.includes('expired') || key.includes('invalid')
            ? 'bg-red-50 text-red-700 border-red-200'
            : 'bg-slate-50 text-slate-500 border-slate-200');

    return `<span class="inline-flex items-center rounded-full border px-2.5 py-1 text-[9px] font-black uppercase tracking-widest ${classes}">${escapeHtml(label)}</span>`;
}

function renderQrRemainingLabel(portal = {}) {
    const label = safeString(portal.remaining_label || 'N/A');
    const isActive = Boolean(portal.active);
    return `<span class="text-xs font-bold ${isActive ? 'text-slate-700' : 'text-slate-400'}">${escapeHtml(label)}</span>`;
}

function renderCustomerQrPicture(portal = {}) {
    if (portal.active && portal.url) {
        return `
            <div class="inline-flex h-[62px] w-[62px] items-center justify-center rounded-xl border border-slate-200 bg-white p-1 shadow-sm"
                 data-customer-qr
                 data-qr-url="${escapeHtml(portal.url)}"
                 title="Customer QR code"></div>
        `;
    }

    const label = portal.expired ? 'Expired' : 'No QR';
    return `
        <div class="inline-flex h-[62px] w-[62px] flex-col items-center justify-center rounded-xl border border-dashed border-slate-200 bg-slate-50 text-slate-300" title="${escapeHtml(label)}">
            <i data-lucide="qr-code" class="h-5 w-5"></i>
            <span class="mt-1 text-[8px] font-black uppercase tracking-tight">${escapeHtml(label)}</span>
        </div>
    `;
}

function renderPortalAccountTableCell(c) {
    const account = c?.portalAccount || {};
    if (!account.registered) {
        return "<div class='min-w-[150px]'><span class='inline-flex rounded-full border border-slate-200 bg-slate-50 px-2 py-0.5 text-[8px] font-black uppercase tracking-widest text-slate-400'>Not Registered</span></div>";
    }

    const username = safeString(account.username).trim() || ('Login #' + safeString(account.login_id));
    const email = safeString(account.email).trim() || 'No email';

    return "<div class='min-w-[180px]'>" +
        "<div class='flex items-center gap-2'>" +
            "<span class='inline-flex rounded-full border border-emerald-200 bg-emerald-50 px-2 py-0.5 text-[8px] font-black uppercase tracking-widest text-emerald-700'>Registered</span>" +
            "<span class='font-bold text-slate-700'>" + escapeHtml(username) + "</span>" +
        "</div>" +
        "<div class='mt-1 text-[10px] font-semibold text-slate-400'>" + escapeHtml(email) + "</div>" +
    "</div>";
}

// W68_CUSTOMER_MASTER_PRICELIST_ACCOUNT_VISIBILITY_20261020
function renderPortalAccountCard(c) {
    const account = c?.portalAccount || {};
    if (!account.registered) return '';

    const username = safeString(account.username).trim() || ('Login #' + safeString(account.login_id));
    const email = safeString(account.email).trim() || 'No email';

    return "<div class='rounded-lg border border-emerald-100 bg-emerald-50/50 p-2'>" +
        "<div class='flex items-center gap-2 text-emerald-700'><i data-lucide='user-check' class='w-3 h-3'></i><span class='font-black'>" + escapeHtml(username) + "</span></div>" +
        "<div class='mt-1 truncate pl-5 text-[10px] text-slate-500'>" + escapeHtml(email) + "</div>" +
    "</div>";
}
function renderCustomerTableQrCodes() {
    document.querySelectorAll('[data-customer-qr]').forEach((target) => {
        const url = target.getAttribute('data-qr-url') || '';
        target.innerHTML = '';

        if (!url || typeof QRCode === 'undefined') {
            target.innerHTML = '<i data-lucide="qr-code" class="h-5 w-5 text-slate-300"></i>';
            return;
        }

        try {
            new QRCode(target, {
                text: url,
                width: 54,
                height: 54,
                correctLevel: QRCode.CorrectLevel.H
            });
            target.querySelectorAll('canvas, img').forEach((node) => {
                node.style.width = '54px';
                node.style.height = '54px';
                node.style.display = 'block';
            });
            stampW68OnQr(target);
        } catch (error) {
            console.error('Unable to render customer table QR:', error);
            target.innerHTML = '<i data-lucide="qr-code" class="h-5 w-5 text-red-300"></i>';
        }
    });
}

function renderTable() {
    const tbody = document.getElementById('customer-tbody');
    const data = customers;

    if (!data.length) {
        tbody.innerHTML = `
            <tr>
                <td colspan="9" class="py-16 text-center text-slate-400 italic">
                    <div class="flex flex-col items-center">
                        <i data-lucide="search-x" class="w-10 h-10 mb-2 opacity-20"></i>
                        No customers found
                    </div>
                </td>
            </tr>
        `;
        return;
    }
    
    tbody.innerHTML = data.map(c => {
        const id = Number(c.id);
        const portal = c.portal || {};
        return `
        <tr onclick="openViewModal(${id})" class="hover:bg-slate-50 transition-colors border-b border-slate-100 cursor-pointer">
            <td class="py-3 px-6 align-middle">${renderCustomerQrPicture(portal)}</td>
            <td class="py-4 px-4 font-semibold text-slate-700">${displayValue(c.name)}</td>
            <td class="py-4 px-4">${renderPortalAccountTableCell(c)}</td>
            <td class="py-4 px-4">${renderQrValidationBadge(portal)}</td>
            <td class="py-4 px-4 whitespace-nowrap">${renderQrRemainingLabel(portal)}</td>
            <td class="py-4 px-4 text-slate-600">${displayValue(c.contactNo)}</td>
            <td class="py-4 px-4 text-slate-600">${displayValue(c.contactPerson)}</td>
            <td class="py-4 px-4 text-slate-600 max-w-[200px] truncate">${displayValue(c.address)}</td>
            <td class="py-4 px-4 text-center" onclick="event.stopPropagation()">
                <div class="flex items-center justify-center space-x-2">
                    <button type="button" onclick="event.stopPropagation(); openViewModal(${id})" class="p-2 hover:bg-slate-100 text-slate-600 rounded-lg transition-colors" title="View"><i data-lucide="eye" class="w-4 h-4"></i></button>
                    <button type="button" onclick="event.stopPropagation(); openEditModal(${id})" class="p-2 hover:bg-blue-50 text-blue-600 rounded-lg transition-colors" title="Edit"><i data-lucide="edit-3" class="w-4 h-4"></i></button>
                    <button type="button" onclick="event.stopPropagation(); openDeleteModal(${id})" class="p-2 hover:bg-red-50 text-red-600 rounded-lg transition-colors" title="Delete"><i data-lucide="trash-2" class="w-4 h-4"></i></button>
                </div>
            </td>
        </tr>
    `;
    }).join('');

    renderCustomerTableQrCodes();
}

function renderCards() {
    const grid = document.getElementById('customer-card-grid');
    const data = customers;

    if (!data.length) {
        grid.innerHTML = `
            <div class="col-span-full py-16 text-center bg-white rounded-3xl border border-dashed border-slate-200">
                <i data-lucide="search-x" class="w-12 h-12 text-slate-300 mx-auto mb-4"></i>
                <p class="text-slate-400 font-bold uppercase tracking-widest text-xs">No customers found</p>
            </div>
        `;
        return;
    }
    
    grid.innerHTML = data.map(c => {
        const id = Number(c.id);
        return `
        <div onclick="openViewModal(${id})" class="customer-card bg-white rounded-2xl border border-slate-100 shadow-sm p-5 flex flex-col space-y-4 cursor-pointer">
            <div class="flex justify-between items-start">
                <div class="w-12 h-12 rounded-xl bg-maroon-gradient flex items-center justify-center">
                    <i data-lucide="user" class="w-6 h-6 text-gold"></i>
                </div>
                <span class="px-2.5 py-1 rounded-full text-[10px] font-bold uppercase ${getTypeClass(c.type)}">
                    ${displayValue(c.type)}
                </span>
            </div>
            <div>
                <h4 class="font-extrabold text-slate-800 truncate">${displayValue(c.name)}</h4>
                <p class="text-xs text-slate-400 font-bold">${displayValue(c.contactPerson)}</p>
            </div>
            ${renderPortalAccountCard(c)}
            <div class="space-y-2 text-xs text-slate-600 pt-2 border-t border-slate-50">
                <div class="flex items-center gap-2"><i data-lucide="phone" class="w-3 h-3"></i> ${displayValue(c.contactNo)}</div>
                <div class="flex items-center gap-2 truncate"><i data-lucide="map-pin" class="w-3 h-3"></i> ${displayValue(c.address)}</div>
            </div>
            <div class="flex gap-2 pt-2">
                <button type="button" onclick="event.stopPropagation(); openViewModal(${id})" class="flex-1 py-2 bg-slate-50 hover:bg-slate-100 text-slate-600 rounded-xl text-[10px] font-bold transition-all">VIEW</button>
                <button type="button" onclick="event.stopPropagation(); openEditModal(${id})" class="flex-1 py-2 bg-blue-50 hover:bg-blue-100 text-blue-600 rounded-xl text-[10px] font-bold transition-all">EDIT</button>
                <button type="button" onclick="event.stopPropagation(); openDeleteModal(${id})" class="flex-1 py-2 bg-red-50 hover:bg-red-100 text-red-600 rounded-xl text-[10px] font-bold transition-all">DELETE</button>
            </div>
        </div>
    `;
    }).join('');
}

function getTypeClass(type) {
    if (type === 'Regular') return 'tag-regular';
    if (type === 'B2B Customer') return 'tag-b2b';
    return 'tag-casual';
}

window.toggleModal = function(id, open = true) {
    const modal = document.getElementById(id);
    if (!modal) return;
    if (open) {
        modal.classList.remove('hidden');
        // Apply animation to inner modal element
        const innerModal = modal.querySelector('.modal-animate-in');
        if (innerModal) {
            innerModal.style.animation = 'modalFadeIn 0.25s cubic-bezier(0.16, 1, 0.3, 1) forwards';
        }
        // Force animation by triggering reflow
        void modal.offsetWidth;
    } else {
        modal.classList.add('hidden');
    }
}

window.openViewModal = async function(id) {
    const c = customers.find(x => Number(x.id) === Number(id));
    if (!c) return;
    const bank = c.bank || {};
    currentCustomerHistoryId = Number(id);
    currentPortalCustomerId = Number(id);
    resetCustomerHistoryDateRange();
    currentPortalAuthorization = null;
    currentPortalLoadId = null;
    resetPortalAccessUi();

    // Populate Side Info
    document.getElementById('view-cust-name').textContent = safeString(c.name) || 'N/A';
    document.getElementById('view-cust-contact').textContent = safeString(c.contactNo) || 'N/A';
    document.getElementById('view-cust-person').textContent = safeString(c.contactPerson) || 'N/A';
    document.getElementById('view-cust-address').textContent = safeString(c.address) || 'N/A';
    document.getElementById('view-cust-tin').textContent = safeString(c.tin) || 'N/A';
    document.getElementById('view-cust-remarks').textContent = safeString(c.pricingRemarks) || 'N/A';
    document.getElementById('view-cust-terms').textContent = safeString(c.terms) || 'N/A';
    document.getElementById('view-cust-type').textContent = safeString(c.type) || 'N/A';

    // Bank Info
    document.getElementById('view-bank-code').textContent = safeString(bank.code) || 'N/A';
    document.getElementById('view-bank-acc').textContent = safeString(bank.accNo) || 'N/A';
    document.getElementById('view-bank-name').textContent = safeString(bank.name) || 'N/A';
    document.getElementById('view-bank-contact').textContent = safeString(bank.contactNo) || 'N/A';
    document.getElementById('view-bank-person').textContent = safeString(bank.contactPerson) || 'N/A';
    document.getElementById('view-bank-address').textContent = safeString(bank.address) || 'N/A';

    switchDetailTab('info');
    switchViewTab('purchase');

    const notesTextarea = document.getElementById('customer-notes-textarea');
    if (notesTextarea) {
        notesTextarea.value = '';
        notesTextarea.dataset.loadedFor = '';
        currentCustomerNotesOriginal = '';
        setCustomerNotesStatus('Open Notes tab to load', 'idle');
    }
    currentDiscountSubtab = 'product';
    productDiscounts = [];
    availableProductDiscountProducts = [];
    currentProductDiscountLoadId = null;
    productDiscountSaveTimers = {};

    descriptionDiscounts = [];
    availableDescriptionDiscountDescriptions = [];
    currentDescriptionDiscountLoadId = null;
    descriptionDiscountSaveTimers = {};

    brandDiscounts = [];
    availableBrandDiscountBrands = [];
    currentBrandDiscountLoadId = null;
    brandDiscountSaveTimers = {};

    setDiscountStatus('Open Discount tab to load', 'idle');
    renderProductDiscounts();
    renderDescriptionDiscounts();
    renderBrandDiscounts();
    switchDiscountSubtab('product');

    window._purchaseHistoryData = [];
    ledgerData = [];
    const purchaseBody = document.getElementById('purchase-history-tbody');
    if (purchaseBody) purchaseBody.innerHTML = '<tr><td colspan="12" class="py-8 text-center text-slate-300 italic">Loading Sales Order purchase history...</td></tr>';
    const ledgerBody = document.getElementById('ledger-tbody');
    if (ledgerBody) ledgerBody.innerHTML = '<tr><td colspan="7" class="py-8 text-center text-slate-300 italic">Loading customer payment history...</td></tr>';

    // Open immediately; the two real database histories load in parallel.
    toggleModal('view-customer-modal', true);

    const purchasePromise = fetch(CUSTOMER_ENDPOINTS.purchaseHistory(id), { headers: { 'Accept': 'application/json' } })
        .then(async res => {
            const body = await res.json();
            if (!res.ok || !body.success) throw new Error(body.message || 'Unable to load purchase history.');
            return body.purchases || [];
        });
    const ledgerPromise = fetch(CUSTOMER_ENDPOINTS.paymentHistory(id), { headers: { 'Accept': 'application/json' } })
        .then(async res => {
            const body = await res.json();
            if (!res.ok || !body.success) throw new Error(body.message || 'Unable to load payment history.');
            return body.ledger || [];
        });

    const [purchaseResult, ledgerResult] = await Promise.allSettled([purchasePromise, ledgerPromise]);

    if (purchaseResult.status === 'fulfilled') {
        window._purchaseHistoryData = purchaseResult.value;
    } else {
        console.error('Error fetching purchase history:', purchaseResult.reason);
        window._purchaseHistoryData = [];
    }

    if (ledgerResult.status === 'fulfilled') {
        ledgerData = ledgerResult.value;
    } else {
        console.error('Error fetching customer payment history:', ledgerResult.reason);
        ledgerData = [];
    }

    renderPurchaseHistory();
    renderLedger();
}

window.switchDetailTab = function(tab) {
    currentActiveDetailTab = tab;
    const infoTab = document.getElementById('detail-tab-info');
    const portalTab = document.getElementById('detail-tab-portal');
    const infoContent = document.getElementById('detail-content-info');
    const portalContent = document.getElementById('detail-content-portal');

    if (tab === 'info') {
        infoTab?.classList.add('bg-maroon', 'text-white');
        portalTab?.classList.remove('bg-maroon', 'text-white');
        infoContent?.classList.remove('hidden');
        portalContent?.classList.add('hidden');
        return;
    }

    portalTab?.classList.add('bg-maroon', 'text-white');
    infoTab?.classList.remove('bg-maroon', 'text-white');
    portalContent?.classList.remove('hidden');
    infoContent?.classList.add('hidden');

    if (currentPortalCustomerId && currentPortalLoadId !== Number(currentPortalCustomerId)) {
        loadPortalAccess(currentPortalCustomerId);
    }
}

function resetPortalAccessUi() {
    ['portal-access-loading', 'portal-access-empty', 'portal-access-active', 'portal-access-error']
        .forEach(id => document.getElementById(id)?.classList.add('hidden'));

    const error = document.getElementById('portal-access-error');
    if (error) error.textContent = '';

    const qr = document.getElementById('portal-qr-code');
    if (qr) qr.innerHTML = '';

    const url = document.getElementById('portal-access-url');
    if (url) url.value = '';

    document.getElementById('portal-linked-account')?.classList.add('hidden');
    document.getElementById('portal-delete-expired-btn')?.classList.add('hidden');
}

function setPortalLoading() {
    resetPortalAccessUi();
    document.getElementById('portal-access-loading')?.classList.remove('hidden');
}

function showPortalError(message) {
    resetPortalAccessUi();
    const error = document.getElementById('portal-access-error');
    if (error) {
        error.textContent = message || 'Unable to load portal authorization.';
        error.classList.remove('hidden');
    }
}

function formatPortalDate(value) {
    if (!value) return 'N/A';
    const date = new Date(value);
    if (Number.isNaN(date.getTime())) return safeString(value);
    return date.toLocaleString(undefined, {
        year: 'numeric',
        month: 'short',
        day: '2-digit',
        hour: 'numeric',
        minute: '2-digit'
    });
}

/* W68_CUSTOMER_PORTAL_VIEW_PASSWORD_20261007 */
let currentPortalLinkedPasswordRaw = '';
let currentPortalLinkedPasswordShowing = false;

function renderPortalLinkedAccount(account) {
    const box = document.getElementById('portal-linked-account');
    if (!box) return;

    if (!account) {
        box.classList.add('hidden');
        currentPortalLinkedPasswordRaw = '';
        currentPortalLinkedPasswordShowing = false;
        return;
    }

    document.getElementById('portal-linked-username').textContent =
        safeString(account.username) || `Login #${safeString(account.login_id)}`;
    document.getElementById('portal-linked-email').textContent =
        safeString(account.email) || 'No email';

    currentPortalLinkedPasswordRaw = String(account.password ?? '');
    currentPortalLinkedPasswordShowing = false;

    const passVal = document.getElementById('portal-linked-password-val');
    const toggleBtn = document.getElementById('portal-linked-pwd-toggle');
    const typeBadge = document.getElementById('portal-linked-pwd-badge');
    const hint = document.getElementById('portal-linked-pwd-hint');

    const isHashed = Boolean(account.is_hashed) || (
        currentPortalLinkedPasswordRaw.startsWith('$2y$') ||
        currentPortalLinkedPasswordRaw.startsWith('$2a$') ||
        currentPortalLinkedPasswordRaw.startsWith('$2b$') ||
        currentPortalLinkedPasswordRaw.startsWith('$argon2') ||
        (currentPortalLinkedPasswordRaw.startsWith('$') && currentPortalLinkedPasswordRaw.length >= 30)
    );

    if (typeBadge) {
        if (!currentPortalLinkedPasswordRaw) {
            typeBadge.textContent = 'None';
            typeBadge.className = 'text-[8px] font-bold uppercase tracking-widest text-slate-400';
        } else if (isHashed) {
            typeBadge.textContent = 'Hashed Account';
            typeBadge.className = 'rounded-full border border-amber-200 bg-amber-50 px-2 py-0.5 text-[8px] font-black uppercase tracking-widest text-amber-700';
        } else {
            typeBadge.textContent = 'Plain Text';
            typeBadge.className = 'rounded-full border border-blue-200 bg-blue-50 px-2 py-0.5 text-[8px] font-black uppercase tracking-widest text-blue-700';
        }
    }

    if (hint) {
        if (isHashed) {
            hint.textContent = 'This account was registered with password hashing in the database.';
            hint.classList.remove('hidden');
        } else {
            hint.textContent = '';
            hint.classList.add('hidden');
        }
    }

    if (passVal) {
        passVal.textContent = currentPortalLinkedPasswordRaw ? '••••••••' : 'No password set';
    }
    if (toggleBtn) {
        toggleBtn.textContent = 'Show';
        toggleBtn.disabled = !currentPortalLinkedPasswordRaw;
    }

    box.classList.remove('hidden');
    if (typeof lucide !== 'undefined') lucide.createIcons();
}

window.togglePortalLinkedPasswordDisplay = function() {
    const passVal = document.getElementById('portal-linked-password-val');
    const toggleBtn = document.getElementById('portal-linked-pwd-toggle');
    if (!passVal || !currentPortalLinkedPasswordRaw) return;

    currentPortalLinkedPasswordShowing = !currentPortalLinkedPasswordShowing;
    passVal.textContent = currentPortalLinkedPasswordShowing
        ? currentPortalLinkedPasswordRaw
        : '••••••••';
    if (toggleBtn) {
        toggleBtn.textContent = currentPortalLinkedPasswordShowing ? 'Hide' : 'Show';
    }
};

window.copyPortalLinkedPasswordText = async function() {
    if (!currentPortalLinkedPasswordRaw) {
        alert('No password available to copy.');
        return;
    }
    try {
        await navigator.clipboard.writeText(currentPortalLinkedPasswordRaw);
        if (typeof showSuccessModal === 'function') {
            showSuccessModal('Copied!', 'Customer password copied to clipboard.');
        } else {
            alert('Customer password copied to clipboard.');
        }
    } catch (_) {
        const passVal = document.getElementById('portal-linked-password-val');
        if (passVal) {
            const range = document.createRange();
            range.selectNodeContents(passVal);
            const sel = window.getSelection();
            sel.removeAllRanges();
            sel.addRange(range);
        }
        alert('Password selected. Press Ctrl+C to copy.');
    }
};

/* W68_CUSTOMER_PORTAL_VIEW_PASSWORD_20261007 */
window.deletePortalLinkedAccount = function() {
    const customerId = Number(currentPortalCustomerId || 0);
    if (!customerId) return;

    const runDelete = async () => {
        const button = document.getElementById('portal-linked-account-delete');
        if (button) button.disabled = true;

        try {
            const response = await fetch(CUSTOMER_ENDPOINTS.portalDelete(customerId), {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': getCsrfToken()
                },
                body: JSON.stringify({ target: 'account' })
            });
            const body = await readPortalJson(response);

            if (typeof showSuccessModal === 'function') {
                showSuccessModal('Portal Account Deleted', body.message || 'The registered portal account was deleted.');
            } else {
                alert(body.message || 'The registered portal account was deleted.');
            }

            currentPortalLoadId = null;
            await loadPortalAccess(customerId);
        } catch (error) {
            alert(error.message || 'Unable to delete the portal account.');
            if (button) button.disabled = false;
        }
    };

    if (typeof showConfirmModal === 'function') {
        showConfirmModal(
            'Delete Portal Account?',
            'Delete this customer\'s registered Pricelist login? This will NOT delete the Customer Master record or the authorization/QR code. The customer may register a new account afterward.',
            runDelete
        );
    } else if (window.confirm('Delete this registered Pricelist account? Customer Master and QR authorization will be kept.')) {
        runDelete();
    }
};

function renderPortalQr(url) {
    const qr = document.getElementById('portal-qr-code');
    if (!qr) return;
    qr.innerHTML = '';

    if (!url) return;

    if (typeof QRCode === 'undefined') {
        qr.innerHTML = '<p class="text-center text-[9px] font-semibold text-red-500">QR library could not load. The authorization link can still be copied.</p>';
        return;
    }

    try {
        new QRCode(qr, {
            text: url,
            width: 180,
            height: 180,
            correctLevel: QRCode.CorrectLevel.H
        });
        stampW68OnQr(qr);
    } catch (error) {
        console.error('Unable to render portal QR:', error);
        qr.innerHTML = '<p class="text-center text-[9px] font-semibold text-red-500">Unable to render QR code.</p>';
    }
}

function renderPortalAccess(payload) {
    resetPortalAccessUi();

    const authorization = payload?.authorization || null;
    currentPortalAuthorization = authorization;
    syncCurrentCustomerPortalSummary(authorization);

    if (!authorization || !authorization.active || !authorization.url) {
        const empty = document.getElementById('portal-access-empty');
        const title = document.getElementById('portal-access-empty-title');
        const message = document.getElementById('portal-access-empty-message');
        const deleteExpired = document.getElementById('portal-delete-expired-btn');

        if (authorization?.expired) {
            if (title) title.textContent = 'Authorization Expired';
            if (message) {
                message.textContent = `Expired ${formatPortalDate(authorization.expires_at)}. Generate a new authorization or delete this expired record.`;
            }
            deleteExpired?.classList.remove('hidden');
        } else {
            if (title) title.textContent = 'No Active Authorization';
            if (message) message.textContent = 'Generate a customer-specific link and QR code.';
        }

        empty?.classList.remove('hidden');
        return;
    }

    const active = document.getElementById('portal-access-active');
    const url = document.getElementById('portal-access-url');
    const validity = document.getElementById('portal-validity-label');
    const expiry = document.getElementById('portal-expiry-label');

    if (url) url.value = authorization.url;
    if (validity) {
        const amount = Number(authorization.validity_value || 0);
        const unit = safeString(authorization.validity_unit);
        validity.textContent = `${amount} ${unit}`;
    }
    if (expiry) expiry.textContent = `Expires: ${formatPortalDate(authorization.expires_at)}`;

    renderPortalQr(authorization.url);
    renderPortalLinkedAccount(payload?.linked_account || null);
    active?.classList.remove('hidden');

    if (typeof lucide !== 'undefined') lucide.createIcons();
}

async function readPortalJson(response) {
    let body = {};
    try {
        body = await response.json();
    } catch (_) {
        body = {};
    }
    if (!response.ok || body.success === false) {
        throw new Error(body.message || `Request failed (${response.status})`);
    }
    return body;
}

async function loadPortalAccess(customerId) {
    if (!customerId) return;
    currentPortalLoadId = Number(customerId);
    setPortalLoading();

    try {
        const response = await fetch(CUSTOMER_ENDPOINTS.portalStatus(customerId), {
            headers: { 'Accept': 'application/json' }
        });
        const body = await readPortalJson(response);

        if (Number(currentPortalCustomerId) !== Number(customerId)) return;
        renderPortalAccess(body);
    } catch (error) {
        console.error('Portal authorization load failed:', error);
        if (Number(currentPortalCustomerId) === Number(customerId)) {
            showPortalError(error.message || 'Unable to load portal authorization.');
        }
    }
}

window.openPortalValidityModal = function(mode = 'generate') {
    if (!currentPortalCustomerId) return;

    portalValidityMode = mode === 'update' ? 'update' : 'generate';
    const title = document.getElementById('portal-validity-title');
    const submit = document.getElementById('portal-validity-submit');
    const value = document.getElementById('portal-validity-value');
    const unit = document.getElementById('portal-validity-unit');
    const error = document.getElementById('portal-validity-error');

    if (error) {
        error.textContent = '';
        error.classList.add('hidden');
    }

    if (portalValidityMode === 'update' && currentPortalAuthorization) {
        if (value) value.value = currentPortalAuthorization.validity_value || 30;
        if (unit) unit.value = currentPortalAuthorization.validity_unit || 'days';
        if (title) title.textContent = 'Change Authorization Validity';
        if (submit) submit.textContent = 'Save Validity';
    } else {
        if (value) value.value = 30;
        if (unit) unit.value = 'days';
        if (title) title.textContent = 'Generate Portal Authorization';
        if (submit) submit.textContent = 'Generate';
    }

    toggleModal('portal-validity-modal', true);
    if (typeof lucide !== 'undefined') lucide.createIcons();
}

window.closePortalValidityModal = function() {
    toggleModal('portal-validity-modal', false);
}

window.submitPortalValidity = async function() {
    const customerId = Number(currentPortalCustomerId || 0);
    const valueEl = document.getElementById('portal-validity-value');
    const unitEl = document.getElementById('portal-validity-unit');
    const submit = document.getElementById('portal-validity-submit');
    const error = document.getElementById('portal-validity-error');
    const validityValue = Number(valueEl?.value || 0);
    const validityUnit = safeString(unitEl?.value);

    if (!customerId) return;

    if (!Number.isInteger(validityValue) || validityValue < 1) {
        if (error) {
            error.textContent = 'Enter a validity value of at least 1.';
            error.classList.remove('hidden');
        }
        return;
    }

    if (!['minutes', 'hours', 'days'].includes(validityUnit)) {
        if (error) {
            error.textContent = 'Select Minutes, Hours, or Days.';
            error.classList.remove('hidden');
        }
        return;
    }

    if (submit) submit.disabled = true;
    if (error) {
        error.textContent = '';
        error.classList.add('hidden');
    }

    try {
        const endpoint = portalValidityMode === 'update'
            ? CUSTOMER_ENDPOINTS.portalValidity(customerId)
            : CUSTOMER_ENDPOINTS.portalGenerate(customerId);

        const response = await fetch(endpoint, {
            method: 'POST',
            headers: {
                'Accept': 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': getCsrfToken()
            },
            body: JSON.stringify({
                validity_value: validityValue,
                validity_unit: validityUnit
            })
        });
        const body = await readPortalJson(response);

        closePortalValidityModal();
        currentPortalLoadId = customerId;
        renderPortalAccess(body);
        showSuccessModal(
            portalValidityMode === 'update' ? 'Validity Updated' : 'Authorization Generated',
            body.message || 'Portal authorization saved successfully.'
        );
    } catch (err) {
        console.error('Portal authorization save failed:', err);
        if (error) {
            error.textContent = err.message || 'Unable to save portal authorization.';
            error.classList.remove('hidden');
        }
    } finally {
        if (submit) submit.disabled = false;
    }
}

window.copyPortalLink = async function() {
    const url = safeString(currentPortalAuthorization?.url);
    if (!url) return;

    try {
        if (navigator.clipboard?.writeText) {
            await navigator.clipboard.writeText(url);
        } else {
            const textarea = document.getElementById('portal-access-url');
            textarea?.focus();
            textarea?.select();
            document.execCommand('copy');
        }
        showSuccessModal('Link Copied', 'The customer authorization link was copied to the clipboard.');
    } catch (error) {
        console.error('Copy failed:', error);
        alert('Unable to copy automatically. Please select and copy the authorization link manually.');
    }
}

window.downloadPortalQr = async function() {
    const qr = document.getElementById('portal-qr-code');
    if (!qr || !currentPortalAuthorization?.url) return;

    const canvas = qr.querySelector('canvas');
    const image = qr.querySelector('img');
    let dataUrl = '';

    try {
        if (canvas) {
            stampW68OnQrCanvas(canvas);
            dataUrl = canvas.toDataURL('image/png');
        } else if (image?.src?.startsWith('data:image/')) {
            dataUrl = await qrImageToStampedDataUrl(image);
        }
    } catch (error) {
        console.error('QR export failed:', error);
    }

    if (!dataUrl) {
        alert('The QR image is not ready yet. Please wait a moment and try again.');
        return;
    }

    const link = document.createElement('a');
    link.href = dataUrl;
    link.download = `W68-customer-${currentPortalCustomerId}-portal-authorization.png`;
    document.body.appendChild(link);
    link.click();
    link.remove();
}

window.deletePortalAuthorization = function() {
    const customerId = Number(currentPortalCustomerId || 0);
    if (!customerId) return;

    showConfirmModal(
        'Delete Authorization?',
        'Are you sure you want to delete this customer authorization link and QR code? The existing link and saved QR image will immediately stop working.',
        async () => {
            try {
                const response = await fetch(CUSTOMER_ENDPOINTS.portalDelete(customerId), {
                    method: 'POST',
                    headers: {
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': getCsrfToken()
                    }
                });
                const body = await readPortalJson(response);

                currentPortalAuthorization = null;
                currentPortalLoadId = null;
                await loadPortalAccess(customerId);
                showSuccessModal('Authorization Deleted', body.message || 'The authorization was deleted.');
            } catch (error) {
                console.error('Portal authorization delete failed:', error);
                alert(error.message || 'Unable to delete portal authorization.');
            }
        }
    );
}

window.switchViewTab = function(tab) {
    currentActiveViewTab = tab;
    const pBtn = document.getElementById('tab-btn-purchase');
    const lBtn = document.getElementById('tab-btn-ledger');
    const bBtn = document.getElementById('tab-btn-brand-discount');
    const nBtn = document.getElementById('tab-btn-notes');
    const pCont = document.getElementById('view-container-purchase');
    const lCont = document.getElementById('view-container-ledger');
    const bCont = document.getElementById('view-container-brand-discount');
    const nCont = document.getElementById('view-container-notes');
    const filters = document.getElementById('customer-history-filters');

    [pBtn, lBtn, bBtn, nBtn].forEach(btn => {
        if (!btn) return;
        btn.classList.remove('border-maroon', 'text-maroon');
        btn.classList.add('border-transparent', 'text-slate-400');
    });
    [pCont, lCont, bCont, nCont].forEach(cont => cont?.classList.add('hidden'));

    if (tab === 'notes' && nBtn && nCont) {
        nBtn.classList.add('border-maroon', 'text-maroon');
        nBtn.classList.remove('border-transparent', 'text-slate-400');
        nCont.classList.remove('hidden');
        filters?.classList.add('hidden');

        const textarea = document.getElementById('customer-notes-textarea');
        const loadedFor = Number(textarea?.dataset.loadedFor || 0);
        if (currentCustomerHistoryId && loadedFor !== Number(currentCustomerHistoryId)) {
            loadCustomerNotes(currentCustomerHistoryId);
        }
        return;
    }

    if ((tab === 'brand-discount' || tab === 'discount') && bBtn && bCont) {
        bBtn.classList.add('border-maroon', 'text-maroon');
        bBtn.classList.remove('border-transparent', 'text-slate-400');
        bCont.classList.remove('hidden');
        filters?.classList.add('hidden');

        if (currentCustomerHistoryId) {
            loadActiveDiscountSubtab(currentCustomerHistoryId);
        }
        return;
    }

    filters?.classList.remove('hidden');
    if (tab === 'ledger') {
        lBtn?.classList.add('border-maroon', 'text-maroon');
        lBtn?.classList.remove('border-transparent', 'text-slate-400');
        lCont?.classList.remove('hidden');
    } else {
        pBtn?.classList.add('border-maroon', 'text-maroon');
        pBtn?.classList.remove('border-transparent', 'text-slate-400');
        pCont?.classList.remove('hidden');
    }
}

// ========== CUSTOMER DISCOUNT SUBTABS & CONTROLLERS (Priority: 1. Item, 2. Description, 3. Brand) ==========

window.switchDiscountSubtab = function(subtab) {
    currentDiscountSubtab = subtab || 'product';
    ['product', 'description', 'brand'].forEach(s => {
        const btn = document.getElementById(`subtab-btn-${s}`);
        const cont = document.getElementById(`subtab-container-${s}`);
        if (s === currentDiscountSubtab) {
            btn?.classList.remove('bg-white', 'text-slate-600', 'border', 'border-slate-200');
            btn?.classList.add('bg-maroon', 'text-white', 'shadow-sm');
            cont?.classList.remove('hidden');
        } else {
            btn?.classList.add('bg-white', 'text-slate-600', 'border', 'border-slate-200');
            btn?.classList.remove('bg-maroon', 'text-white', 'shadow-sm');
            cont?.classList.add('hidden');
        }
    });

    const addBtnLabel = document.getElementById('discount-add-btn-label');
    if (addBtnLabel) {
        if (currentDiscountSubtab === 'product') addBtnLabel.textContent = 'Add Item';
        else if (currentDiscountSubtab === 'description') addBtnLabel.textContent = 'Add Description';
        else addBtnLabel.textContent = 'Add Brand';
    }

    if (currentCustomerHistoryId) {
        loadActiveDiscountSubtab(currentCustomerHistoryId);
    }
    if (typeof lucide !== 'undefined') lucide.createIcons();
};

window.openCurrentDiscountModal = function() {
    if (currentDiscountSubtab === 'product') {
        openProductDiscountModal();
    } else if (currentDiscountSubtab === 'description') {
        openDescriptionDiscountModal();
    } else {
        openBrandDiscountModal();
    }
};

window.loadActiveDiscountSubtab = function(customerId) {
    if (!customerId) return;
    if (currentDiscountSubtab === 'product') {
        if (currentProductDiscountLoadId !== Number(customerId)) {
            loadProductDiscounts(customerId);
        }
    } else if (currentDiscountSubtab === 'description') {
        if (currentDescriptionDiscountLoadId !== Number(customerId)) {
            loadDescriptionDiscounts(customerId);
        }
    } else {
        if (currentBrandDiscountLoadId !== Number(customerId)) {
            loadBrandDiscounts(customerId);
        }
    }
};

function setDiscountStatus(message, state = 'idle') {
    const status = document.getElementById('brand-discount-status');
    if (!status) return;
    status.textContent = message;
    status.classList.remove('text-slate-400', 'text-amber-600', 'text-emerald-600', 'text-red-600');
    const cls = state === 'saving' ? 'text-amber-600' : state === 'saved' ? 'text-emerald-600' : state === 'error' ? 'text-red-600' : 'text-slate-400';
    status.classList.add(cls);
}

function normalizeDiscountValue(value) {
    const raw = safeString(value).trim();
    const number = raw === '' ? 0 : Number(raw);
    if (!Number.isFinite(number) || number < 0 || number > 100) {
        throw new Error('Discount must be from 0 to 100.');
    }
    return Math.round(number * 100) / 100;
}

async function readCustomerActionJson(response, fallbackMessage) {
    let body = {};
    try {
        body = await response.json();
    } catch (error) {
        body = {};
    }

    if (!response.ok || body.success === false) {
        throw new Error(body.message || fallbackMessage);
    }
    return body;
}

// -------------------------------------------------------------------------
// 1. PRODUCT (PER ITEM) DISCOUNTS - PRIORITY 1
// -------------------------------------------------------------------------

function productDiscountKey(code) {
    return safeString(code).trim().toLowerCase();
}

function normalizeProductDiscount(row = {}) {
    return {
        id: Number(row.id || 0),
        product_id: row.product_id ? Number(row.product_id) : null,
        product_code: safeString(row.product_code).trim(),
        description: safeString(row.description).trim(),
        brand: safeString(row.brand).trim(),
        discount_percentage: Number(row.discount_percentage || 0)
    };
}

function findProductDiscountInput(code, id = null) {
    if (id) {
        const byId = document.querySelector(`[data-product-discount-input][data-id="${id}"]`);
        if (byId) return byId;
    }
    const key = productDiscountKey(code);
    return Array.from(document.querySelectorAll('[data-product-discount-input]'))
        .find(input => productDiscountKey(input.dataset.code) === key) || null;
}

function setProductDiscountModalStatus(message, state = 'idle') {
    const status = document.getElementById('product-discount-modal-status');
    if (!status) return;
    status.textContent = message;
    status.classList.remove('text-slate-400', 'text-amber-600', 'text-emerald-600', 'text-red-600');
    const cls = state === 'saving' ? 'text-amber-600' : state === 'saved' ? 'text-emerald-600' : state === 'error' ? 'text-red-600' : 'text-slate-400';
    status.classList.add(cls);
}

function renderProductDiscounts() {
    const tbody = document.getElementById('product-discount-tbody');
    if (!tbody) return;

    const rows = productDiscounts.map(normalizeProductDiscount).filter(row => row.product_code);
    productDiscounts = rows;

    if (!rows.length) {
        tbody.innerHTML = '<tr><td colspan="5" class="py-8 text-center text-slate-300 italic">No per-item discount added for this customer. (Priority 1)</td></tr>';
        return;
    }

    tbody.innerHTML = rows.map((row, idx) => {
        const code = escapeHtml(row.product_code);
        const desc = escapeHtml(row.description || 'N/A');
        const brand = escapeHtml(row.brand || 'N/A');
        const discount = Number(row.discount_percentage || 0).toFixed(2);
        return `
            <tr data-product-discount-row data-id="${row.id}" data-index="${idx}" data-code="${code}">
                <td class="py-3 px-4 font-bold text-maroon">${code}</td>
                <td class="py-3 px-4 text-slate-700">${desc}</td>
                <td class="py-3 px-4 font-bold text-slate-500">${brand}</td>
                <td class="py-3 px-4">
                    <input type="number" min="0" max="100" step="0.01" value="${discount}" data-product-discount-input data-id="${row.id}" data-index="${idx}" data-code="${code}" class="w-28 rounded-lg border border-slate-200 px-3 py-2 text-right text-xs font-bold text-slate-700 outline-none focus:border-maroon">
                </td>
                <td class="py-3 px-4 text-center">
                    <button type="button" data-product-discount-delete data-id="${row.id}" data-index="${idx}" data-code="${code}" class="rounded-lg bg-red-50 px-3 py-2 text-[10px] font-black uppercase tracking-widest text-red-600 hover:bg-red-100">Delete</button>
                </td>
            </tr>`;
    }).join('');

    tbody.querySelectorAll('[data-product-discount-input]').forEach(input => {
        const idx = Number(input.dataset.index);
        const row = productDiscounts[idx] || {};
        const id = Number(input.dataset.id || row.id || 0);
        const code = row.product_code || input.dataset.code;
        input.addEventListener('input', () => queueProductDiscountSave(code, input.value, id));
        input.addEventListener('blur', () => saveProductDiscountNow(code, input.value, true, id));
    });

    tbody.querySelectorAll('[data-product-discount-delete]').forEach(button => {
        const idx = Number(button.dataset.index);
        const row = productDiscounts[idx] || {};
        const id = Number(button.dataset.id || row.id || 0);
        const code = row.product_code || button.dataset.code;
        button.addEventListener('click', () => deleteProductDiscount(code, id));
    });
}

async function loadProductDiscounts(customerId) {
    if (!customerId) return;
    setDiscountStatus('Loading Item Discounts...', 'saving');

    try {
        const response = await fetch(CUSTOMER_ENDPOINTS.productDiscounts(customerId), {
            headers: { 'Accept': 'application/json' }
        });
        const body = await readCustomerActionJson(response, 'Unable to load item discounts.');
        productDiscounts = (body.discounts || []).map(normalizeProductDiscount);
        currentProductDiscountLoadId = Number(customerId);
        renderProductDiscounts();
        setDiscountStatus(productDiscounts.length ? 'Saved automatically' : 'No item discounts yet', productDiscounts.length ? 'saved' : 'idle');
    } catch (error) {
        console.error('Product discount load failed:', error);
        setDiscountStatus(error.message || 'Load failed', 'error');
    }
}

function queueProductDiscountSave(code, value, id = null) {
    const key = (id ? `id_${id}` : '') || productDiscountKey(code);
    if (!key) return;

    clearTimeout(productDiscountSaveTimers[key]);
    setDiscountStatus('Saving...', 'saving');
    productDiscountSaveTimers[key] = setTimeout(() => saveProductDiscountNow(code, value, false, id), 650);
}

async function saveProductDiscountNow(code, value, fromBlur = false, id = null) {
    const customerId = Number(currentCustomerHistoryId || 0);
    const key = (id ? `id_${id}` : '') || productDiscountKey(code);
    if (!customerId || !key) return;

    clearTimeout(productDiscountSaveTimers[key]);

    let discount;
    try {
        discount = normalizeDiscountValue(value);
    } catch (error) {
        setDiscountStatus(error.message, 'error');
        return;
    }

    try {
        setDiscountStatus('Saving...', 'saving');
        const response = await fetch(CUSTOMER_ENDPOINTS.productDiscountSave(customerId), {
            method: 'POST',
            headers: {
                'Accept': 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': getCsrfToken()
            },
            body: JSON.stringify({
                id: id ? Number(id) : null,
                product_code: code,
                discount_percentage: discount
            })
        });
        const body = await readCustomerActionJson(response, 'Unable to save item discount.');
        const savedDiscount = Number(body.discount_percentage ?? discount);
        const savedId = Number(body.id ?? id ?? 0);

        productDiscounts = productDiscounts.map(row => {
            const matches = (id && Number(row.id) === Number(id)) || (productDiscountKey(row.product_code) === productDiscountKey(code));
            return matches
                ? { ...row, id: savedId || row.id, discount_percentage: savedDiscount }
                : row;
        });

        const input = findProductDiscountInput(code, id || savedId);
        if (input && (fromBlur || document.activeElement !== input)) {
            input.value = savedDiscount.toFixed(2);
            if (savedId) input.dataset.id = String(savedId);
        }
        setDiscountStatus('Saved automatically', 'saved');
    } catch (error) {
        console.error('Product discount save failed:', error);
        setDiscountStatus(error.message || 'Save failed', 'error');
    }
}

window.openProductDiscountModal = async function() {
    const customerId = Number(currentCustomerHistoryId || 0);
    if (!customerId) return;

    const searchInput = document.getElementById('product-discount-search');
    if (searchInput) searchInput.value = '';

    toggleModal('product-discount-modal', true);
    setProductDiscountModalStatus('Loading items...', 'saving');
    await loadAvailableProductDiscountProducts();
};

window.filterProductDiscountModal = function() {
    clearTimeout(productDiscountModalSearchTimer);
    productDiscountModalSearchTimer = setTimeout(() => loadAvailableProductDiscountProducts(), 250);
};

async function loadAvailableProductDiscountProducts() {
    const customerId = Number(currentCustomerHistoryId || 0);
    const tbody = document.getElementById('product-discount-product-tbody');
    if (!customerId || !tbody) return;

    const search = safeString(document.getElementById('product-discount-search')?.value).trim();
    const url = new URL(CUSTOMER_ENDPOINTS.productDiscountProducts(customerId), window.location.origin);
    if (search) url.searchParams.set('search', search);

    tbody.innerHTML = '<tr><td colspan="5" class="py-8 text-center text-slate-300 italic">Loading items...</td></tr>';

    try {
        const response = await fetch(url.toString(), {
            headers: { 'Accept': 'application/json' }
        });
        const body = await readCustomerActionJson(response, 'Unable to load Product Master items.');
        availableProductDiscountProducts = Array.isArray(body.products) ? body.products : [];
        renderAvailableProductDiscountProducts();
        setProductDiscountModalStatus(availableProductDiscountProducts.length ? 'Select items to add' : 'No items found', availableProductDiscountProducts.length ? 'idle' : 'error');
    } catch (error) {
        console.error('Product list load failed:', error);
        tbody.innerHTML = '<tr><td colspan="5" class="py-8 text-center text-red-400 italic">Unable to load items.</td></tr>';
        setProductDiscountModalStatus(error.message || 'Load failed', 'error');
    }
}

function renderAvailableProductDiscountProducts() {
    const tbody = document.getElementById('product-discount-product-tbody');
    if (!tbody) return;

    const rows = availableProductDiscountProducts
        .map(row => ({
            id: Number(row.id || 0),
            product_code: safeString(row.product_code).trim(),
            description: safeString(row.description).trim(),
            brand: safeString(row.brand).trim(),
            assigned: Boolean(row.assigned)
        }))
        .filter(row => row.product_code);

    if (!rows.length) {
        tbody.innerHTML = '<tr><td colspan="5" class="py-8 text-center text-slate-300 italic">No Product Master items found.</td></tr>';
        return;
    }

    tbody.innerHTML = rows.map((row, idx) => {
        const code = escapeHtml(row.product_code);
        const desc = escapeHtml(row.description || 'N/A');
        const brand = escapeHtml(row.brand || 'N/A');
        const disabled = row.assigned ? 'disabled' : '';
        const checked = row.assigned ? 'checked' : '';
        const label = row.assigned ? 'Added' : 'Add';
        const buttonClass = row.assigned
            ? 'bg-slate-100 text-slate-400 cursor-not-allowed'
            : 'bg-maroon text-white hover:bg-maroon-700';

        return `
            <tr>
                <td class="py-3 px-5 text-center">
                    <input type="checkbox" data-product-select data-index="${idx}" value="${code}" ${checked} ${disabled} class="h-4 w-4 rounded border-slate-300 text-maroon focus:ring-maroon">
                </td>
                <td class="py-3 px-5 font-bold text-maroon">${code}</td>
                <td class="py-3 px-5 text-slate-700 text-xs">${desc}</td>
                <td class="py-3 px-5 font-bold text-slate-500 text-xs">${brand}</td>
                <td class="py-3 px-5 text-center">
                    <button type="button" data-product-add data-index="${idx}" value="${code}" ${disabled} class="rounded-lg px-3 py-2 text-[10px] font-black uppercase tracking-widest ${buttonClass}">${label}</button>
                </td>
            </tr>`;
    }).join('');

    tbody.querySelectorAll('[data-product-add]').forEach(button => {
        const idx = Number(button.dataset.index);
        const row = availableProductDiscountProducts[idx];
        const code = (row && row.product_code) ? row.product_code : button.value;
        button.addEventListener('click', () => addProductDiscounts([code]));
    });
}

function selectedProductDiscountCodes() {
    return Array.from(document.querySelectorAll('[data-product-select]:checked:not(:disabled)'))
        .map(input => {
            const idx = Number(input.dataset.index);
            const row = availableProductDiscountProducts[idx];
            return (row && row.product_code) ? row.product_code : safeString(input.value).trim();
        })
        .filter(Boolean);
}

window.addSelectedProductDiscounts = async function() {
    const codes = selectedProductDiscountCodes();
    if (!codes.length) {
        setProductDiscountModalStatus('Select at least one item', 'error');
        return;
    }
    await addProductDiscounts(codes);
};

async function addProductDiscounts(codes) {
    const customerId = Number(currentCustomerHistoryId || 0);
    if (!customerId || !Array.isArray(codes) || !codes.length) return;

    setProductDiscountModalStatus('Adding item discount...', 'saving');
    try {
        const response = await fetch(CUSTOMER_ENDPOINTS.productDiscountAdd(customerId), {
            method: 'POST',
            headers: {
                'Accept': 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': getCsrfToken()
            },
            body: JSON.stringify({ products: codes })
        });
        const body = await readCustomerActionJson(response, 'Unable to add item discount.');
        currentProductDiscountLoadId = null;
        await loadProductDiscounts(customerId);
        await loadAvailableProductDiscountProducts();
        toggleModal('product-discount-modal', false);
        showSuccessModal('Item Discount Added', body.message || 'Item discount added successfully.');
    } catch (error) {
        console.error('Product discount add failed:', error);
        setProductDiscountModalStatus(error.message || 'Add failed', 'error');
    }
}

function deleteProductDiscount(code, id = null) {
    const customerId = Number(currentCustomerHistoryId || 0);
    if (!customerId || (!safeString(code).trim() && !id)) return;

    const label = safeString(code).trim() || `Item #${id}`;
    showConfirmModal(
        'Delete Item Discount',
        `Delete the item discount for ${label} on this customer only?`,
        async () => {
            try {
                const response = await fetch(CUSTOMER_ENDPOINTS.productDiscountDelete(customerId), {
                    method: 'POST',
                    headers: {
                        'Accept': 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': getCsrfToken()
                    },
                    body: JSON.stringify({
                        id: id ? Number(id) : null,
                        product_code: code
                    })
                });
                const body = await readCustomerActionJson(response, 'Unable to delete item discount.');
                productDiscounts = productDiscounts.filter(row => {
                    if (id && Number(row.id) === Number(id)) return false;
                    return productDiscountKey(row.product_code) !== productDiscountKey(code);
                });
                renderProductDiscounts();
                setDiscountStatus(productDiscounts.length ? 'Saved automatically' : 'No items yet', productDiscounts.length ? 'saved' : 'idle');
                showSuccessModal('Item Discount Deleted', body.message || 'Item discount deleted.');
            } catch (error) {
                console.error('Product discount delete failed:', error);
                setDiscountStatus(error.message || 'Delete failed', 'error');
            }
        }
    );
}

// -------------------------------------------------------------------------
// 2. DESCRIPTION DISCOUNTS - PRIORITY 2
// -------------------------------------------------------------------------

function descriptionDiscountKey(desc) {
    return safeString(desc).trim().toLowerCase();
}

function normalizeDescriptionDiscount(row = {}) {
    return {
        id: Number(row.id || 0),
        description: safeString(row.description).trim(),
        discount_percentage: Number(row.discount_percentage || 0)
    };
}

function findDescriptionDiscountInput(desc, id = null) {
    if (id) {
        const byId = document.querySelector(`[data-description-discount-input][data-id="${id}"]`);
        if (byId) return byId;
    }
    const key = descriptionDiscountKey(desc);
    return Array.from(document.querySelectorAll('[data-description-discount-input]'))
        .find(input => descriptionDiscountKey(input.dataset.desc) === key) || null;
}

function setDescriptionDiscountModalStatus(message, state = 'idle') {
    const status = document.getElementById('description-discount-modal-status');
    if (!status) return;
    status.textContent = message;
    status.classList.remove('text-slate-400', 'text-amber-600', 'text-emerald-600', 'text-red-600');
    const cls = state === 'saving' ? 'text-amber-600' : state === 'saved' ? 'text-emerald-600' : state === 'error' ? 'text-red-600' : 'text-slate-400';
    status.classList.add(cls);
}

function renderDescriptionDiscounts() {
    const tbody = document.getElementById('description-discount-tbody');
    if (!tbody) return;

    const rows = descriptionDiscounts.map(normalizeDescriptionDiscount).filter(row => row.description);
    descriptionDiscounts = rows;

    if (!rows.length) {
        tbody.innerHTML = '<tr><td colspan="3" class="py-8 text-center text-slate-300 italic">No description discount added for this customer. (Priority 2)</td></tr>';
        return;
    }

    tbody.innerHTML = rows.map((row, idx) => {
        const desc = escapeHtml(row.description);
        const discount = Number(row.discount_percentage || 0).toFixed(2);
        return `
            <tr data-description-discount-row data-id="${row.id}" data-index="${idx}" data-desc="${desc}">
                <td class="py-3 px-4 font-bold text-slate-700">${desc}</td>
                <td class="py-3 px-4">
                    <input type="number" min="0" max="100" step="0.01" value="${discount}" data-description-discount-input data-id="${row.id}" data-index="${idx}" data-desc="${desc}" class="w-28 rounded-lg border border-slate-200 px-3 py-2 text-right text-xs font-bold text-slate-700 outline-none focus:border-maroon">
                </td>
                <td class="py-3 px-4 text-center">
                    <button type="button" data-description-discount-delete data-id="${row.id}" data-index="${idx}" data-desc="${desc}" class="rounded-lg bg-red-50 px-3 py-2 text-[10px] font-black uppercase tracking-widest text-red-600 hover:bg-red-100">Delete</button>
                </td>
            </tr>`;
    }).join('');

    tbody.querySelectorAll('[data-description-discount-input]').forEach(input => {
        const idx = Number(input.dataset.index);
        const row = descriptionDiscounts[idx] || {};
        const id = Number(input.dataset.id || row.id || 0);
        const desc = row.description || input.dataset.desc;
        input.addEventListener('input', () => queueDescriptionDiscountSave(desc, input.value, id));
        input.addEventListener('blur', () => saveDescriptionDiscountNow(desc, input.value, true, id));
    });

    tbody.querySelectorAll('[data-description-discount-delete]').forEach(button => {
        const idx = Number(button.dataset.index);
        const row = descriptionDiscounts[idx] || {};
        const id = Number(button.dataset.id || row.id || 0);
        const desc = row.description || button.dataset.desc;
        button.addEventListener('click', () => deleteDescriptionDiscount(desc, id));
    });
}

async function loadDescriptionDiscounts(customerId) {
    if (!customerId) return;
    setDiscountStatus('Loading Description Discounts...', 'saving');

    try {
        const response = await fetch(CUSTOMER_ENDPOINTS.descriptionDiscounts(customerId), {
            headers: { 'Accept': 'application/json' }
        });
        const body = await readCustomerActionJson(response, 'Unable to load description discounts.');
        descriptionDiscounts = (body.discounts || []).map(normalizeDescriptionDiscount);
        currentDescriptionDiscountLoadId = Number(customerId);
        renderDescriptionDiscounts();
        setDiscountStatus(descriptionDiscounts.length ? 'Saved automatically' : 'No description discounts yet', descriptionDiscounts.length ? 'saved' : 'idle');
    } catch (error) {
        console.error('Description discount load failed:', error);
        setDiscountStatus(error.message || 'Load failed', 'error');
    }
}

function queueDescriptionDiscountSave(desc, value, id = null) {
    const key = (id ? `id_${id}` : '') || descriptionDiscountKey(desc);
    if (!key) return;

    clearTimeout(descriptionDiscountSaveTimers[key]);
    setDiscountStatus('Saving...', 'saving');
    descriptionDiscountSaveTimers[key] = setTimeout(() => saveDescriptionDiscountNow(desc, value, false, id), 650);
}

async function saveDescriptionDiscountNow(desc, value, fromBlur = false, id = null) {
    const customerId = Number(currentCustomerHistoryId || 0);
    const key = (id ? `id_${id}` : '') || descriptionDiscountKey(desc);
    if (!customerId || !key) return;

    clearTimeout(descriptionDiscountSaveTimers[key]);

    let discount;
    try {
        discount = normalizeDiscountValue(value);
    } catch (error) {
        setDiscountStatus(error.message, 'error');
        return;
    }

    try {
        setDiscountStatus('Saving...', 'saving');
        const response = await fetch(CUSTOMER_ENDPOINTS.descriptionDiscountSave(customerId), {
            method: 'POST',
            headers: {
                'Accept': 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': getCsrfToken()
            },
            body: JSON.stringify({
                id: id ? Number(id) : null,
                description: desc,
                discount_percentage: discount
            })
        });
        const body = await readCustomerActionJson(response, 'Unable to save description discount.');
        const savedDiscount = Number(body.discount_percentage ?? discount);
        const savedId = Number(body.id ?? id ?? 0);

        descriptionDiscounts = descriptionDiscounts.map(row => {
            const matches = (id && Number(row.id) === Number(id)) || (descriptionDiscountKey(row.description) === descriptionDiscountKey(desc));
            return matches
                ? { ...row, id: savedId || row.id, discount_percentage: savedDiscount }
                : row;
        });

        const input = findDescriptionDiscountInput(desc, id || savedId);
        if (input && (fromBlur || document.activeElement !== input)) {
            input.value = savedDiscount.toFixed(2);
            if (savedId) input.dataset.id = String(savedId);
        }
        setDiscountStatus('Saved automatically', 'saved');
    } catch (error) {
        console.error('Description discount save failed:', error);
        setDiscountStatus(error.message || 'Save failed', 'error');
    }
}

window.openDescriptionDiscountModal = async function() {
    const customerId = Number(currentCustomerHistoryId || 0);
    if (!customerId) return;

    const searchInput = document.getElementById('description-discount-search');
    if (searchInput) searchInput.value = '';

    toggleModal('description-discount-modal', true);
    setDescriptionDiscountModalStatus('Loading descriptions...', 'saving');
    await loadAvailableDescriptionDiscountDescriptions();
};

window.filterDescriptionDiscountModal = function() {
    clearTimeout(descriptionDiscountModalSearchTimer);
    descriptionDiscountModalSearchTimer = setTimeout(() => loadAvailableDescriptionDiscountDescriptions(), 250);
};

async function loadAvailableDescriptionDiscountDescriptions() {
    const customerId = Number(currentCustomerHistoryId || 0);
    const tbody = document.getElementById('description-discount-tbody-modal');
    if (!customerId || !tbody) return;

    const search = safeString(document.getElementById('description-discount-search')?.value).trim();
    const url = new URL(CUSTOMER_ENDPOINTS.descriptionDiscountDescriptions(customerId), window.location.origin);
    if (search) url.searchParams.set('search', search);

    tbody.innerHTML = '<tr><td colspan="3" class="py-8 text-center text-slate-300 italic">Loading descriptions...</td></tr>';

    try {
        const response = await fetch(url.toString(), {
            headers: { 'Accept': 'application/json' }
        });
        const body = await readCustomerActionJson(response, 'Unable to load descriptions.');
        availableDescriptionDiscountDescriptions = Array.isArray(body.descriptions) ? body.descriptions : [];
        renderAvailableDescriptionDiscountDescriptions();
        setDescriptionDiscountModalStatus(availableDescriptionDiscountDescriptions.length ? 'Select descriptions to add' : 'No descriptions found', availableDescriptionDiscountDescriptions.length ? 'idle' : 'error');
    } catch (error) {
        console.error('Description list load failed:', error);
        tbody.innerHTML = '<tr><td colspan="3" class="py-8 text-center text-red-400 italic">Unable to load descriptions.</td></tr>';
        setDescriptionDiscountModalStatus(error.message || 'Load failed', 'error');
    }
}

function renderAvailableDescriptionDiscountDescriptions() {
    const tbody = document.getElementById('description-discount-tbody-modal');
    if (!tbody) return;

    const rows = availableDescriptionDiscountDescriptions
        .map(row => ({
            description: safeString(row.description).trim(),
            assigned: Boolean(row.assigned)
        }))
        .filter(row => row.description);

    if (!rows.length) {
        tbody.innerHTML = '<tr><td colspan="3" class="py-8 text-center text-slate-300 italic">No descriptions found.</td></tr>';
        return;
    }

    tbody.innerHTML = rows.map((row, idx) => {
        const desc = escapeHtml(row.description);
        const disabled = row.assigned ? 'disabled' : '';
        const checked = row.assigned ? 'checked' : '';
        const label = row.assigned ? 'Added' : 'Add';
        const buttonClass = row.assigned
            ? 'bg-slate-100 text-slate-400 cursor-not-allowed'
            : 'bg-maroon text-white hover:bg-maroon-700';

        return `
            <tr>
                <td class="py-3 px-5 text-center">
                    <input type="checkbox" data-description-select data-index="${idx}" value="${desc}" ${checked} ${disabled} class="h-4 w-4 rounded border-slate-300 text-maroon focus:ring-maroon">
                </td>
                <td class="py-3 px-5 font-bold text-slate-700 text-xs">${desc}</td>
                <td class="py-3 px-5 text-center">
                    <button type="button" data-description-add data-index="${idx}" value="${desc}" ${disabled} class="rounded-lg px-3 py-2 text-[10px] font-black uppercase tracking-widest ${buttonClass}">${label}</button>
                </td>
            </tr>`;
    }).join('');

    tbody.querySelectorAll('[data-description-add]').forEach(button => {
        const idx = Number(button.dataset.index);
        const row = availableDescriptionDiscountDescriptions[idx];
        const desc = (row && row.description) ? row.description : button.value;
        button.addEventListener('click', () => addDescriptionDiscounts([desc]));
    });
}

function selectedDescriptionDiscountDescriptions() {
    return Array.from(document.querySelectorAll('[data-description-select]:checked:not(:disabled)'))
        .map(input => {
            const idx = Number(input.dataset.index);
            const row = availableDescriptionDiscountDescriptions[idx];
            return (row && row.description) ? row.description : safeString(input.value).trim();
        })
        .filter(Boolean);
}

window.addSelectedDescriptionDiscounts = async function() {
    const descs = selectedDescriptionDiscountDescriptions();
    if (!descs.length) {
        setDescriptionDiscountModalStatus('Select at least one description', 'error');
        return;
    }
    await addDescriptionDiscounts(descs);
};

async function addDescriptionDiscounts(descs) {
    const customerId = Number(currentCustomerHistoryId || 0);
    if (!customerId || !Array.isArray(descs) || !descs.length) return;

    setDescriptionDiscountModalStatus('Adding description discount...', 'saving');
    try {
        const response = await fetch(CUSTOMER_ENDPOINTS.descriptionDiscountAdd(customerId), {
            method: 'POST',
            headers: {
                'Accept': 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': getCsrfToken()
            },
            body: JSON.stringify({ descriptions: descs })
        });
        const body = await readCustomerActionJson(response, 'Unable to add description discount.');
        currentDescriptionDiscountLoadId = null;
        await loadDescriptionDiscounts(customerId);
        await loadAvailableDescriptionDiscountDescriptions();
        toggleModal('description-discount-modal', false);
        showSuccessModal('Description Discount Added', body.message || 'Description discount added successfully.');
    } catch (error) {
        console.error('Description discount add failed:', error);
        setDescriptionDiscountModalStatus(error.message || 'Add failed', 'error');
    }
}

function deleteDescriptionDiscount(desc, id = null) {
    const customerId = Number(currentCustomerHistoryId || 0);
    if (!customerId || (!safeString(desc).trim() && !id)) return;

    const label = safeString(desc).trim() || `Description #${id}`;
    showConfirmModal(
        'Delete Description Discount',
        `Delete the description discount for "${label}" on this customer only?`,
        async () => {
            try {
                const response = await fetch(CUSTOMER_ENDPOINTS.descriptionDiscountDelete(customerId), {
                    method: 'POST',
                    headers: {
                        'Accept': 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': getCsrfToken()
                    },
                    body: JSON.stringify({
                        id: id ? Number(id) : null,
                        description: desc
                    })
                });
                const body = await readCustomerActionJson(response, 'Unable to delete description discount.');
                descriptionDiscounts = descriptionDiscounts.filter(row => {
                    if (id && Number(row.id) === Number(id)) return false;
                    return descriptionDiscountKey(row.description) !== descriptionDiscountKey(desc);
                });
                renderDescriptionDiscounts();
                setDiscountStatus(descriptionDiscounts.length ? 'Saved automatically' : 'No descriptions yet', descriptionDiscounts.length ? 'saved' : 'idle');
                showSuccessModal('Description Discount Deleted', body.message || 'Description discount deleted.');
            } catch (error) {
                console.error('Description discount delete failed:', error);
                setDiscountStatus(error.message || 'Delete failed', 'error');
            }
        }
    );
}

// -------------------------------------------------------------------------
// 3. BRAND DISCOUNTS - PRIORITY 3
// -------------------------------------------------------------------------

function setBrandDiscountStatus(message, state = 'idle') {
    setDiscountStatus(message, state);
}

function setBrandDiscountModalStatus(message, state = 'idle') {
    const status = document.getElementById('brand-discount-modal-status');
    if (!status) return;
    status.textContent = message;
    status.classList.remove('text-slate-400', 'text-amber-600', 'text-emerald-600', 'text-red-600');
    const cls = state === 'saving' ? 'text-amber-600' : state === 'saved' ? 'text-emerald-600' : state === 'error' ? 'text-red-600' : 'text-slate-400';
    status.classList.add(cls);
}

function brandDiscountKey(brand) {
    return safeString(brand).trim().toLowerCase();
}

function normalizeBrandDiscount(row = {}) {
    return {
        id: Number(row.id || 0),
        brand: safeString(row.brand).trim(),
        discount_percentage: Number(row.discount_percentage || 0)
    };
}

function findBrandDiscountInput(brand, id = null) {
    if (id) {
        const byId = document.querySelector(`[data-brand-discount-input][data-id="${id}"]`);
        if (byId) return byId;
    }
    const key = brandDiscountKey(brand);
    return Array.from(document.querySelectorAll('[data-brand-discount-input]'))
        .find(input => brandDiscountKey(input.dataset.brand) === key) || null;
}

function renderBrandDiscounts() {
    const tbody = document.getElementById('brand-discount-tbody');
    if (!tbody) return;

    const rows = brandDiscounts.map(normalizeBrandDiscount).filter(row => row.brand);
    brandDiscounts = rows;

    if (!rows.length) {
        tbody.innerHTML = '<tr><td colspan="3" class="py-8 text-center text-slate-300 italic">No brand discount added for this customer. (Priority 3)</td></tr>';
        return;
    }

    tbody.innerHTML = rows.map((row, idx) => {
        const brand = escapeHtml(row.brand);
        const discount = Number(row.discount_percentage || 0).toFixed(2);
        return `
            <tr data-brand-discount-row data-id="${row.id}" data-index="${idx}" data-brand="${brand}">
                <td class="py-3 px-4 font-bold text-slate-700">${brand}</td>
                <td class="py-3 px-4">
                    <input type="number" min="0" max="100" step="0.01" value="${discount}" data-brand-discount-input data-id="${row.id}" data-index="${idx}" data-brand="${brand}" class="w-28 rounded-lg border border-slate-200 px-3 py-2 text-right text-xs font-bold text-slate-700 outline-none focus:border-maroon">
                </td>
                <td class="py-3 px-4 text-center">
                    <button type="button" data-brand-discount-delete data-id="${row.id}" data-index="${idx}" data-brand="${brand}" class="rounded-lg bg-red-50 px-3 py-2 text-[10px] font-black uppercase tracking-widest text-red-600 hover:bg-red-100">Delete</button>
                </td>
            </tr>`;
    }).join('');

    tbody.querySelectorAll('[data-brand-discount-input]').forEach(input => {
        const idx = Number(input.dataset.index);
        const row = brandDiscounts[idx] || {};
        const id = Number(input.dataset.id || row.id || 0);
        const brand = row.brand || input.dataset.brand;
        input.addEventListener('input', () => queueBrandDiscountSave(brand, input.value, id));
        input.addEventListener('blur', () => saveBrandDiscountNow(brand, input.value, true, id));
    });

    tbody.querySelectorAll('[data-brand-discount-delete]').forEach(button => {
        const idx = Number(button.dataset.index);
        const row = brandDiscounts[idx] || {};
        const id = Number(button.dataset.id || row.id || 0);
        const brand = row.brand || button.dataset.brand;
        button.addEventListener('click', () => deleteBrandDiscount(brand, id));
    });
}

async function loadBrandDiscounts(customerId) {
    if (!customerId) return;
    setDiscountStatus('Loading Brand Discounts...', 'saving');

    try {
        const response = await fetch(CUSTOMER_ENDPOINTS.brandDiscounts(customerId), {
            headers: { 'Accept': 'application/json' }
        });
        const body = await readCustomerActionJson(response, 'Unable to load brand discounts.');
        brandDiscounts = (body.discounts || []).map(normalizeBrandDiscount);
        currentBrandDiscountLoadId = Number(customerId);
        renderBrandDiscounts();
        setDiscountStatus(brandDiscounts.length ? 'Saved automatically' : 'No brands yet', brandDiscounts.length ? 'saved' : 'idle');
    } catch (error) {
        console.error('Brand discount load failed:', error);
        setDiscountStatus(error.message || 'Load failed', 'error');
    }
}

function queueBrandDiscountSave(brand, value, id = null) {
    const key = (id ? `id_${id}` : '') || brandDiscountKey(brand);
    if (!key) return;

    clearTimeout(brandDiscountSaveTimers[key]);
    setDiscountStatus('Saving...', 'saving');
    brandDiscountSaveTimers[key] = setTimeout(() => saveBrandDiscountNow(brand, value, false, id), 650);
}

async function saveBrandDiscountNow(brand, value, fromBlur = false, id = null) {
    const customerId = Number(currentCustomerHistoryId || 0);
    const key = (id ? `id_${id}` : '') || brandDiscountKey(brand);
    if (!customerId || !key) return;

    clearTimeout(brandDiscountSaveTimers[key]);

    let discount;
    try {
        discount = normalizeDiscountValue(value);
    } catch (error) {
        setDiscountStatus(error.message, 'error');
        return;
    }

    try {
        setDiscountStatus('Saving...', 'saving');
        const response = await fetch(CUSTOMER_ENDPOINTS.brandDiscountSave(customerId), {
            method: 'POST',
            headers: {
                'Accept': 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': getCsrfToken()
            },
            body: JSON.stringify({
                id: id ? Number(id) : null,
                brand,
                discount_percentage: discount
            })
        });
        const body = await readCustomerActionJson(response, 'Unable to save brand discount.');
        const savedBrand = safeString(body.brand || brand).trim();
        const savedDiscount = Number(body.discount_percentage ?? discount);
        const savedId = Number(body.id ?? id ?? 0);

        brandDiscounts = brandDiscounts.map(row => {
            const matches = (id && Number(row.id) === Number(id)) || (brandDiscountKey(row.brand) === key);
            return matches
                ? { ...row, id: savedId || row.id, brand: savedBrand, discount_percentage: savedDiscount }
                : row;
        });

        const input = findBrandDiscountInput(brand, id || savedId);
        if (input && (fromBlur || document.activeElement !== input)) {
            input.value = savedDiscount.toFixed(2);
            if (savedId) input.dataset.id = String(savedId);
        }
        setDiscountStatus('Saved automatically', 'saved');
    } catch (error) {
        console.error('Brand discount save failed:', error);
        setDiscountStatus(error.message || 'Save failed', 'error');
    }
}

window.openBrandDiscountModal = async function() {
    const customerId = Number(currentCustomerHistoryId || 0);
    if (!customerId) return;

    const searchInput = document.getElementById('brand-discount-brand-search');
    if (searchInput) searchInput.value = '';

    toggleModal('brand-discount-modal', true);
    setBrandDiscountModalStatus('Loading brands...', 'saving');
    await loadAvailableBrandDiscountBrands();
};

window.filterBrandDiscountModal = function() {
    clearTimeout(brandDiscountModalSearchTimer);
    brandDiscountModalSearchTimer = setTimeout(() => loadAvailableBrandDiscountBrands(), 250);
};

async function loadAvailableBrandDiscountBrands() {
    const customerId = Number(currentCustomerHistoryId || 0);
    const tbody = document.getElementById('brand-discount-brand-tbody');
    if (!customerId || !tbody) return;

    const search = safeString(document.getElementById('brand-discount-brand-search')?.value).trim();
    const url = new URL(CUSTOMER_ENDPOINTS.brandDiscountBrands(customerId), window.location.origin);
    if (search) url.searchParams.set('search', search);

    tbody.innerHTML = '<tr><td colspan="3" class="py-8 text-center text-slate-300 italic">Loading brands...</td></tr>';

    try {
        const response = await fetch(url.toString(), {
            headers: { 'Accept': 'application/json' }
        });
        const body = await readCustomerActionJson(response, 'Unable to load Product Master brands.');
        availableBrandDiscountBrands = Array.isArray(body.brands) ? body.brands : [];
        renderAvailableBrandDiscountBrands();
        setBrandDiscountModalStatus(availableBrandDiscountBrands.length ? 'Select brands to add' : 'No brands found', availableBrandDiscountBrands.length ? 'idle' : 'error');
    } catch (error) {
        console.error('Brand list load failed:', error);
        tbody.innerHTML = '<tr><td colspan="3" class="py-8 text-center text-red-400 italic">Unable to load brands.</td></tr>';
        setBrandDiscountModalStatus(error.message || 'Load failed', 'error');
    }
}

function renderAvailableBrandDiscountBrands() {
    const tbody = document.getElementById('brand-discount-brand-tbody');
    if (!tbody) return;

    const rows = availableBrandDiscountBrands
        .map(row => ({
            brand: safeString(row.brand).trim(),
            assigned: Boolean(row.assigned)
        }))
        .filter(row => row.brand);

    if (!rows.length) {
        tbody.innerHTML = '<tr><td colspan="3" class="py-8 text-center text-slate-300 italic">No Product Master brands found.</td></tr>';
        return;
    }

    tbody.innerHTML = rows.map((row, idx) => {
        const brand = escapeHtml(row.brand);
        const disabled = row.assigned ? 'disabled' : '';
        const checked = row.assigned ? 'checked' : '';
        const label = row.assigned ? 'Added' : 'Add';
        const buttonClass = row.assigned
            ? 'bg-slate-100 text-slate-400 cursor-not-allowed'
            : 'bg-maroon text-white hover:bg-maroon-700';

        return `
            <tr>
                <td class="py-3 px-4 text-center">
                    <input type="checkbox" data-brand-select data-index="${idx}" value="${brand}" ${checked} ${disabled} class="h-4 w-4 rounded border-slate-300 text-maroon focus:ring-maroon">
                </td>
                <td class="py-3 px-4 font-bold text-slate-700">${brand}</td>
                <td class="py-3 px-4 text-center">
                    <button type="button" data-brand-add data-index="${idx}" value="${brand}" ${disabled} class="rounded-lg px-3 py-2 text-[10px] font-black uppercase tracking-widest ${buttonClass}">${label}</button>
                </td>
            </tr>`;
    }).join('');

    tbody.querySelectorAll('[data-brand-add]').forEach(button => {
        const idx = Number(button.dataset.index);
        const row = availableBrandDiscountBrands[idx];
        const brand = (row && row.brand) ? row.brand : button.value;
        button.addEventListener('click', () => addBrandDiscounts([brand]));
    });
}

function selectedBrandDiscountBrands() {
    return Array.from(document.querySelectorAll('[data-brand-select]:checked:not(:disabled)'))
        .map(input => {
            const idx = Number(input.dataset.index);
            const row = availableBrandDiscountBrands[idx];
            return (row && row.brand) ? row.brand : safeString(input.value).trim();
        })
        .filter(Boolean);
}

window.addSelectedBrandDiscounts = async function() {
    const brands = selectedBrandDiscountBrands();
    if (!brands.length) {
        setBrandDiscountModalStatus('Select at least one brand', 'error');
        return;
    }
    await addBrandDiscounts(brands);
};

async function addBrandDiscounts(brands) {
    const customerId = Number(currentCustomerHistoryId || 0);
    if (!customerId || !Array.isArray(brands) || !brands.length) return;

    setBrandDiscountModalStatus('Adding brand...', 'saving');
    try {
        const response = await fetch(CUSTOMER_ENDPOINTS.brandDiscountAdd(customerId), {
            method: 'POST',
            headers: {
                'Accept': 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': getCsrfToken()
            },
            body: JSON.stringify({ brands })
        });
        const body = await readCustomerActionJson(response, 'Unable to add brand discount.');
        currentBrandDiscountLoadId = null;
        await loadBrandDiscounts(customerId);
        await loadAvailableBrandDiscountBrands();
        toggleModal('brand-discount-modal', false);
        showSuccessModal('Brand Added', body.message || 'Brand discount added successfully.');
    } catch (error) {
        console.error('Brand discount add failed:', error);
        setBrandDiscountModalStatus(error.message || 'Add failed', 'error');
    }
}

function deleteBrandDiscount(brand, id = null) {
    const customerId = Number(currentCustomerHistoryId || 0);
    if (!customerId || (!safeString(brand).trim() && !id)) return;

    const label = safeString(brand).trim() || `Brand #${id}`;
    showConfirmModal(
        'Delete Brand Discount',
        `Delete the brand discount for ${label} on this customer only?`,
        async () => {
            try {
                const response = await fetch(CUSTOMER_ENDPOINTS.brandDiscountDelete(customerId), {
                    method: 'POST',
                    headers: {
                        'Accept': 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': getCsrfToken()
                    },
                    body: JSON.stringify({
                        id: id ? Number(id) : null,
                        brand
                    })
                });
                const body = await readCustomerActionJson(response, 'Unable to delete brand discount.');
                brandDiscounts = brandDiscounts.filter(row => {
                    if (id && Number(row.id) === Number(id)) return false;
                    return brandDiscountKey(row.brand) !== brandDiscountKey(brand);
                });
                renderBrandDiscounts();
                setDiscountStatus(brandDiscounts.length ? 'Saved automatically' : 'No brands yet', brandDiscounts.length ? 'saved' : 'idle');
                showSuccessModal('Brand Deleted', body.message || 'Brand discount deleted.');
            } catch (error) {
                console.error('Brand discount delete failed:', error);
                setDiscountStatus(error.message || 'Delete failed', 'error');
            }
        }
    );
}

function setCustomerNotesStatus(message, state = 'idle') {
    const status = document.getElementById('customer-notes-status');
    if (!status) return;
    status.textContent = message;
    status.classList.remove('text-slate-400', 'text-amber-600', 'text-emerald-600', 'text-red-600');
    const cls = state === 'saving' ? 'text-amber-600' : state === 'saved' ? 'text-emerald-600' : state === 'error' ? 'text-red-600' : 'text-slate-400';
    status.classList.add(cls);
}

async function loadCustomerNotes(customerId) {
    const textarea = document.getElementById('customer-notes-textarea');
    if (!textarea || !customerId) return;

    textarea.disabled = true;
    setCustomerNotesStatus('Loading...', 'saving');
    try {
        const response = await fetch(CUSTOMER_ENDPOINTS.notes(customerId), {
            headers: { 'Accept': 'application/json' }
        });
        const body = await response.json();
        if (!response.ok || !body.success) throw new Error(body.message || 'Unable to load customer notes.');

        const notes = safeString(body.notes);
        textarea.value = notes;
        textarea.dataset.loadedFor = String(customerId);
        currentCustomerNotesOriginal = notes;
        setCustomerNotesStatus('Saved', 'saved');
    } catch (error) {
        console.error('Error loading customer notes:', error);
        textarea.dataset.loadedFor = String(customerId);
        setCustomerNotesStatus('Load failed', 'error');
    } finally {
        textarea.disabled = false;
    }
}

window.saveCustomerNotes = async function() {
    const textarea = document.getElementById('customer-notes-textarea');
    const customerId = Number(currentCustomerHistoryId || 0);
    if (!textarea || !customerId || textarea.disabled) return;

    const loadedFor = Number(textarea.dataset.loadedFor || 0);
    if (loadedFor !== customerId) return;

    const notes = textarea.value;
    if (notes === currentCustomerNotesOriginal) {
        setCustomerNotesStatus('Saved', 'saved');
        return;
    }

    const requestNo = ++customerNotesSaveRequest;
    setCustomerNotesStatus('Saving...', 'saving');
    try {
        const response = await fetch(CUSTOMER_ENDPOINTS.notes(customerId), {
            method: 'POST',
            headers: {
                'Accept': 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': getCsrfToken()
            },
            body: JSON.stringify({ notes })
        });
        const body = await response.json();
        if (!response.ok || !body.success) throw new Error(body.message || 'Unable to save customer notes.');

        if (requestNo === customerNotesSaveRequest) {
            currentCustomerNotesOriginal = safeString(body.notes ?? notes);
            textarea.value = currentCustomerNotesOriginal;
            setCustomerNotesStatus('Saved automatically', 'saved');
        }
    } catch (error) {
        console.error('Error saving customer notes:', error);
        if (requestNo === customerNotesSaveRequest) setCustomerNotesStatus('Save failed', 'error');
    }
}

function customerHistoryDateValue(value) {
    const match = safeString(value).trim().match(/^\d{4}-\d{2}-\d{2}/);
    return match ? match[0] : '';
}

function resetCustomerHistoryDateRange() {
    const fromEl = document.getElementById('customer-history-from');
    const toEl = document.getElementById('customer-history-to');
    if (fromEl) fromEl.value = '';
    if (toEl) toEl.value = '';
}

window.applyCustomerHistoryDateRange = function() {
    const fromEl = document.getElementById('customer-history-from');
    const toEl = document.getElementById('customer-history-to');
    const from = safeString(fromEl?.value).trim();
    const to = safeString(toEl?.value).trim();

    if (from && to && from > to) {
        alert('The "From" date must be on or before the "To" date.');
        return;
    }

    const inRange = (value) => {
        const date = customerHistoryDateValue(value);
        if (!from && !to) return true;
        if (!date) return false;
        if (from && date < from) return false;
        if (to && date > to) return false;
        return true;
    };

    const purchases = (window._purchaseHistoryData || []).filter(row => inRange(row.date));
    const ledgerRows = (ledgerData || []).filter(row => inRange(row.date));

    renderPurchaseHistory(purchases);
    renderLedger(ledgerRows);
    filterPurchaseSearch();
    filterLedgerSearch();
};

function renderPurchaseHistory(data) {
    const tbody = document.getElementById('purchase-history-tbody');
    if (!tbody) return;
    const items = data || window._purchaseHistoryData || [];
    if (items.length === 0) {
        tbody.innerHTML = '<tr><td colspan="12" class="py-8 text-center text-slate-300 italic">No Sales Order purchase history found.</td></tr>';
        const totalEl = document.getElementById('purchase-total-amount');
        if (totalEl) totalEl.textContent = '0.00';
        return;
    }

    tbody.innerHTML = items.map(h => {
        const discountText = Number(h.additional_discount || 0) > 0
            ? `${Number(h.disc || 0).toFixed(2)}% + ${Number(h.additional_discount || 0).toFixed(2)}%`
            : `${Number(h.disc || 0).toFixed(2)}%`;
        return `
        <tr data-purchase-row>
            <td class="py-3 px-4 font-bold text-maroon">${escapeHtml(h.order_no || h.onhand || '---')}</td>
            <td class="py-3 px-4 whitespace-nowrap">${escapeHtml(h.date || '---')}</td>
            <td class="py-3 px-4 font-bold">${escapeHtml(h.inv || '---')}</td>
            <td class="py-3 px-4">${escapeHtml(h.code || '---')}</td>
            <td class="py-3 px-4">${escapeHtml(h.desc || '---')}</td>
            <td class="py-3 px-4 text-center">${Number(h.qty || 0)}</td>
            <td class="py-3 px-4 text-center">${Number(h.qplus || 0)}</td>
            <td class="py-3 px-4">${escapeHtml(h.unit || 'PCS')}</td>
            <td class="py-3 px-4 text-right">${formatMoney(h.price)}</td>
            <td class="py-3 px-4 text-center whitespace-nowrap">${escapeHtml(discountText)}</td>
            <td class="py-3 px-4 text-right font-bold">${formatMoney(h.total)}</td>
            <td class="py-3 px-4 text-slate-500">${escapeHtml(h.particulars || '---')}</td>
        </tr>`;
    }).join('');

    const totalEl = document.getElementById('purchase-total-amount');
    if (totalEl) totalEl.textContent = formatMoney(items.reduce((s, x) => s + Number(x.total || 0), 0));
}

function renderLedger(data = ledgerData) {
    const tbody = document.getElementById('ledger-tbody');
    if (!tbody) return;
    const rows = Array.isArray(data) ? data : [];
    if (!rows.length) {
        tbody.innerHTML = '<tr><td colspan="7" class="py-8 text-center text-slate-300 italic">No invoice/payment history found for this customer.</td></tr>';
    } else {
        tbody.innerHTML = rows.map(l => {
            const payments = safeString(l.payment_numbers).trim();
            const latestPayment = safeString(l.latest_payment_date).trim();
            const settlementParts = [];
            if (payments) settlementParts.push(`Payment: ${payments}`);
            if (Number(l.return_amount || 0) > 0) settlementParts.push(`Returns: ${formatMoney(l.return_amount)}`);
            if (Number(l.adjustment || 0) > Number(l.return_amount || 0) + 0.005) settlementParts.push(`Adjustment: ${formatMoney(l.adjustment)}`);
            if (latestPayment) settlementParts.push(`Last Paid: ${latestPayment}`);
            const settlementText = settlementParts.length ? settlementParts.join(' • ') : 'No payment posted';
            return `
            <tr data-ledger-row>
                <td class="py-3 px-4 whitespace-nowrap">${escapeHtml(l.date || '---')}</td>
                <td class="py-3 px-4 font-black text-maroon">${escapeHtml(l.invoice_no || l.code || '---')}</td>
                <td class="py-3 px-4">${escapeHtml(l.module || 'Sales Invoice')}</td>
                <td class="py-3 px-4">
                    <div class="flex items-center gap-2 flex-wrap">${paymentStatusBadge(l.payment_status || l.title)}
                        <button type="button" onclick="window.openCustomerInvoiceLedger(${Number(l.sales_order_id || 0)})" class="px-2 py-1 rounded-lg bg-maroon text-white text-[8px] font-black uppercase tracking-widest hover:bg-maroon-800">View Ledger</button>
                    </div>
                    <div class="mt-1 text-[9px] font-semibold text-slate-400">${escapeHtml(settlementText)}</div>
                </td>
                <td class="py-3 px-4 text-right text-red-600 font-bold">${formatMoney(l.debit)}</td>
                <td class="py-3 px-4 text-right text-emerald-600 font-bold">${formatMoney(l.credit)}</td>
                <td class="py-3 px-4 text-right font-black ${Number(l.balance || 0) > 0.005 ? 'text-red-600' : 'text-emerald-700'}">${formatMoney(l.balance)}</td>
            </tr>`;
        }).join('');
    }

    const totalDebit = rows.reduce((s, x) => s + Number(x.debit || 0), 0);
    const totalCredit = rows.reduce((s, x) => s + Number(x.credit || 0), 0);
    const totalBalance = rows.reduce((s, x) => s + Number(x.balance || 0), 0);

    const debitEl = document.getElementById('ledger-total-debit');
    const creditEl = document.getElementById('ledger-total-credit');
    const balanceEl = document.getElementById('ledger-total-balance');
    if (debitEl) debitEl.textContent = formatMoney(totalDebit);
    if (creditEl) creditEl.textContent = formatMoney(totalCredit);
    if (balanceEl) balanceEl.textContent = formatMoney(totalBalance);
}

function ensureCustomerInvoiceLedgerModal() {
    let modal = document.getElementById('customer-invoice-ledger-modal');
    if (modal) return modal;

    modal = document.createElement('div');
    modal.id = 'customer-invoice-ledger-modal';
    modal.className = 'fixed inset-0 z-[1200] hidden items-center justify-center p-4';
    modal.innerHTML = `
        <div onclick="window.closeCustomerInvoiceLedger()" class="absolute inset-0 bg-slate-950/65 backdrop-blur-sm"></div>
        <div class="relative flex max-h-[92vh] w-full max-w-[1500px] flex-col overflow-hidden rounded-2xl bg-white shadow-2xl modal-animate-in">
            <div class="bg-maroon p-5 text-white flex flex-wrap items-center gap-4">
                <div class="min-w-0 flex-1"><p class="text-[9px] font-black uppercase tracking-[0.24em] text-gold">Customer Payment History</p><h3 id="customer-ledger-detail-invoice" class="mt-1 text-lg font-black">---</h3></div>
                <div class="rounded-xl bg-white/10 px-4 py-2"><div class="text-[8px] font-black uppercase text-white/50">Invoice Date</div><div id="customer-ledger-detail-date" class="text-xs font-black">---</div></div>
                <div class="rounded-xl bg-white/10 px-4 py-2"><div class="text-[8px] font-black uppercase text-white/50">Status</div><div id="customer-ledger-detail-status" class="text-xs font-black text-gold">---</div></div>
                <div class="rounded-xl bg-white/10 px-4 py-2 text-right"><div class="text-[8px] font-black uppercase text-white/50">Balance</div><div id="customer-ledger-detail-balance" class="text-base font-black text-gold">0.00</div></div>
                <button type="button" onclick="window.closeCustomerInvoiceLedger()" class="text-white/60 hover:text-white"><i data-lucide="x" class="w-5 h-5"></i></button>
            </div>
            <div class="p-4 overflow-auto custom-scrollbar">
                <div class="mb-3 grid grid-cols-2 md:grid-cols-4 gap-3">
                    <div class="rounded-xl border border-slate-100 bg-slate-50 p-3"><div class="text-[8px] font-black uppercase text-slate-400">Invoice Amount</div><div id="customer-ledger-detail-amount" class="mt-1 text-sm font-black text-slate-700">0.00</div></div>
                    <div class="rounded-xl border border-slate-100 bg-slate-50 p-3"><div class="text-[8px] font-black uppercase text-slate-400">Paid Amount</div><div id="customer-ledger-detail-paid" class="mt-1 text-sm font-black text-emerald-700">0.00</div></div>
                    <div class="rounded-xl border border-slate-100 bg-slate-50 p-3"><div class="text-[8px] font-black uppercase text-slate-400">Returns</div><div id="customer-ledger-detail-return" class="mt-1 text-sm font-black text-amber-700">0.00</div></div>
                    <div class="rounded-xl border border-slate-100 bg-slate-50 p-3"><div class="text-[8px] font-black uppercase text-slate-400">Adjustment</div><div id="customer-ledger-detail-adjustment" class="mt-1 text-sm font-black text-slate-700">0.00</div></div>
                </div>
                <div class="overflow-auto rounded-xl border border-slate-100">
                    <table class="w-full min-w-[1200px] text-left text-[10px]">
                        <thead class="sticky top-0 z-10 bg-slate-50 text-slate-400 uppercase tracking-wider"><tr><th class="p-3">Invoice No.</th><th class="p-3">Product Code</th><th class="p-3">Part Number</th><th class="p-3">Transaction</th><th class="p-3">Transaction No.</th><th class="p-3 text-right">Debit</th><th class="p-3 text-right">Credit</th><th class="p-3">Remarks</th><th class="p-3">Date</th></tr></thead>
                        <tbody id="customer-invoice-ledger-detail-tbody" class="divide-y divide-slate-100"></tbody>
                    </table>
                </div>
            </div>
        </div>`;
    document.body.appendChild(modal);
    if (typeof lucide !== 'undefined') lucide.createIcons();
    return modal;
}

window.openCustomerInvoiceLedger = async function(salesOrderId) {
    const customerId = Number(currentCustomerHistoryId || 0);
    const orderId = Number(salesOrderId || 0);
    if (!customerId || !orderId) return;

    const modal = ensureCustomerInvoiceLedgerModal();
    const tbody = document.getElementById('customer-invoice-ledger-detail-tbody');
    if (tbody) tbody.innerHTML = '<tr><td colspan="9" class="p-8 text-center text-slate-400 font-bold">Loading ledger movements...</td></tr>';
    modal.classList.remove('hidden');
    modal.classList.add('flex');

    try {
        const response = await fetch(CUSTOMER_ENDPOINTS.paymentHistoryDetail(customerId, orderId), { headers: { 'Accept': 'application/json' } });
        const data = await response.json();
        if (!response.ok || !data.success) throw new Error(data.message || 'Unable to load invoice ledger.');
        const inv = data.invoice || {};
        document.getElementById('customer-ledger-detail-invoice').textContent = inv.invoice_no || '---';
        document.getElementById('customer-ledger-detail-date').textContent = inv.invoice_date || '---';
        document.getElementById('customer-ledger-detail-status').textContent = inv.payment_status || '---';
        document.getElementById('customer-ledger-detail-balance').textContent = formatMoney(inv.balance);
        document.getElementById('customer-ledger-detail-amount').textContent = formatMoney(inv.invoice_amount);
        document.getElementById('customer-ledger-detail-paid').textContent = formatMoney(inv.paid_amount);
        document.getElementById('customer-ledger-detail-return').textContent = formatMoney(inv.return_amount);
        document.getElementById('customer-ledger-detail-adjustment').textContent = formatMoney(inv.adjustment);

        const rows = Array.isArray(data.ledger) ? data.ledger : [];
        if (tbody) tbody.innerHTML = rows.length ? rows.map(row => {
            const paidRow = safeString(row.transaction).toUpperCase() === 'PAID';
            return `<tr class="${paidRow ? 'bg-emerald-50/60' : ''}"><td class="p-3 font-black text-maroon">${escapeHtml(row.invoice_no || '---')}</td><td class="p-3 font-black text-maroon">${escapeHtml(row.product_code || '---')}</td><td class="p-3 font-bold text-slate-600">${escapeHtml(row.part_number || '---')}</td><td class="p-3 font-black">${escapeHtml(row.transaction || '---')}</td><td class="p-3 font-bold">${escapeHtml(row.transaction_no || '---')}</td><td class="p-3 text-right font-bold">${Number(row.debit || 0) ? formatMoney(row.debit) : '—'}</td><td class="p-3 text-right font-black text-emerald-700">${Number(row.credit || 0) ? formatMoney(row.credit) : '—'}</td><td class="p-3 text-slate-500">${escapeHtml(row.remarks || '')}</td><td class="p-3 font-bold text-slate-500 whitespace-nowrap">${escapeHtml(row.date || '---')}</td></tr>`;
        }).join('') : '<tr><td colspan="9" class="p-8 text-center text-slate-400 font-bold">No ledger movements found.</td></tr>';
    } catch (error) {
        if (tbody) tbody.innerHTML = `<tr><td colspan="9" class="p-8 text-center text-red-500 font-bold">${escapeHtml(error.message || 'Failed to load ledger.')}</td></tr>`;
    }
}

window.closeCustomerInvoiceLedger = function() {
    const modal = document.getElementById('customer-invoice-ledger-modal');
    if (!modal) return;
    modal.classList.add('hidden');
    modal.classList.remove('flex');
}

window.filterPurchaseSearch = function() {
    const filters = [
        'purchase-search-onhand', 'purchase-search-date', 'purchase-search-inv', 'purchase-search-code',
        'purchase-search-desc', 'purchase-search-qty', 'purchase-search-qplus', 'purchase-search-unit',
        'purchase-search-price', 'purchase-search-disc', 'purchase-search-total', 'purchase-search-part'
    ].map(id => safeString(document.getElementById(id)?.value).trim().toLowerCase());

    const rows = Array.from(document.querySelectorAll('#purchase-history-tbody tr[data-purchase-row]'));
    rows.forEach(row => {
        const cells = Array.from(row.children);
        const show = filters.every((filter, index) => !filter || safeString(cells[index]?.textContent).toLowerCase().includes(filter));
        row.style.display = show ? '' : 'none';
    });
}

window.filterLedgerSearch = function() {
    const filters = [
        'ledger-search-date', 'ledger-search-code', 'ledger-search-module', 'ledger-search-title',
        'ledger-search-debit', 'ledger-search-credit', 'ledger-search-balance'
    ].map(id => safeString(document.getElementById(id)?.value).trim().toLowerCase());

    const rows = Array.from(document.querySelectorAll('#ledger-tbody tr[data-ledger-row]'));
    rows.forEach(row => {
        const cells = Array.from(row.children);
        const show = filters.every((filter, index) => !filter || safeString(cells[index]?.textContent).toLowerCase().includes(filter));
        row.style.display = show ? '' : 'none';
    });
}

function renderPagination() {
    const tablePagination = document.getElementById('customer-table-pagination');
    const cardPagination = document.getElementById('customer-card-pagination');
    const target = currentView === 'table' ? tablePagination : cardPagination;
    const other = currentView === 'table' ? cardPagination : tablePagination;
    if (other) other.innerHTML = '';

    if (!target) return;
    if (!pagination || pagination.last_page <= 1) {
        target.innerHTML = pagination && pagination.total > 0
            ? '<div class="text-[11px] text-slate-400 text-center py-2">Showing all ' + pagination.total + ' entries</div>'
            : '';
        return;
    }

    const p = pagination;
    let html = '<div class="flex items-center justify-between flex-wrap gap-3">';
    html += '<div class="text-[11px] text-slate-500">Page ' + p.current_page + ' of ' + p.last_page + ' (Showing ' + p.from + ' to ' + p.to + ' of ' + p.total + ' entries)</div>';
    html += '<div class="flex items-center space-x-1">';

    html += '<button onclick="goToPage(1)" class="px-2 py-1 text-[10px] rounded-lg ' + (p.current_page === 1 ? 'text-slate-300 cursor-default' : 'text-slate-600 hover:bg-slate-100') + ' font-bold" ' + (p.current_page === 1 ? 'disabled' : '') + '>&laquo;</button>';
    html += '<button onclick="goToPage(' + (p.current_page - 1) + ')" class="px-2 py-1 text-[10px] rounded-lg ' + (p.current_page === 1 ? 'text-slate-300 cursor-default' : 'text-slate-600 hover:bg-slate-100') + ' font-bold" ' + (p.current_page === 1 ? 'disabled' : '') + '>&lsaquo;</button>';

    const range = 2;
    let start = Math.max(1, p.current_page - range);
    let end = Math.min(p.last_page, p.current_page + range);
    if (start > 1) { html += '<button onclick="goToPage(1)" class="px-2 py-1 text-[10px] font-bold rounded-lg text-slate-600 hover:bg-slate-100">1</button>'; if (start > 2) html += '<span class="px-1 text-slate-300">...</span>'; }
    for (let i = start; i <= end; i++) {
        html += '<button onclick="goToPage(' + i + ')" class="px-2.5 py-1 text-[10px] font-bold rounded-lg ' + (i === p.current_page ? 'bg-maroon text-white' : 'text-slate-600 hover:bg-slate-100') + '">' + i + '</button>';
    }
    if (end < p.last_page) { if (end < p.last_page - 1) html += '<span class="px-1 text-slate-300">...</span>'; html += '<button onclick="goToPage(' + p.last_page + ')" class="px-2 py-1 text-[10px] font-bold rounded-lg text-slate-600 hover:bg-slate-100">' + p.last_page + '</button>'; }

    html += '<button onclick="goToPage(' + (p.current_page + 1) + ')" class="px-2 py-1 text-[10px] rounded-lg ' + (p.current_page === p.last_page ? 'text-slate-300 cursor-default' : 'text-slate-600 hover:bg-slate-100') + ' font-bold" ' + (p.current_page === p.last_page ? 'disabled' : '') + '>&rsaquo;</button>';
    html += '<button onclick="goToPage(' + p.last_page + ')" class="px-2 py-1 text-[10px] rounded-lg ' + (p.current_page === p.last_page ? 'text-slate-300 cursor-default' : 'text-slate-600 hover:bg-slate-100') + ' font-bold" ' + (p.current_page === p.last_page ? 'disabled' : '') + '>&raquo;</button>';

    html += '</div></div>';
    target.innerHTML = html;
}

function debounce(func, wait) {
    let timeout;
    return function executedFunction(...args) {
        const later = () => {
            clearTimeout(timeout);
            func(...args);
        };
        clearTimeout(timeout);
        timeout = setTimeout(later, wait);
    };
}

const debouncedFilterColumnSearch = debounce(function() {
    searchValues = {};
    const name = document.getElementById('col-search-name')?.value || '';
    const portalAccount = document.getElementById('col-search-portal-account')?.value || '';
    const contact = document.getElementById('col-search-contact')?.value || '';
    const person = document.getElementById('col-search-person')?.value || '';
    const address = document.getElementById('col-search-address')?.value || '';
    if (name) searchValues['name'] = name;
    if (portalAccount) searchValues['portal_account'] = portalAccount;
    if (contact) searchValues['contact_number'] = contact;
    if (person) searchValues['contact_person'] = person;
    if (address) searchValues['address'] = address;
    currentPage = 1;
    fetchCustomers(1);
}, 300);

window.filterColumnSearch = function() {
    debouncedFilterColumnSearch();
};

const debouncedFilterMainSearch = debounce(function() {
    generalSearch = document.getElementById('main-search-input')?.value || '';
    currentPage = 1;
    fetchCustomers(1);
}, 300);

window.filterMainSearch = function() {
    debouncedFilterMainSearch();
};

// W68_GLOBAL_SOA_AUTO_JS_20260918
function setSoaAutoError(message = '') {
    const box = document.getElementById('soa-auto-error');
    if (!box) return;
    box.textContent = message;
    box.classList.toggle('hidden', !message);
}

function updateSoaAutoExample() {
    const el = document.getElementById('soa-auto-example');
    if (!el) return;

    const enabled = Boolean(document.getElementById('soa-auto-enabled')?.checked);
    const rawValue = document.getElementById('soa-auto-lead-value')?.value || '';
    const unit = document.getElementById('soa-auto-lead-unit')?.value || '';
    const value = Number(rawValue || 0);

    if (!enabled || !value || !unit) {
        el.textContent = 'Enable SOA(AUTO) and enter a lead time. The same setting will apply to every linked customer account, while each finalized invoice uses its own Sales Order Terms.';
        return;
    }

    if (unit === 'days') {
        const sampleTerms = 130;
        const sendAge = sampleTerms - value;
        el.textContent = sendAge >= 0
            ? `Example: an invoice with ${sampleTerms}-day Terms and ${value} day(s) before due receives its own SOA at invoice age ${sendAge} day(s).`
            : `The lead time is longer than ${sampleTerms} days, so an invoice with ${sampleTerms}-day Terms becomes eligible as soon as the finalized unpaid invoice is seen.`;
        return;
    }

    el.textContent = `The same ${value} ${unit} lead time is calculated backward from each finalized invoice's own due date.`;
}

window.openSoaAutoModal = async function() {
    setSoaAutoError('');
    const saveButton = document.getElementById('soa-auto-save-btn');
    if (saveButton) saveButton.disabled = true;

    document.getElementById('soa-auto-linked-count').textContent = '—';
    document.getElementById('soa-auto-email-count').textContent = '—';
    document.getElementById('soa-auto-terms-count').textContent = '—';
    document.getElementById('soa-auto-last-sent').textContent = '—';
    document.getElementById('soa-auto-mail-status').textContent = 'Checking...';

    toggleModal('customer-soa-auto-modal', true);

    try {
        const response = await fetch(CUSTOMER_ENDPOINTS.soaAutoStatus, { headers: { 'Accept': 'application/json' } });
        const body = await response.json().catch(() => ({}));
        if (!response.ok || !body.success) throw new Error(body.message || 'Unable to load global SOA(AUTO) configuration.');

        const scope = body.scope || {};
        const config = body.configuration || {};
        const mail = body.mail || {};

        document.getElementById('soa-auto-linked-count').textContent = Number(scope.linked_customer_count || 0).toLocaleString();
        document.getElementById('soa-auto-email-count').textContent = Number(scope.valid_email_count || 0).toLocaleString();
        document.getElementById('soa-auto-terms-count').textContent = Number(scope.numeric_terms_count || 0).toLocaleString();
        document.getElementById('soa-auto-enabled').checked = Boolean(config.enabled);
        document.getElementById('soa-auto-lead-value').value = config.lead_value ?? '';
        document.getElementById('soa-auto-lead-unit').value = config.lead_unit ?? '';
        document.getElementById('soa-auto-last-sent').textContent = config.last_sent_at || 'Never';
        document.getElementById('soa-auto-mail-status').textContent = mail.ready
            ? `Ready (${mail.mailer || 'mailer'})`
            : `Not ready (${mail.mailer || 'log'}). Configure production SMTP.`;

        if (!body.storage_ready) {
            setSoaAutoError('SOA(AUTO) database schema needs the global migration. Run php artisan migrate --force.');
        } else if (config.last_error) {
            setSoaAutoError(config.last_error);
        }

        if (saveButton) saveButton.disabled = !body.storage_ready;
        updateSoaAutoExample();
    } catch (error) {
        setSoaAutoError(error.message || 'Unable to load global SOA(AUTO) configuration.');
        if (saveButton) saveButton.disabled = true;
    }

    if (typeof lucide !== 'undefined') lucide.createIcons();
};

window.closeSoaAutoModal = function() {
    toggleModal('customer-soa-auto-modal', false);
};

window.saveSoaAutoConfiguration = async function() {
    const enabled = Boolean(document.getElementById('soa-auto-enabled')?.checked);
    const rawLeadValue = document.getElementById('soa-auto-lead-value')?.value || '';
    const leadUnit = document.getElementById('soa-auto-lead-unit')?.value || '';
    const saveButton = document.getElementById('soa-auto-save-btn');

    if (enabled && (!rawLeadValue || Number(rawLeadValue) < 1 || !leadUnit)) {
        setSoaAutoError('When SOA(AUTO) is enabled, enter the lead amount and select Minutes, Days, or Months.');
        return;
    }

    setSoaAutoError('');
    if (saveButton) saveButton.disabled = true;

    try {
        const response = await fetch(CUSTOMER_ENDPOINTS.soaAutoSave, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': getCsrfToken()
            },
            body: JSON.stringify({
                enabled,
                lead_value: enabled ? Number(rawLeadValue) : null,
                lead_unit: enabled ? leadUnit : null
            })
        });

        const body = await response.json().catch(() => ({}));
        if (!response.ok || !body.success) {
            const validation = body.errors ? Object.values(body.errors).flat().join(' ') : '';
            throw new Error(validation || body.message || 'Unable to save global SOA(AUTO) configuration.');
        }

        showSuccessModal('SOA(AUTO) Saved', body.message || 'Global Statement of Account configuration has been saved.');
        closeSoaAutoModal();
    } catch (error) {
        setSoaAutoError(error.message || 'Unable to save global SOA(AUTO) configuration.');
    } finally {
        if (saveButton) saveButton.disabled = false;
    }
};

document.addEventListener('input', function(event) {
    if (event.target?.id === 'soa-auto-lead-value') updateSoaAutoExample();
});
document.addEventListener('change', function(event) {
    if (['soa-auto-enabled', 'soa-auto-lead-unit'].includes(event.target?.id)) updateSoaAutoExample();
});