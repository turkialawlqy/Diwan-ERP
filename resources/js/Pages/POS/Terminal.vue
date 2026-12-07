<script setup>
import { taxRate } from '@/utils/tax';
import { ref, computed, onMounted, onBeforeUnmount, nextTick, watch } from 'vue';
import axios from 'axios';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import BrandLogo from '../../Components/BrandLogo.vue';
import QRCode from 'qrcode';
import {
    MagnifyingGlassIcon,
    PlusIcon,
    MinusIcon,
    TrashIcon,
    CheckCircleIcon,
    PrinterIcon,
    XMarkIcon,
    ArrowLeftOnRectangleIcon,
    CreditCardIcon,
    BanknotesIcon,
    CubeIcon,
    ArrowPathIcon,
    ShieldCheckIcon,
    ArrowsPointingOutIcon,
    DocumentCheckIcon,
    UserIcon,
} from '@heroicons/vue/24/outline';
import { timeZone } from '@/utils/format';
import { useI18n } from 'vue-i18n';
import { pos as posStore, uuid, localIso } from '@/utils/posOffline';

const { t } = useI18n();

const props = defineProps({
    boxes: { type: Array, default: () => [] },
    session: Object,
    products: Array,
    categories: Array,
    customers: Array,
    allowCredit: { type: Boolean, default: false },
    company: Object,
});

const page = usePage();
const barcodeInput = ref(null);
const searchQuery = ref('');
const selectedCategoryId = ref('all');
// «عميل نقدي» unless the cashier picks one: a credit sale must never fall on a customer by accident.
const selectedCustomerId = ref(null);
const selectedCustomer = computed(() => props.customers?.find((c) => c.id === selectedCustomerId.value) || null);

// Cart State
const cart = ref([]);
const isCashModalOpen = ref(false);
const isCloseSessionModalOpen = ref(false);
const isReceiptModalOpen = ref(false);
const tenderAmount = ref(0);
const latestOrder = ref(null);
const receiptQrUrl = ref('');

// Products are searched on the server (the catalogue can hold millions of items);
// the page only ever keeps one bounded result set.
const store = posStore(String(page.props.auth?.user?.id ?? 0));
const products = ref(props.products || []);
const isSearching = ref(false);
let searchTimer = null;
let searchSeq = 0;

const fetchProducts = async (params = {}) => {
    const seq = ++searchSeq;
    isSearching.value = true;
    const q = params.q !== undefined ? params.q : (searchQuery.value.trim() || undefined);
    const categoryId = selectedCategoryId.value !== 'all' ? selectedCategoryId.value : undefined;
    try {
        const { data } = await axios.get(route('pos.products.search'), { params: { q, category_id: categoryId, ...params } });
        if (seq === searchSeq) products.value = data.data;
        store.cacheProducts(data.data).catch(() => {});
        return data.data;
    } catch (e) {
        // No connection: search what this till has seen so far.
        if (e.response) throw e;
        const found = await store.searchProducts(params.exact ? '' : q, params.category_id === undefined ? categoryId : params.category_id).catch(() => []);
        const exact = params.exact ? found.filter((p) => String(p.barcode) === String(q) || String(p.sku).toLowerCase() === String(q).toLowerCase()) : found;
        if (seq === searchSeq) products.value = exact;
        return exact;
    } finally {
        if (seq === searchSeq) isSearching.value = false;
    }
};

watch([searchQuery, selectedCategoryId], () => {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(() => fetchProducts(), 250);
});

const filteredProducts = computed(() => products.value);

// Cart Calculations
const cartSubtotal = computed(() => {
    return cart.value.reduce((acc, item) => acc + (item.quantity * item.unit_price), 0);
});

const cartTax = computed(() => {
    return cartSubtotal.value * taxRate() / 100;
});

const cartTotal = computed(() => {
    return cartSubtotal.value + cartTax.value;
});

const changeDue = computed(() => {
    return Math.max(0, tenderAmount.value - cartTotal.value);
});

// Add product to cart
const selectedIdx = ref(-1); // the cart line the keyboard +/-/Delete act on (the last one touched)

const addToCart = (product, qty = 1) => {
    const existing = cart.value.find(item => item.product_id === product.id);
    if (existing) {
        existing.quantity += qty;
        selectedIdx.value = cart.value.indexOf(existing);
    } else {
        cart.value.push({
            product_id: product.id,
            item_name: product.name_ar,
            unit_price: Number(product.selling_price) || 0,
            quantity: qty,
            tax_rate: taxRate(),
            discount: 0,
        });
        selectedIdx.value = cart.value.length - 1;
    }
};

// Barcode Scan / Enter handler
const handleBarcodeEnter = async () => {
    let query = searchQuery.value.trim();
    if (!query) return;

    // «5*barcode»: sell five of it at once.
    let qty = 1;
    const times = query.match(/^(\d+(?:\.\d+)?)\s*[*×xX]\s*(.+)$/);
    if (times && Number(times[1]) > 0) {
        qty = Number(times[1]);
        query = times[2].trim();
    }

    const isExact = (p) => (p.barcode && p.barcode === query) || (p.sku && p.sku.toLowerCase() === query.toLowerCase());
    let matched = products.value.find(isExact);

    if (!matched) {
        clearTimeout(searchTimer);
        const results = await fetchProducts({ q: query, exact: 1, category_id: undefined });
        matched = results.find(isExact);
    }

    if (matched) {
        addToCart(matched, qty);
        searchQuery.value = '';
    }
};

const updateQty = (index, delta) => {
    cart.value[index].quantity += delta;
    selectedIdx.value = index;
    if (cart.value[index].quantity <= 0) {
        cart.value.splice(index, 1);
        selectedIdx.value = Math.min(index, cart.value.length - 1);
    }
};

// Typing a quantity straight into the cart line.
const setQty = (index, value) => {
    const q = Number(String(value).replace(/[^\d.]/g, ''));
    if (q > 0) cart.value[index].quantity = q;
    selectedIdx.value = index;
};

const removeFromCart = (index) => {
    cart.value.splice(index, 1);
    selectedIdx.value = Math.min(index, cart.value.length - 1);
};

const clearCart = () => {
    cart.value = [];
    selectedIdx.value = -1;
};

// Keyboard: + / - change the selected line, ↑ / ↓ move between lines, Delete removes it.
// While the search box holds text the keys type normally; in any other field they are left alone.
const onKey = (e) => {
    const t = e.target;
    const inBarcode = t === barcodeInput.value;
    const inField = !inBarcode && ['INPUT', 'TEXTAREA', 'SELECT'].includes(t?.tagName);
    if (inField || e.ctrlKey || e.metaKey || e.altKey || !cart.value.length) return;
    if (inBarcode && searchQuery.value !== '') return;

    const i = selectedIdx.value >= 0 && selectedIdx.value < cart.value.length ? selectedIdx.value : cart.value.length - 1;
    if (e.key === '+' || e.key === '=') { e.preventDefault(); updateQty(i, 1); }
    else if (e.key === '-' || e.key === '_') { e.preventDefault(); updateQty(i, -1); }
    else if (e.key === 'Delete') { e.preventDefault(); removeFromCart(i); }
    else if (e.key === 'ArrowUp') { e.preventDefault(); selectedIdx.value = Math.max(0, i - 1); }
    else if (e.key === 'ArrowDown') { e.preventDefault(); selectedIdx.value = Math.min(cart.value.length - 1, i + 1); }
};


// Quick Tender Buttons (+10, +50, +100, +500)
const addTender = (val) => {
    tenderAmount.value = (Number(tenderAmount.value) || 0) + val;
};

const setExactTender = () => {
    tenderAmount.value = Math.ceil(cartTotal.value);
};

// Checkout
const openCashCheckout = () => {
    if (cart.value.length === 0) return;
    tenderAmount.value = Math.ceil(cartTotal.value);
    isCashModalOpen.value = true;
};

// Split tender: part cash, part card.
const isSplitModalOpen = ref(false);
const splitCard = ref(0);
const splitCash = ref(0);
const openSplitCheckout = () => {
    if (cart.value.length === 0) return;
    splitCard.value = 0;
    splitCash.value = Math.ceil(cartTotal.value);
    isSplitModalOpen.value = true;
};
// Credit sale («بيع آجل»): a named customer, an optional down payment in cash, the rest on his account.
const isCreditModalOpen = ref(false);
const downPayment = ref(0);
const creditRemaining = computed(() => Math.max(0, Math.round((cartTotal.value - (Number(downPayment.value) || 0)) * 100) / 100));
const balanceAfter = computed(() => Number(selectedCustomer.value?.current_balance || 0) + creditRemaining.value);
const overLimit = computed(() => {
    const limit = Number(selectedCustomer.value?.credit_limit || 0);
    return limit > 0 && balanceAfter.value > limit + 0.005;
});
const openCreditCheckout = () => {
    if (cart.value.length === 0) return;
    downPayment.value = 0;
    isCreditModalOpen.value = true;
};
const submitCredit = () => submitOrder('credit', Number(downPayment.value) || 0);

const submitSplit = () => submitOrder('multiple', (Number(splitCash.value) || 0) + (Number(splitCard.value) || 0), { cash_amount: Number(splitCash.value) || 0, card_amount: Number(splitCard.value) || 0 });

// A refused sale (validation or posting rule: a drawer box of another branch, a credit limit...) is shown, never silent.
const saleError = ref('');

// Offline: a sale made with no connection is kept on this device, with its own id, and sent when the link returns.
const online = ref(typeof navigator === 'undefined' ? true : navigator.onLine);
const queued = ref([]);
const syncing = ref(false);
const sending = ref(false);
const showQueue = ref(false);
const pendingCount = computed(() => queued.value.filter((q) => !q.rejected).length);
const rejectedList = computed(() => queued.value.filter((q) => q.rejected));
const refreshQueue = async () => { queued.value = await store.queue().catch(() => []); };

const firstError = (response) => {
    const errors = response?.data?.errors;
    if (errors) return Object.values(errors)[0]?.[0] || '';
    if (response?.status === 419 || response?.status === 401) return t('pos_offline.signed_out');
    return response?.data?.message || t('pos_offline.refused');
};

const finishSale = (ord) => {
    isCashModalOpen.value = false;
    isSplitModalOpen.value = false;
    isCreditModalOpen.value = false;
    if (ord) {
        latestOrder.value = ord;
        receiptQrUrl.value = '';
        generateReceiptQr(ord.zatca_qr);
        isReceiptModalOpen.value = true;
    }
    clearCart();
};

// The receipt of a sale kept on this device: the same figures the server will compute, a temporary number, no ZATCA QR yet.
const localReceipt = (payload) => {
    const rate = taxRate();
    const items = payload.items.map((i, n) => {
        const net = Math.round((i.quantity * i.unit_price - (i.discount || 0)) * 100) / 100;
        const tax = Math.round(net * rate) / 100;
        return { id: n, item_name: i.item_name, quantity: i.quantity, unit_price: i.unit_price, total: Math.round((net + tax) * 100) / 100 };
    });
    const subtotal = Math.round(payload.items.reduce((a, i) => a + i.quantity * i.unit_price - (i.discount || 0), 0) * 100) / 100;
    const tax = Math.round(subtotal * rate) / 100;
    const total = Math.round((subtotal + tax) * 100) / 100;
    const paid = Number(payload.paid_amount) || 0;
    return {
        offline: true, order_number: `OFF-${payload.client_uuid.slice(0, 6).toUpperCase()}`, created_at: payload.sold_at,
        items, subtotal, tax_amount: tax, total, paid_amount: paid, change_amount: Math.max(0, Math.round((paid - total) * 100) / 100),
        payment_method: payload.payment_method, customer: selectedCustomer.value ? { name: selectedCustomer.value.name } : null, zatca_qr: null,
    };
};

const keepOffline = async (payload) => {
    payload.sold_at = payload.sold_at || localIso();
    const receipt = localReceipt(payload);
    await store.add({ client_uuid: payload.client_uuid, payload, receipt, created_at: payload.sold_at });
    await refreshQueue();
    finishSale(receipt);
};

const submitOrder = async (paymentMethod, paid, tender = {}) => {
    if (cart.value.length === 0 || sending.value) return;
    saleError.value = '';
    const payload = {
        client_uuid: uuid(), session_id: props.session.id, customer_id: selectedCustomerId.value, payment_method: paymentMethod,
        paid_amount: paid, ...tender, discount: 0, items: JSON.parse(JSON.stringify(cart.value)),
    };
    if (!online.value) return keepOffline(payload);

    sending.value = true;
    try {
        const { data } = await axios.post(route('pos.order.sync'), payload);
        finishSale(data.order);
        // The customer's balance moved, and the credit limit check uses it.
        if (payload.customer_id) router.reload({ only: ['customers'], preserveScroll: true, preserveState: true });
    } catch (e) {
        if (e.response) saleError.value = firstError(e.response);
        else { online.value = false; await keepOffline(payload); } // the link dropped: keep the sale, it is sent with the same id
    } finally {
        sending.value = false;
    }
};

// Sends the queue, oldest first. A refused sale stays with its reason; a dropped link or an expired login stops the run.
const syncQueue = async () => {
    if (syncing.value || !online.value) return;
    syncing.value = true;
    try {
        await refreshQueue();
        for (const sale of queued.value.filter((q) => !q.rejected)) {
            try {
                await axios.post(route('pos.order.sync'), sale.payload);
                await store.remove(sale.client_uuid);
            } catch (e) {
                const status = e.response?.status;
                if (status === 422) await store.reject(sale.client_uuid, firstError(e.response));
                else break; // no link, not signed in, or too many requests: try again later
            }
        }
    } finally {
        syncing.value = false;
        await refreshQueue();
    }
};
const discardSale = async (uuid) => { await store.remove(uuid); await refreshQueue(); };
const retrySale = async (sale) => { await store.add({ ...sale, rejected: undefined }); await syncQueue(); };

const setOnline = (value) => { online.value = value; if (value) syncQueue(); };
const goOnline = () => setOnline(true);
const goOffline = () => setOnline(false);
let syncTimer = null;

const generateReceiptQr = async (qrString) => {
    if (!qrString) return;
    try {
        receiptQrUrl.value = await QRCode.toDataURL(qrString, {
            width: 140,
            margin: 1,
            color: { dark: '#000000', light: '#ffffff' },
        });
    } catch (e) {
        console.error('Failed to generate receipt QR', e);
    }
};

// A receipt prints through the company's receipt template (its PDF). Only a sale kept on this device while the link is down,
// which the server does not have yet, prints the slip shown here; it prints through the template once it is sent.
const printReceipt = () => {
    const order = latestOrder.value;
    if (order?.id && !order.offline) return window.open(route('pos.order.receipt', order.id), '_blank');
    window.print(); // offline-receipt
};

// Close Session Form
const closeSessionForm = useForm({
    closing_cash: 0,
    deposit_bank_account_id: '',
    notes: '',
});

const submitCloseSession = () => {
    // A cashier with another shift still open lands back on this page: it must start afresh, not with this dialog open over that shift.
    closeSessionForm.post(route('pos.session.close', props.session.id), { preserveState: 'errors' });
};

const formatCurrency = (val) => {
    return Number(val || 0).toLocaleString('en-US', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    });
};

onMounted(() => {
    window.addEventListener('keydown', onKey);
    window.addEventListener('online', goOnline);
    window.addEventListener('offline', goOffline);
    // The page and its files are kept by the service worker, so the till opens again with no link.
    if ('serviceWorker' in navigator) navigator.serviceWorker.register('/sw.js', { scope: '/pos' }).catch(() => {});
    store.cacheProducts(props.products || []).catch(() => {});
    refreshQueue().then(syncQueue);
    syncTimer = setInterval(syncQueue, 20000);
    nextTick(() => {
        barcodeInput.value?.focus();
    });
});
onBeforeUnmount(() => {
    window.removeEventListener('keydown', onKey);
    window.removeEventListener('online', goOnline);
    window.removeEventListener('offline', goOffline);
    clearInterval(syncTimer);
});
</script>

<template>
    <div class="h-screen flex flex-col bg-slate-100 text-slate-800 font-sans select-none overflow-hidden">
        <Head :title="$t('pos_terminal.point_of_sale')" />

        <!-- 1. Top Navbar Header -->
        <header class="bg-indigo-700 text-white px-4 py-2.5 flex items-center justify-between shadow-md z-20 flex-shrink-0">
            <!-- Left (Branding & Register) -->
            <div class="flex items-center gap-3">
                <div class="flex items-center gap-2">
                    <span class="w-8 h-8 rounded-xl bg-white/10 flex items-center justify-center font-black text-sm">
                        OS
                    </span>
                    <div>
                        <h1 class="text-sm font-black leading-tight">{{ $t('pos_terminal.point_of_sale_pos') }}</h1>
                        <p class="text-3xs text-indigo-200">{{ $page.props.brand?.name }} - {{ props.session.register?.name || $t('pos_terminal.default_device') }}</p>
                    </div>
                </div>
                <div class="hidden sm:flex items-center gap-1.5 px-2.5 py-1 rounded-lg bg-emerald-500/20 text-emerald-300 text-2xs font-bold border border-emerald-400/30">
                    <span class="w-2 h-2 rounded-full bg-emerald-400 animate-pulse"></span>
                    <span>{{ $t('pos_terminal.session_active') }}</span>
                </div>
                <!-- Connection: offline sales are kept on this device and sent when the link returns. -->
                <button type="button" data-pos-link @click="showQueue = true"
                    :class="['flex items-center gap-1.5 px-2.5 py-1 rounded-lg text-2xs font-bold border', online ? 'bg-white/10 text-indigo-100 border-white/20' : 'bg-amber-500/25 text-amber-200 border-amber-400/40']">
                    <span :class="['w-2 h-2 rounded-full', online ? 'bg-emerald-400' : 'bg-amber-400 animate-pulse']"></span>
                    <span>{{ online ? $t('pos_offline.online') : $t('pos_offline.offline') }}</span>
                    <span v-if="pendingCount" data-pos-pending class="px-1.5 rounded bg-white text-indigo-700">{{ $t('pos_offline.pending_n', { n: pendingCount }) }}</span>
                    <span v-if="rejectedList.length" data-pos-rejected class="px-1.5 rounded bg-rose-500 text-white">{{ $t('pos_offline.rejected_n', { n: rejectedList.length }) }}</span>
                </button>
            </div>

            <!-- Center (Customer Quick Selector) -->
            <div class="flex items-center gap-2 max-w-xs w-full">
                <select 
                    v-model="selectedCustomerId" 
                    class="w-full text-xs rounded-xl bg-indigo-800/80 border-indigo-600 text-white py-1.5 focus:ring-1 focus:ring-white"
                >
                    <option :value="null">{{ $t('pos_terminal.cash_customer_general') }}</option>
                    <option v-for="c in customers" :key="c.id" :value="c.id">
                        {{ c.name }}
                    </option>
                </select>
            </div>

            <!-- Right (Session Actions) -->
            <div class="flex items-center gap-2">
                <Link 
                    :href="route('dashboard')"
                    class="px-3 py-1.5 rounded-xl bg-white/10 hover:bg-white/20 text-xs font-semibold transition-colors flex items-center gap-1.5"
                    :title="$t('pos_terminal.back_to_the_dashboard')"
                >
                    <ArrowLeftOnRectangleIcon class="w-4 h-4 rtl:rotate-180" />
                    <span class="hidden md:inline">{{ $t('pos_terminal.dashboard') }}</span>
                </Link>

                <button 
                    @click="isCloseSessionModalOpen = true"
                    :disabled="!online || queued.length > 0"
                    :title="!online || queued.length ? $t('pos_offline.close_blocked') : ''"
                    class="px-3 py-1.5 rounded-xl bg-rose-500 hover:bg-rose-600 text-white text-xs font-bold shadow-xs transition-colors disabled:opacity-40 disabled:cursor-not-allowed"
                >
                    {{ $t('pos_terminal.close_the_session') }}
                </button>
            </div>
        </header>

        <!-- A refused sale: above the payment dialogs, until dismissed or the next sale. -->
        <div v-if="saleError" role="alert" data-sale-error class="fixed top-14 inset-x-0 z-[60] flex justify-center px-4 pointer-events-none">
            <div class="pointer-events-auto max-w-xl w-full flex items-start gap-2 rounded-2xl bg-rose-600 text-white text-xs font-bold px-4 py-3 shadow-lg">
                <span class="flex-1 leading-relaxed">{{ saleError }}</span>
                <button type="button" @click="saleError = ''" class="text-white/80 hover:text-white"><XMarkIcon class="w-4 h-4" /></button>
            </div>
        </div>

        <!-- 2. Main Work Area (Split Grid) -->
        <div class="flex-1 flex flex-col md:flex-row overflow-hidden">
            <!-- Center & Products Showcase Area (70%) -->
            <div class="flex-1 flex flex-col p-4 overflow-hidden space-y-3">
                <!-- Search & Barcode Scan Bar -->
                <div class="flex items-center gap-2 bg-white rounded-2xl p-2 border border-slate-200 shadow-2xs">
                    <div class="relative flex-1">
                        <MagnifyingGlassIcon class="w-5 h-5 text-slate-400 absolute start-3 top-2.5" />
                        <input 
                            ref="barcodeInput"
                            v-model="searchQuery"
                            @keyup.enter="handleBarcodeEnter"
                            type="text" 
                            :placeholder="$t('pos_terminal.scan_the_barcode_or_search_5_bar')" 
                            class="w-full text-xs sm:text-sm ps-10 pe-4 py-2 rounded-xl border-none focus:ring-0 text-slate-800 font-medium placeholder-slate-400"
                        />
                    </div>
                </div>

                <!-- Category Pills -->
                <div class="flex items-center gap-2 overflow-x-auto pb-1 scrollbar-none flex-shrink-0">
                    <button 
                        @click="selectedCategoryId = 'all'"
                        :class="[
                            'px-4 py-2 rounded-xl text-xs font-bold whitespace-nowrap transition-all shadow-2xs',
                            selectedCategoryId === 'all' 
                                ? 'bg-indigo-600 text-white shadow-indigo-500/20' 
                                : 'bg-white text-slate-600 hover:bg-slate-50 border border-slate-200'
                        ]"
                    >
                        {{ $t('s_clients.all') }} ({{ products.length }})
                    </button>
                    <button 
                        v-for="cat in categories" 
                        :key="cat.id"
                        @click="selectedCategoryId = cat.id"
                        :class="[
                            'px-4 py-2 rounded-xl text-xs font-bold whitespace-nowrap transition-all shadow-2xs',
                            selectedCategoryId === cat.id 
                                ? 'bg-indigo-600 text-white shadow-indigo-500/20' 
                                : 'bg-white text-slate-600 hover:bg-slate-50 border border-slate-200'
                        ]"
                    >
                        {{ cat.name_ar }}
                    </button>
                </div>

                <!-- Products Grid -->
                <div class="flex-1 overflow-y-auto pr-1">
                    <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 gap-3">
                        <div 
                            v-for="p in filteredProducts" 
                            :key="p.id"
                            @click="addToCart(p)"
                            class="bg-white rounded-2xl p-3.5 border border-slate-200/90 shadow-2xs hover:shadow-md hover:border-indigo-300 transition-all cursor-pointer flex flex-col justify-between group active:scale-98"
                        >
                            <div>
                                <div class="h-24 -mx-1 -mt-1 mb-2 rounded-xl overflow-hidden bg-slate-100 flex items-center justify-center" data-product-image>
                                    <img v-if="p.image_url" :src="p.image_url" :alt="p.name_ar" loading="lazy" class="w-full h-full object-cover" />
                                    <span v-else class="text-2xl font-black text-slate-300">{{ (p.name_ar || '?').trim().charAt(0) }}</span>
                                </div>
                                <div class="flex items-start justify-between gap-1 mb-2">
                                    <span class="text-3xs font-mono text-slate-400">
                                        {{ p.sku || 'SKU' }}
                                    </span>
                                    <span 
                                        v-if="p.type === 'product'"
                                        :class="[
                                            'px-1.5 py-0.5 rounded text-3xs font-bold',
                                            p.total_stock <= 5 ? 'bg-rose-50 text-rose-600' : 'bg-slate-100 text-slate-600'
                                        ]"
                                    >
                                        {{ Number(p.total_stock) }} {{ $t('pos_terminal.in_stock') }}
                                    </span>
                                    <span v-else class="px-1.5 py-0.5 rounded text-3xs font-bold bg-amber-50 text-amber-700">
                                        {{ $t('pos_terminal.service') }}
                                    </span>
                                </div>
                                <h3 class="text-xs font-bold text-slate-800 line-clamp-2 group-hover:text-indigo-600 transition-colors leading-relaxed">
                                    {{ p.name_ar }}
                                </h3>
                            </div>

                            <div class="pt-3 border-t border-slate-100 mt-2 flex items-center justify-between">
                                <span class="text-sm font-black text-indigo-600 font-mono">
                                    {{ formatCurrency(p.selling_price) }} <span class="text-3xs font-normal">﷼</span>
                                </span>
                                <span class="w-6 h-6 rounded-lg bg-indigo-50 text-indigo-600 flex items-center justify-center group-hover:bg-indigo-600 group-hover:text-white transition-colors">
                                    <PlusIcon class="w-3.5 h-3.5 stroke-2" />
                                </span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Right Cart & Summary Drawer (30%) -->
            <div class="w-full md:w-96 bg-white border-s border-slate-200 flex flex-col h-full shadow-lg z-10 flex-shrink-0">
                <!-- Cart Header -->
                <div class="p-3.5 border-b border-slate-100 flex items-center justify-between">
                    <div class="flex items-center gap-2">
                        <h2 class="text-xs font-bold text-slate-800">{{ $t('pos_terminal.sales_cart') }}</h2>
                        <span class="px-2 py-0.5 rounded-full text-2xs font-bold bg-indigo-50 text-indigo-700">
                            {{ $t('pos_terminal.items_n', { n: cart.length }) }}
                        </span>
                    </div>
                    <button 
                        v-if="cart.length > 0"
                        @click="clearCart"
                        class="text-2xs font-bold text-rose-500 hover:text-rose-700 transition-colors"
                    >
                        {{ $t('pos_terminal.clear_the_cart') }}
                    </button>
                </div>

                <!-- Cart Items List -->
                <div class="flex-1 overflow-y-auto p-3 space-y-2 divide-y divide-slate-100">
                    <div 
                        v-for="(item, idx) in cart" 
                        :key="idx"
                        @click="selectedIdx = idx"
                        :data-cart-line="idx"
                        :class="['pt-2 first:pt-0 flex items-center justify-between gap-2 rounded-lg px-1 -mx-1', idx === selectedIdx ? 'bg-indigo-50 ring-1 ring-indigo-200' : '']"
                    >
                        <div class="flex-1 min-w-0">
                            <h4 class="text-xs font-bold text-slate-800 truncate">{{ item.item_name }}</h4>
                            <p class="text-2xs font-mono text-slate-400">
                                {{ formatCurrency(item.unit_price) }} ﷼ × {{ item.quantity }}
                            </p>
                        </div>

                        <!-- Quantity Control -->
                        <div class="flex items-center gap-1 bg-slate-100 rounded-lg p-0.5">
                            <button 
                                @click="updateQty(idx, -1)"
                                class="w-5 h-5 rounded bg-white text-slate-600 hover:text-rose-600 flex items-center justify-center font-bold text-xs shadow-2xs"
                            >
                                <MinusIcon class="w-3 h-3" />
                            </button>
                            <input
                                :value="item.quantity" type="text" inputmode="decimal" data-num
                                @change="setQty(idx, $event.target.value)" @focus="selectedIdx = idx" @keydown.enter.prevent="$event.target.blur(); barcodeInput?.focus()"
                                class="w-10 text-center text-xs font-bold font-mono text-slate-800 bg-transparent border-0 p-0 focus:ring-1 focus:ring-indigo-300 rounded"
                                data-cart-qty
                            />
                            <button 
                                @click="updateQty(idx, 1)"
                                class="w-5 h-5 rounded bg-white text-slate-600 hover:text-indigo-600 flex items-center justify-center font-bold text-xs shadow-2xs"
                            >
                                <PlusIcon class="w-3 h-3" />
                            </button>
                        </div>

                        <!-- Line Total -->
                        <div class="text-end min-w-[60px]">
                            <span class="text-xs font-bold text-slate-800 font-mono">
                                {{ formatCurrency(item.quantity * item.unit_price * (1 + $taxRate() / 100)) }}
                            </span>
                        </div>
                    </div>

                    <div v-if="cart.length === 0" class="h-full flex flex-col items-center justify-center text-slate-400 py-16">
                        <CubeIcon class="w-12 h-12 text-slate-200 mb-2 stroke-1" />
                        <p class="text-xs font-medium">{{ $t('pos_terminal.the_cart_is_empty') }}</p>
                        <p class="text-2xs text-slate-300">{{ $t('pos_terminal.tap_any_product_or_scan_the_barc') }}</p>
                    </div>
                </div>

                <!-- Cart Totals & Checkout -->
                <div class="p-4 border-t border-slate-200 bg-slate-50/70 space-y-3">
                    <div class="space-y-1.5 text-xs text-slate-600">
                        <div class="flex items-center justify-between">
                            <span>{{ $t('pos_terminal.total_excluding_tax') }}</span>
                            <span class="font-mono font-bold text-slate-800">{{ formatCurrency(cartSubtotal) }} ﷼</span>
                        </div>
                        <div class="flex items-center justify-between">
                            <span>{{ $taxLabel() }}</span>
                            <span class="font-mono font-bold text-slate-800">{{ formatCurrency(cartTax) }} ﷼</span>
                        </div>
                        <div class="border-t border-slate-200 pt-2 flex items-center justify-between text-slate-900 font-black">
                            <span class="text-sm">{{ $t('pos_terminal.grand_total') }}</span>
                            <span class="text-lg text-indigo-700 font-mono">{{ formatCurrency(cartTotal) }} ﷼</span>
                        </div>
                    </div>

                    <!-- Payment Action Buttons -->
                    <div class="grid grid-cols-2 gap-2 pt-1">
                        <!-- Cash Button -->
                        <button 
                            @click="openCashCheckout"
                            data-pos-cash
                            :disabled="cart.length === 0"
                            class="py-3 px-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-bold text-xs flex items-center justify-center gap-1.5 shadow-xs transition-colors disabled:opacity-40"
                        >
                            <BanknotesIcon class="w-4 h-4 stroke-2" />
                            <span>{{ $t('pos_terminal.cash') }}</span>
                        </button>

                        <!-- Card Button -->
                        <button 
                            @click="submitOrder('card', cartTotal)"
                            :disabled="cart.length === 0"
                            class="py-3 px-2 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white font-bold text-xs flex items-center justify-center gap-1.5 shadow-xs transition-colors disabled:opacity-40"
                        >
                            <CreditCardIcon class="w-4 h-4 stroke-2" />
                            <span>{{ $t('pos_terminal.mada_card') }}</span>
                        </button>
                        <button
                            @click="openSplitCheckout"
                            :disabled="cart.length === 0"
                            class="col-span-2 py-2 px-2 rounded-xl border border-slate-200 text-slate-700 font-bold text-xs disabled:opacity-40"
                        >
                            {{ $t('pos_terminal.split_payment_cash_card') }}
                        </button>
                        <button
                            v-if="allowCredit"
                            @click="openCreditCheckout"
                            :disabled="cart.length === 0"
                            class="col-span-2 py-2 px-2 rounded-xl border border-amber-300 bg-amber-50 text-amber-800 font-bold text-xs disabled:opacity-40"
                            data-pos-credit
                        >
                            {{ $t('pos_terminal.credit_sale_on_the_customer_s_ac') }}
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <!-- 3. Cash Payment Modal Dialog -->
        <div 
            v-if="isCashModalOpen"
            class="fixed inset-0 z-50 bg-slate-900/50 backdrop-blur-xs flex items-center justify-center p-4"
        >
            <div class="bg-white rounded-3xl max-w-md w-full p-6 space-y-5 shadow-2xl border border-slate-100 animate-in zoom-in-95">
                <div class="flex items-center justify-between border-b border-slate-100 pb-3">
                    <h3 class="text-sm font-black text-slate-800 flex items-center gap-2">
                        <BanknotesIcon class="w-5 h-5 text-emerald-600" />
                        <span>{{ $t('pos_terminal.pay_in_cash') }}</span>
                    </h3>
                    <button @click="isCashModalOpen = false" class="text-slate-400 hover:text-slate-600">
                        <XMarkIcon class="w-5 h-5" />
                    </button>
                </div>

                <!-- Total Amount Due -->
                <div class="bg-indigo-50 rounded-2xl p-4 text-center">
                    <p class="text-2xs font-bold text-indigo-600 mb-1">{{ $t('pos_terminal.amount_due') }}</p>
                    <p class="text-2xl font-black text-indigo-900 font-mono">{{ formatCurrency(cartTotal) }} <span class="text-xs font-normal">﷼</span></p>
                </div>

                <!-- Tender Amount Input -->
                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1.5">{{ $t('pos_terminal.amount_received_from_the_custome') }}</label>
                    <input 
                        v-model.number="tenderAmount"
                        type="text" inputmode="decimal" data-num 
                        step="1" 
                        class="w-full text-center text-xl font-black font-mono rounded-xl border border-slate-200 py-3 focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500"
                    />
                </div>

                <!-- Quick Tender Pills (+10, +50, +100, +500) -->
                <div class="grid grid-cols-4 gap-2">
                    <button 
                        v-for="amt in [10, 50, 100, 500]" 
                        :key="amt"
                        @click="addTender(amt)"
                        type="button"
                        class="py-2 rounded-xl bg-slate-100 hover:bg-indigo-50 text-slate-700 hover:text-indigo-700 font-bold text-xs transition-colors"
                    >
                        +{{ amt }}
                    </button>
                </div>

                <div class="flex items-center justify-between pt-2">
                    <button 
                        type="button" 
                        @click="setExactTender"
                        class="text-xs font-bold text-indigo-600 hover:underline"
                    >
                        {{ $t('pos_terminal.exact_amount') }}
                    </button>

                    <!-- Change Due -->
                    <div class="text-end">
                        <span class="text-2xs text-slate-400">{{ $t('pos_terminal.change_due_to_the_customer') }} </span>
                        <span class="text-sm font-black font-mono text-emerald-600">{{ formatCurrency(changeDue) }} ﷼</span>
                    </div>
                </div>

                <!-- Confirm & Issue Receipt -->
                <button 
                    @click="submitOrder('cash', tenderAmount)"
                    data-cash-confirm
                    :disabled="tenderAmount < cartTotal"
                    class="w-full py-3.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-black text-sm shadow-xs transition-all disabled:opacity-50"
                >
                    {{ $t('pos_terminal.confirm_payment_and_issue_the_in') }}
                </button>
            </div>
        </div>

        <!-- Credit sale dialog -->
        <div v-if="isCreditModalOpen" class="fixed inset-0 z-50 bg-slate-900/50 backdrop-blur-xs flex items-center justify-center p-4" data-credit-modal>
            <div class="bg-white rounded-3xl max-w-md w-full p-6 space-y-4 shadow-2xl border border-slate-100">
                <div class="flex items-center justify-between border-b border-slate-100 pb-3">
                    <h3 class="text-sm font-black text-slate-800">{{ $t('pos_terminal.credit_sale') }}</h3>
                    <button @click="isCreditModalOpen = false" class="text-slate-400 hover:text-slate-600"><XMarkIcon class="w-5 h-5" /></button>
                </div>

                <div v-if="!selectedCustomer" class="rounded-xl bg-rose-50 border border-rose-200 text-rose-700 text-xs font-bold p-3" data-credit-need-customer>
                    {{ $t('pos_terminal.choose_the_customer_from_the_lis') }}
                </div>
                <template v-else>
                    <div class="bg-amber-50 rounded-2xl p-4 text-center space-y-1">
                        <p class="text-2xs font-bold text-amber-700">{{ selectedCustomer.name }}</p>
                        <p class="text-2xl font-black text-amber-900 font-mono">{{ formatCurrency(cartTotal) }} <span class="text-xs font-normal">﷼</span></p>
                    </div>
                    <div>
                        <label class="block text-xs font-bold text-slate-700 mb-1.5">{{ $t('pos_terminal.cash_down_payment_optional') }}</label>
                        <input v-model.number="downPayment" type="text" inputmode="decimal" data-num class="w-full text-center text-xl font-black font-mono rounded-xl border border-slate-200 py-3" data-credit-down />
                    </div>
                    <div class="text-xs space-y-1 rounded-xl border border-slate-100 p-3">
                        <div class="flex justify-between"><span>{{ $t('pos_terminal.remaining_on_the_customer') }}</span><b class="font-mono">{{ formatCurrency(creditRemaining) }} ﷼</b></div>
                        <div class="flex justify-between"><span>{{ $t('pos_terminal.their_current_balance') }}</span><b class="font-mono">{{ formatCurrency(selectedCustomer.current_balance) }} ﷼</b></div>
                        <div class="flex justify-between"><span>{{ $t('pos_terminal.their_balance_after_the_sale') }}</span><b class="font-mono" :class="overLimit ? 'text-rose-600' : ''">{{ formatCurrency(balanceAfter) }} ﷼</b></div>
                        <div v-if="Number(selectedCustomer.credit_limit) > 0" class="flex justify-between"><span>{{ $t('pos_terminal.credit_limit') }}</span><b class="font-mono">{{ formatCurrency(selectedCustomer.credit_limit) }} ﷼</b></div>
                        <p v-if="overLimit" class="text-rose-600 font-bold pt-1" data-credit-over-limit>{{ $t('pos_terminal.exceeds_the_credit_limit_and_the') }}</p>
                    </div>
                    <button @click="submitCredit" :disabled="creditRemaining <= 0" class="w-full py-3.5 rounded-xl bg-amber-600 hover:bg-amber-700 text-white font-black text-sm disabled:opacity-50" data-credit-confirm>
                        {{ $t('pos_terminal.confirm_the_credit_sale_and_issu') }}
                    </button>
                </template>
            </div>
        </div>

        <!-- Offline queue: what waits to be sent, and what the server refused (with the reason). -->
        <div v-if="showQueue" data-pos-queue class="fixed inset-0 z-50 bg-slate-900/60 flex items-center justify-center p-4">
            <div class="bg-white rounded-3xl max-w-md w-full p-6 space-y-3 shadow-2xl">
                <div class="flex items-center justify-between">
                    <h3 class="font-black text-sm text-slate-800">{{ $t('pos_offline.title') }}</h3>
                    <button type="button" @click="showQueue = false" class="text-slate-400 hover:text-slate-600"><XMarkIcon class="w-4 h-4" /></button>
                </div>
                <p class="text-xs text-slate-500">{{ online ? $t('pos_offline.hint_online') : $t('pos_offline.hint_offline') }}</p>
                <p v-if="!queued.length" class="text-xs text-slate-400 py-4 text-center">{{ $t('pos_offline.empty') }}</p>
                <ul class="space-y-2 max-h-72 overflow-y-auto">
                    <li v-for="sale in queued" :key="sale.client_uuid" class="rounded-xl border p-3 text-xs" :class="sale.rejected ? 'border-rose-200 bg-rose-50' : 'border-slate-200'">
                        <div class="flex justify-between font-bold"><span class="font-mono">{{ sale.receipt.order_number }}</span><span>{{ formatCurrency(sale.receipt.total) }} ﷼</span></div>
                        <p v-if="sale.rejected" class="text-rose-700 mt-1">{{ sale.rejected }}</p>
                        <div v-if="sale.rejected" class="flex gap-2 mt-2">
                            <button type="button" class="px-2 py-1 rounded-lg bg-indigo-600 text-white font-bold" @click="retrySale(sale)">{{ $t('pos_offline.retry') }}</button>
                            <button type="button" class="px-2 py-1 rounded-lg bg-white border border-rose-300 text-rose-700 font-bold" @click="discardSale(sale.client_uuid)">{{ $t('pos_offline.discard') }}</button>
                        </div>
                    </li>
                </ul>
                <button type="button" :disabled="!online || syncing || !pendingCount" data-pos-sync-now class="w-full py-2 rounded-xl bg-indigo-600 text-white text-xs font-bold disabled:opacity-40" @click="syncQueue">{{ syncing ? $t('pos_offline.syncing') : $t('pos_offline.sync_now') }}</button>
            </div>
        </div>

        <!-- 4. Thermal 80mm ZATCA Receipt Modal -->
        <div 
            v-if="isReceiptModalOpen && latestOrder"
            class="fixed inset-0 z-50 bg-slate-900/60 backdrop-blur-xs flex items-center justify-center p-4 overflow-y-auto"
        >
            <div class="bg-white rounded-3xl max-w-sm w-full p-6 space-y-4 shadow-2xl border border-slate-100 animate-in zoom-in-95">
                <!-- Actions Bar -->
                <div class="flex items-center justify-between pb-3 border-b border-slate-100 print:hidden">
                    <span v-if="latestOrder.offline" data-receipt-offline class="text-xs font-bold text-amber-700 flex items-center gap-1">
                        <CheckCircleIcon class="w-4 h-4" />
                        <span>{{ $t('pos_offline.saved_offline') }}</span>
                    </span>
                    <span v-else class="text-xs font-bold text-emerald-700 flex items-center gap-1">
                        <CheckCircleIcon class="w-4 h-4" />
                        <span>{{ $t('pos_terminal.invoice_issued_successfully') }}</span>
                    </span>
                    <button @click="isReceiptModalOpen = false" class="text-slate-400 hover:text-slate-600">
                        <XMarkIcon class="w-4 h-4" />
                    </button>
                </div>

                <!-- Printable 80mm Thermal Receipt Sheet -->
                <div id="thermal-receipt" class="p-4 border border-dashed border-slate-300 rounded-xl text-center text-xs space-y-3 bg-white text-slate-900 font-mono">
                    <!-- Company Logo & Name -->
                    <div class="space-y-1">
                        <h2 class="font-black text-sm text-slate-900">{{ company?.name || $page.props.brand?.name }}</h2>
                        <p class="text-3xs text-slate-500">فاتورة ضريبية مبسطة | SIMPLIFIED TAX INVOICE</p>
                        <p class="text-3xs text-slate-600 font-bold">الرقم الضريبي: {{ company?.tax_number || '300000000000003' }}</p>
                    </div>

                    <div class="border-t border-slate-200 pt-2 text-3xs text-start space-y-0.5">
                        <p>رقم الفاتورة: <strong>{{ latestOrder.order_number }}</strong></p>
                        <p>التاريخ: {{ new Date(latestOrder.created_at).toLocaleString('ar-SA-u-nu-latn', { timeZone: timeZone() }) }}</p>
                        <p>طريقة الدفع: {{ ({ cash: 'نقداً', card: 'بطاقة مدى', multiple: 'مجزأ (نقد + بطاقة)', credit: 'آجل' })[latestOrder.payment_method] || latestOrder.payment_method }}</p>
                    </div>

                    <!-- Items Table -->
                    <div class="overflow-x-auto"><table class="w-full text-right text-3xs border-y border-slate-200 py-1 my-1">
                        <thead>
                            <tr class="font-bold border-b border-slate-100">
                                <th class="py-1">البند</th>
                                <th class="text-center">الكمية</th>
                                <th class="text-end">الإجمالي</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="item in latestOrder.items" :key="item.id">
                                <td class="py-1">{{ item.item_name }}</td>
                                <td class="text-center font-bold">{{ Number(item.quantity) }}</td>
                                <td class="text-end font-bold">{{ formatCurrency(item.total) }} ﷼</td>
                            </tr>
                        </tbody>
                    </table></div>

                    <!-- Totals -->
                    <div class="space-y-1 text-3xs pt-1 border-t border-slate-200 text-start">
                        <div class="flex justify-between">
                            <span>المجموع الخاضع للضريبة:</span>
                            <span class="font-bold">{{ formatCurrency(latestOrder.subtotal) }} ﷼</span>
                        </div>
                        <div class="flex justify-between">
                            <span>{{ $taxLabel() }}:</span>
                            <span class="font-bold">{{ formatCurrency(latestOrder.tax_amount) }} ﷼</span>
                        </div>
                        <div class="flex justify-between text-xs font-black border-t border-slate-300 pt-1">
                            <span>المجموع الكلي:</span>
                            <span>{{ formatCurrency(latestOrder.total) }} ﷼</span>
                        </div>
                        <template v-if="Number(latestOrder.paid_amount) - Number(latestOrder.change_amount) < Number(latestOrder.total) - 0.005">
                            <div class="flex justify-between"><span>المدفوع:</span><span class="font-bold">{{ formatCurrency(Number(latestOrder.paid_amount) - Number(latestOrder.change_amount)) }} ﷼</span></div>
                            <div class="flex justify-between font-black" data-receipt-remaining><span>المتبقي على الحساب{{ latestOrder.customer ? ` (${latestOrder.customer.name})` : '' }}:</span><span>{{ formatCurrency(Number(latestOrder.total) - (Number(latestOrder.paid_amount) - Number(latestOrder.change_amount))) }} ﷼</span></div>
                        </template>
                    </div>

                    <!-- ZATCA QR Code -->
                    <div class="pt-2 flex flex-col items-center justify-center">
                        <img v-if="receiptQrUrl" :src="receiptQrUrl" class="w-28 h-28" alt="ZATCA QR" />
                        <span class="text-3xs text-slate-400 mt-1">رمز التحقق الإلكتروني ZATCA</span>
                    </div>

                    <p class="text-3xs text-slate-400 pt-1">شكراً لزيارتكم</p>
                </div>

                <!-- Print & New Order Actions -->
                <div class="flex items-center gap-2 print:hidden">
                    <button 
                        @click="printReceipt"
                        class="flex-1 py-2.5 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white font-bold text-xs flex items-center justify-center gap-1.5 shadow-xs"
                    >
                        <PrinterIcon class="w-4 h-4" />
                        <span>{{ $t('pos_terminal.print_receipt') }}</span>
                    </button>
                    <button 
                        @click="isReceiptModalOpen = false"
                        class="py-2.5 px-4 rounded-xl border border-slate-200 text-slate-600 hover:bg-slate-50 font-bold text-xs"
                    >
                        {{ $t('pos_terminal.new_order') }}
                    </button>
                </div>
            </div>
        </div>

        <!-- Split tender modal -->
        <div v-if="isSplitModalOpen" class="fixed inset-0 z-50 bg-slate-900/50 backdrop-blur-xs flex items-center justify-center p-4">
            <div class="bg-white rounded-3xl max-w-sm w-full p-6 space-y-4 shadow-2xl border border-slate-100 text-xs">
                <div class="flex items-center justify-between border-b border-slate-100 pb-3">
                    <h3 class="text-sm font-black text-slate-800">{{ $t('pos_terminal.split_title', { total: formatCurrency(cartTotal) }) }}</h3>
                    <button @click="isSplitModalOpen = false" class="text-slate-400 hover:text-slate-600"><XMarkIcon class="w-4 h-4" /></button>
                </div>
                <label class="block font-bold text-slate-700">{{ $t('pos_terminal.card_mada') }}</label>
                <input v-model.number="splitCard" type="text" inputmode="decimal" data-num step="0.01" min="0" :max="cartTotal" @input="splitCash = Math.max(0, Math.round((cartTotal - (Number(splitCard) || 0)) * 100) / 100)" class="w-full text-center text-lg font-mono font-bold rounded-xl border border-slate-200 py-2" />
                <label class="block font-bold text-slate-700">{{ $t('pos_terminal.cash_2') }}</label>
                <input v-model.number="splitCash" type="text" inputmode="decimal" data-num step="0.01" min="0" class="w-full text-center text-lg font-mono font-bold rounded-xl border border-slate-200 py-2" />
                <p class="text-slate-500">{{ $t('pos_terminal.change_for_the_customer') }} <strong class="font-mono">{{ formatCurrency(Math.max(0, (Number(splitCash) || 0) + (Number(splitCard) || 0) - cartTotal)) }}</strong> ﷼</p>
                <button @click="submitSplit" :disabled="(Number(splitCash) || 0) + (Number(splitCard) || 0) < cartTotal - 0.001 || (Number(splitCard) || 0) > cartTotal" class="w-full py-2.5 rounded-xl bg-indigo-600 text-white font-bold disabled:opacity-40">{{ $t('pos_terminal.complete_payment') }}</button>
            </div>
        </div>

        <!-- 5. Close Session Modal -->
        <div 
            v-if="isCloseSessionModalOpen"
            class="fixed inset-0 z-50 bg-slate-900/50 backdrop-blur-xs flex items-center justify-center p-4"
        >
            <div class="bg-white rounded-3xl max-w-sm w-full p-6 space-y-4 shadow-2xl border border-slate-100">
                <div class="flex items-center justify-between border-b border-slate-100 pb-3">
                    <h3 class="text-sm font-black text-slate-800">{{ $t('pos_terminal.close_the_cashier_session') }}</h3>
                    <button @click="isCloseSessionModalOpen = false" class="text-slate-400 hover:text-slate-600">
                        <XMarkIcon class="w-4 h-4" />
                    </button>
                </div>

                <form @submit.prevent="submitCloseSession" class="space-y-4 text-xs">
                    <div>
                        <label class="block font-bold text-slate-700 mb-1">{{ $t('pos_terminal.actual_cash', { cur: $cur() }) }}</label>
                        <input 
                            v-model.number="closeSessionForm.closing_cash"
                            type="text" inputmode="decimal" data-num 
                            step="0.01" 
                            required
                            class="w-full text-center text-lg font-mono font-bold rounded-xl border border-slate-200 py-2.5 focus:border-indigo-500"
                        />
                    </div>

                    <div>
                        <label class="block font-bold text-slate-700 mb-1">{{ $t('pos_terminal.deposit_the_cash_to_optional') }}</label>
                        <select v-model="closeSessionForm.deposit_bank_account_id" class="w-full rounded-xl border border-slate-200 py-2 ps-2 pe-8 text-xs">
                            <option value="">{{ $t('pos_terminal.stays_in_the_pos_drawer') }}</option>
                            <option v-for="b in boxes" :key="b.id" :value="b.id">{{ b.name }}</option>
                        </select>
                        <p v-if="closeSessionForm.errors.deposit_bank_account_id" class="text-rose-600 mt-1">{{ closeSessionForm.errors.deposit_bank_account_id }}</p>
                        <p v-if="closeSessionForm.errors.closing_cash || closeSessionForm.errors.accounting" class="text-rose-600 mt-1" data-close-error>{{ closeSessionForm.errors.closing_cash || closeSessionForm.errors.accounting }}</p>
                        <p class="text-3xs text-slate-500 mt-1">{{ $t('pos_terminal.any_shortage_or_surplus_against') }}</p>
                    </div>

                    <div>
                        <label class="block font-bold text-slate-700 mb-1">{{ $t('pos_terminal.closing_notes') }}</label>
                        <textarea 
                            v-model="closeSessionForm.notes"
                            rows="2"
                            class="w-full rounded-xl border border-slate-200 p-2 text-xs"
                        ></textarea>
                    </div>

                    <div class="flex items-center gap-2 pt-2">
                        <button 
                            type="button" 
                            @click="isCloseSessionModalOpen = false"
                            class="flex-1 py-2.5 rounded-xl border border-slate-200 text-slate-600 font-bold"
                        >
                            {{ $t('pos_terminal.cancel') }}
                        </button>
                        <button 
                            type="submit" 
                            :disabled="closeSessionForm.processing"
                            class="flex-1 py-2.5 rounded-xl bg-rose-600 hover:bg-rose-700 text-white font-bold shadow-xs disabled:opacity-50"
                        >
                            {{ $t('pos_terminal.close_and_settle') }}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</template>

<style>
@media print {
    body * {
        visibility: hidden;
    }
    #thermal-receipt, #thermal-receipt * {
        visibility: visible;
    }
    #thermal-receipt {
        position: absolute;
        left: 0;
        top: 0;
        width: 80mm !important;
        padding: 0 !important;
        margin: 0 !important;
        border: none !important;
    }
}
</style>
