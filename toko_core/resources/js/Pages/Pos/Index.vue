<script setup>
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import SplitPaymentModal from '@/Components/Pos/SplitPaymentModal.vue';
import OwnerPinModal from '@/Components/Pos/OwnerPinModal.vue';
import ThermalReceiptModal from '@/Components/Pos/ThermalReceiptModal.vue';

const props = defineProps({
    branch: Object,
    warehouses: Array,
    financialAccounts: Array,
    openShift: Object,
    categories: Array,
    customers: Array,
    products: Array,
    holdCarts: Array,
    recentInvoices: Array,
});

const page = usePage();
const isOwner = computed(() => Boolean(page.props.auth?.user?.is_owner));

// Search & Filter State
const searchInputRef = ref(null);
const searchQuery = ref('');
const selectedCategoryId = ref(null);
const selectedWarehouseId = ref(props.warehouses?.[0]?.id || null);

// Cart & Transaction Context State
const activeHoldId = ref(null);
const selectedCustomerId = ref(null);
const enableContractorUpPrice = ref(false);
const selectedContractorId = ref(null);
const deliveryMode = ref('IMMEDIATE'); // IMMEDIATE | PENDING
const invoiceDiscount = ref(0);
const shippingFee = ref(0);
const invoiceNotes = ref('');
const cart = ref([]);

// Modals State
const showPaymentModal = ref(false);
const showHoldListModal = ref(false);
const showHistoryModal = ref(false);
const showOpenShiftModal = ref(false);
const showCloseShiftModal = ref(false);
const showExpenseModal = ref(false);

const showReceiptModal = ref(false);
const receiptInvoiceId = ref(null);

const showPinModal = ref(false);
const pinReasonType = ref('');
const pinMessage = ref('');
const pendingPinCallback = ref(null);
const checkoutProcessing = ref(false);
const lastCheckoutPayments = ref({ payments: [], due_date: null });

// Auto-open Thermal Receipt Modal when backend flashes printed_invoice_id
watch(
    () => page.props.flash?.printed_invoice_id,
    (newInvoiceId) => {
        if (newInvoiceId) {
            receiptInvoiceId.value = Number(newInvoiceId);
            showReceiptModal.value = true;
        }
    },
    { immediate: true }
);

// Keep warehouse valid when Owner switches branch
watch(
    () => props.warehouses,
    (whs) => {
        if (whs?.length && !whs.some((w) => w.id === selectedWarehouseId.value)) {
            selectedWarehouseId.value = whs[0].id;
            cart.value = [];
        }
    }
);

const selectedCustomer = computed(() =>
    props.customers.find((c) => c.id === selectedCustomerId.value) || null
);

const activeTier = computed(() => selectedCustomer.value?.tier || 'RETAIL');

const contractorCandidates = computed(() =>
    props.customers.filter((c) => c.tier === 'KONTRAKTOR' || c.tier === 'TUKANG')
);

// Reprice non-manually-overridden cart lines when customer tier changes
watch(activeTier, (newTier) => {
    cart.value.forEach((line) => {
        if (!line.manualPriceOverride) {
            const uom = line.product.uoms.find((u) => u.id === line.product_uom_id);
            if (uom) {
                line.store_unit_price = Number(uom.prices[newTier] || 0);
            }
        }
    });
});

watch(enableContractorUpPrice, (enabled) => {
    if (!enabled) {
        selectedContractorId.value = null;
        cart.value.forEach((l) => {
            l.contractor_markup_unit = 0;
        });
    } else if (!selectedContractorId.value && contractorCandidates.value.length > 0) {
        selectedContractorId.value = contractorCandidates.value[0].id;
    }
});

// Filtered Product Catalog
const filteredProducts = computed(() => {
    const q = searchQuery.value.trim().toLowerCase();
    return props.products.filter((p) => {
        if (selectedCategoryId.value && p.category_id !== selectedCategoryId.value) {
            return false;
        }
        if (!q) return true;
        return (
            p.short_code?.toLowerCase().includes(q) ||
            p.sku?.toLowerCase().includes(q) ||
            p.name?.toLowerCase().includes(q)
        );
    });
});

function handleSearchEnter() {
    const q = searchQuery.value.trim().toLowerCase();
    if (!q) return;

    // Exact match on short_code or SKU first
    const exact = props.products.find(
        (p) => p.short_code?.toLowerCase() === q || (p.sku && p.sku.toLowerCase() === q)
    );
    if (exact) {
        addToCart(exact);
        searchQuery.value = '';
        return;
    }

    if (filteredProducts.value.length === 1) {
        addToCart(filteredProducts.value[0]);
        searchQuery.value = '';
    }
}

function getWarehouseAvailableBase(product) {
    const stock = product.stocks_by_warehouse?.[selectedWarehouseId.value];
    return stock ? Number(stock.available_base_qty) : 0;
}

function getWarehouseOffcuts(product) {
    return product.offcuts_by_warehouse?.[selectedWarehouseId.value] || [];
}

function getDefaultUom(product) {
    return product.uoms.find((u) => u.is_default_sell) || product.uoms[0];
}

function addToCart(product) {
    const defaultUom = getDefaultUom(product);
    if (!defaultUom) return;

    // Merge into existing cart line if not cuttable with specific offcut
    if (!product.is_cuttable) {
        const existing = cart.value.find(
            (l) => l.product_id === product.id && l.product_uom_id === defaultUom.id
        );
        if (existing) {
            existing.qty = Number((Number(existing.qty) + 1).toFixed(4));
            return;
        }
    }

    cart.value.push({
        uid: Date.now() + Math.random(),
        product,
        product_id: product.id,
        product_uom_id: defaultUom.id,
        offcut_id: null,
        qty: 1,
        store_unit_price: Number(defaultUom.prices[activeTier.value] || 0),
        contractor_markup_unit: 0,
        discount_amount: 0,
        manualPriceOverride: false,
    });
}

function onLineUomChange(line) {
    const uom = line.product.uoms.find((u) => u.id === line.product_uom_id);
    if (uom) {
        line.store_unit_price = Number(uom.prices[activeTier.value] || 0);
        line.manualPriceOverride = false;
        line.offcut_id = null;
    }
}

function onLineOffcutChange(line) {
    if (!line.offcut_id) return;
    const offcut = getWarehouseOffcuts(line.product).find((o) => o.id === line.offcut_id);
    const uom = line.product.uoms.find((u) => u.id === line.product_uom_id);
    if (offcut && uom && Number(uom.conversion_rate) > 0) {
        // Default qty to the offcut's exact length in current UoM if current qty exceeds it
        const maxQtyInUom = Number((offcut.length_base / uom.conversion_rate).toFixed(4));
        if (Number(line.qty) > maxQtyInUom) {
            line.qty = maxQtyInUom;
        }
    }
}

function removeCartLine(index) {
    cart.value.splice(index, 1);
}

function clearCart() {
    cart.value = [];
    activeHoldId.value = null;
    invoiceDiscount.value = 0;
    shippingFee.value = 0;
    invoiceNotes.value = '';
}

function getLineUom(line) {
    return line.product.uoms.find((u) => u.id === line.product_uom_id) || line.product.uoms[0];
}

function isLineBelowMinMargin(line) {
    const uom = getLineUom(line);
    if (!uom) return false;
    const minPrice = Number(uom.min_allowed_prices?.[activeTier.value] || 0);
    const qty = Number(line.qty) || 1;
    const netUnit = ((qty * Number(line.store_unit_price || 0)) - Number(line.discount_amount || 0)) / qty;
    return netUnit + 0.01 < minPrice;
}

function getLineMinAllowedPrice(line) {
    const uom = getLineUom(line);
    return Number(uom?.min_allowed_prices?.[activeTier.value] || 0);
}

function getLinePrintedUnitPrice(line) {
    return Number(line.store_unit_price || 0) + (enableContractorUpPrice.value ? Number(line.contractor_markup_unit || 0) : 0);
}

function getLineStoreSubtotal(line) {
    return Math.round((Number(line.qty || 0) * Number(line.store_unit_price || 0)) - Number(line.discount_amount || 0));
}

function getLineMarkupSubtotal(line) {
    if (!enableContractorUpPrice.value || !selectedContractorId.value) return 0;
    return Math.round(Number(line.qty || 0) * Number(line.contractor_markup_unit || 0));
}

function getLinePrintedSubtotal(line) {
    return getLineStoreSubtotal(line) + getLineMarkupSubtotal(line);
}

const cartStoreSubtotal = computed(() =>
    cart.value.reduce((sum, l) => sum + getLineStoreSubtotal(l), 0)
);

const cartContractorMarkupTotal = computed(() =>
    cart.value.reduce((sum, l) => sum + getLineMarkupSubtotal(l), 0)
);

const cartGrandTotal = computed(() =>
    Math.max(
        0,
        cartStoreSubtotal.value +
            cartContractorMarkupTotal.value -
            Number(invoiceDiscount.value || 0) +
            Number(shippingFee.value || 0)
    )
);

// Hold Cart Actions
function submitHoldCart() {
    if (cart.value.length === 0) return;

    router.post(
        '/pos/hold',
        {
            hold_invoice_id: activeHoldId.value,
            cashier_shift_id: props.openShift?.id || null,
            customer_id: selectedCustomerId.value,
            contractor_id: enableContractorUpPrice.value ? selectedContractorId.value : null,
            delivery_mode: deliveryMode.value,
            discount_amount: Number(invoiceDiscount.value || 0),
            shipping_fee: Number(shippingFee.value || 0),
            notes: invoiceNotes.value || null,
            items: cart.value.map((l) => ({
                product_id: l.product_id,
                product_uom_id: l.product_uom_id,
                offcut_id: l.offcut_id,
                qty: Number(l.qty),
                store_unit_price: Number(l.store_unit_price),
                contractor_markup_unit: enableContractorUpPrice.value ? Number(l.contractor_markup_unit || 0) : 0,
                discount_amount: Number(l.discount_amount || 0),
            })),
        },
        {
            preserveScroll: true,
            onSuccess: () => clearCart(),
        }
    );
}

function resumeHoldCart(holdInv) {
    activeHoldId.value = holdInv.id;
    selectedCustomerId.value = holdInv.customer_id;
    enableContractorUpPrice.value = Boolean(holdInv.contractor_id);
    selectedContractorId.value = holdInv.contractor_id;
    deliveryMode.value = holdInv.delivery_status === 'PENDING' ? 'PENDING' : 'IMMEDIATE';
    invoiceDiscount.value = Number(holdInv.discount_amount || 0);
    shippingFee.value = Number(holdInv.shipping_fee || 0);
    invoiceNotes.value = holdInv.notes || '';

    cart.value = holdInv.items
        .map((item) => {
            const fullProd = props.products.find((p) => p.id === item.product_id);
            if (!fullProd) return null;
            return {
                uid: Date.now() + Math.random(),
                product: fullProd,
                product_id: fullProd.id,
                product_uom_id: item.product_uom_id,
                offcut_id: item.offcut_id,
                qty: Number(item.qty),
                store_unit_price: Number(item.store_unit_price),
                contractor_markup_unit: Number(item.contractor_markup_unit || 0),
                discount_amount: Number(item.discount_amount || 0),
                manualPriceOverride: true,
            };
        })
        .filter(Boolean);

    showHoldListModal.value = false;
}

function deleteHoldCart(id) {
    router.delete(`/pos/hold/${id}`, { preserveScroll: true });
}

// Checkout Submission + Owner PIN Retry Flow
function executeCheckout(paymentData, ownerPin = null) {
    lastCheckoutPayments.value = paymentData;
    checkoutProcessing.value = true;

    router.post(
        '/pos/checkout',
        {
            hold_invoice_id: activeHoldId.value,
            warehouse_id: selectedWarehouseId.value,
            cashier_shift_id: props.openShift?.id || null,
            customer_id: selectedCustomerId.value,
            contractor_id: enableContractorUpPrice.value ? selectedContractorId.value : null,
            delivery_mode: deliveryMode.value,
            due_date: paymentData.due_date,
            discount_amount: Number(invoiceDiscount.value || 0),
            shipping_fee: Number(shippingFee.value || 0),
            notes: invoiceNotes.value || null,
            owner_pin: ownerPin,
            items: cart.value.map((l) => ({
                product_id: l.product_id,
                product_uom_id: l.product_uom_id,
                offcut_id: l.offcut_id,
                qty: Number(l.qty),
                store_unit_price: Number(l.store_unit_price),
                contractor_markup_unit: enableContractorUpPrice.value ? Number(l.contractor_markup_unit || 0) : 0,
                discount_amount: Number(l.discount_amount || 0),
            })),
            payments: paymentData.payments,
        },
        {
            preserveScroll: true,
            onSuccess: () => {
                showPaymentModal.value = false;
                showPinModal.value = false;
                clearCart();
            },
            onError: (errors) => {
                if (errors.requires_owner_pin) {
                    pinReasonType.value = errors.requires_owner_pin;
                    pinMessage.value = errors.pin_message;
                    pendingPinCallback.value = (pinVal) => executeCheckout(lastCheckoutPayments.value, pinVal);
                    showPinModal.value = true;
                }
            },
            onFinish: () => {
                checkoutProcessing.value = false;
            },
        }
    );
}

// Void Invoice Action
function promptVoidInvoice(inv) {
    const reason = window.prompt(`Alasan pembatalan (VOID) nota ${inv.invoice_number}:`, 'Salah input item');
    if (!reason) return;

    if (isOwner.value) {
        router.post(`/pos/invoices/${inv.id}/void`, { reason }, { preserveScroll: true });
    } else {
        pinReasonType.value = 'VOID_INVOICE';
        pinMessage.value = `Pembatalan (VOID) nota ${inv.invoice_number} oleh Kasir membutuhkan PIN Owner.`;
        pendingPinCallback.value = (pinVal) => {
            checkoutProcessing.value = true;
            router.post(
                `/pos/invoices/${inv.id}/void`,
                { reason, owner_pin: pinVal },
                {
                    preserveScroll: true,
                    onSuccess: () => {
                        showPinModal.value = false;
                    },
                    onFinish: () => {
                        checkoutProcessing.value = false;
                    },
                }
            );
        };
        showPinModal.value = true;
    }
}

function openReceiptForInvoice(invId) {
    receiptInvoiceId.value = invId;
    showReceiptModal.value = true;
}

// Shift & Operational Cash-Out Forms
const drawers = computed(() => props.financialAccounts.filter((a) => a.account_type === 'CASH_DRAWER'));
const openShiftForm = useForm({
    financial_account_id: drawers.value[0]?.id || '',
    opening_cash: drawers.value[0]?.current_balance || 0,
    notes: '',
});

const closeShiftForm = useForm({
    actual_closing_cash: props.openShift?.expected_closing_cash || 0,
    notes: '',
});

const expenseForm = useForm({
    financial_account_id: props.openShift?.financial_account_id || drawers.value[0]?.id || '',
    cashier_shift_id: props.openShift?.id || null,
    amount: '',
    notes: '',
});

function submitOpenShift() {
    openShiftForm.post('/pos/shifts/open', {
        preserveScroll: true,
        onSuccess: () => {
            showOpenShiftModal.value = false;
        },
    });
}

function submitCloseShift() {
    if (!props.openShift) return;
    closeShiftForm.post(`/pos/shifts/${props.openShift.id}/close`, {
        preserveScroll: true,
        onSuccess: () => {
            showCloseShiftModal.value = false;
        },
    });
}

function submitExpense() {
    expenseForm.cashier_shift_id = props.openShift?.id || null;
    expenseForm.post('/pos/shifts/expense', {
        preserveScroll: true,
        onSuccess: () => {
            showExpenseModal.value = false;
            expenseForm.reset('amount', 'notes');
        },
    });
}

// Keyboard Shortcuts (F2 Search, F9 Checkout)
function handleKeydown(e) {
    if (e.key === 'F2') {
        e.preventDefault();
        searchInputRef.value?.focus();
    } else if (e.key === 'F9' && cart.value.length > 0) {
        e.preventDefault();
        showPaymentModal.value = true;
    }
}

onMounted(() => window.addEventListener('keydown', handleKeydown));
onUnmounted(() => window.removeEventListener('keydown', handleKeydown));

function formatRp(val) {
    return 'Rp ' + Math.round(Number(val) || 0).toLocaleString('id-ID');
}
</script>

<template>
    <Head :title="`POS — ${branch.name}`" />

    <AppLayout>
        <!-- Top Shift & Action Bar -->
        <div class="bg-white border border-slate-200 rounded-xl px-4 py-2.5 mb-3 flex flex-wrap items-center justify-between gap-2 shadow-2xs">
            <div class="flex flex-wrap items-center gap-3 text-xs">
                <template v-if="openShift">
                    <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-md bg-emerald-100 text-emerald-900 font-semibold">
                        ● Shift Aktif: {{ openShift.financial_account?.name }}
                    </span>
                    <span class="text-slate-600">
                        Kas Sistem Laci: <strong>{{ formatRp(openShift.expected_closing_cash) }}</strong>
                    </span>
                </template>
                <template v-else>
                    <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-md bg-amber-100 text-amber-900 font-semibold">
                        ⚠ Belum Buka Shift Kasir
                    </span>
                </template>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <button
                    v-if="!openShift && drawers.length > 0"
                    type="button"
                    @click="showOpenShiftModal = true"
                    class="px-3 py-1.5 rounded-lg bg-emerald-600 hover:bg-emerald-500 text-white text-xs font-semibold cursor-pointer"
                >
                    Buka Shift Laci
                </button>
                <button
                    v-if="openShift"
                    type="button"
                    @click="showExpenseModal = true"
                    class="px-3 py-1.5 rounded-lg border border-slate-300 hover:bg-slate-50 text-xs font-semibold cursor-pointer"
                >
                    Kas Keluar Operasional
                </button>
                <button
                    v-if="openShift"
                    type="button"
                    @click="
                        closeShiftForm.actual_closing_cash = Number(openShift.expected_closing_cash);
                        showCloseShiftModal = true;
                    "
                    class="px-3 py-1.5 rounded-lg border border-rose-300 text-rose-700 hover:bg-rose-50 text-xs font-semibold cursor-pointer"
                >
                    Tutup Shift
                </button>
                <button
                    type="button"
                    @click="showHoldListModal = true"
                    class="px-3 py-1.5 rounded-lg bg-slate-800 text-white text-xs font-semibold cursor-pointer"
                >
                    Hold Cart ({{ holdCarts.length }})
                </button>
                <button
                    type="button"
                    @click="showHistoryModal = true"
                    class="px-3 py-1.5 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-800 text-xs font-semibold cursor-pointer"
                >
                    Riwayat &amp; Struk ({{ recentInvoices.length }})
                </button>
            </div>
        </div>

        <!-- Validation Error Banner -->
        <div
            v-if="$page.props.errors?.pos || $page.props.errors?.void || $page.props.errors?.shift || $page.props.errors?.expense"
            class="mb-3 rounded-xl bg-rose-50 border border-rose-300 px-4 py-2.5 text-xs font-semibold text-rose-900"
        >
            {{ $page.props.errors.pos || $page.props.errors.void || $page.props.errors.shift || $page.props.errors.expense }}
        </div>

        <!-- Main Split POS Grid -->
        <div class="grid grid-cols-1 lg:grid-cols-12 gap-4 items-start">
            <!-- LEFT: Catalog & Fast Search (7 Cols) -->
            <div class="lg:col-span-7 bg-white border border-slate-200 rounded-2xl p-4 shadow-2xs space-y-3">
                <div class="grid grid-cols-1 sm:grid-cols-12 gap-2.5">
                    <div class="sm:col-span-8">
                        <input
                            ref="searchInputRef"
                            v-model="searchQuery"
                            @keydown.enter.prevent="handleSearchEnter"
                            type="text"
                            placeholder="[F2] Ketik Kode Cepat (SMN-TR50, PVC-RCK4, PAKU-5) / Scan Barcode + Enter..."
                            class="w-full rounded-xl border border-slate-300 px-3.5 py-2.5 text-xs font-medium focus:outline-none focus:border-orange-500"
                        />
                    </div>
                    <div class="sm:col-span-4">
                        <select
                            v-model="selectedWarehouseId"
                            class="w-full rounded-xl border border-slate-300 bg-slate-50 px-3 py-2.5 text-xs font-semibold"
                        >
                            <option v-for="wh in warehouses" :key="wh.id" :value="wh.id">
                                Gudang: {{ wh.code }} ({{ wh.type === 'STOREFRONT' ? 'Etalase' : 'Gudang' }})
                            </option>
                        </select>
                    </div>
                </div>

                <!-- Category Pills -->
                <div class="flex items-center gap-1.5 overflow-x-auto pb-1">
                    <button
                        type="button"
                        @click="selectedCategoryId = null"
                        :class="[
                            'px-3 py-1 rounded-full text-xs font-semibold whitespace-nowrap cursor-pointer',
                            selectedCategoryId === null ? 'bg-slate-900 text-white' : 'bg-slate-100 text-slate-700 hover:bg-slate-200',
                        ]"
                    >
                        Semua Material
                    </button>
                    <button
                        v-for="cat in categories"
                        :key="cat.id"
                        type="button"
                        @click="selectedCategoryId = cat.id"
                        :class="[
                            'px-3 py-1 rounded-full text-xs font-semibold whitespace-nowrap cursor-pointer',
                            selectedCategoryId === cat.id ? 'bg-orange-600 text-white' : 'bg-slate-100 text-slate-700 hover:bg-slate-200',
                        ]"
                    >
                        {{ cat.name }}
                    </button>
                </div>

                <!-- Product Cards -->
                <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-3 gap-2.5 max-h-[65vh] overflow-y-auto pr-1">
                    <button
                        v-for="prod in filteredProducts"
                        :key="prod.id"
                        type="button"
                        @click="addToCart(prod)"
                        class="text-left rounded-xl border border-slate-200 hover:border-orange-500 hover:bg-orange-50/30 p-3 transition flex flex-col justify-between gap-2 cursor-pointer"
                    >
                        <div>
                            <div class="flex items-center justify-between gap-1">
                                <span class="font-mono text-[11px] font-bold px-1.5 py-0.5 rounded bg-slate-900 text-orange-300">
                                    {{ prod.short_code }}
                                </span>
                                <span
                                    v-if="prod.is_cuttable"
                                    class="text-[10px] font-bold px-1.5 py-0.5 rounded bg-sky-100 text-sky-800"
                                >
                                    POTONGAN ({{ getWarehouseOffcuts(prod).length }} sisa)
                                </span>
                            </div>

                            <div class="font-semibold text-xs text-slate-900 mt-1.5 line-clamp-2">
                                {{ prod.name }}
                            </div>
                        </div>

                        <div class="pt-1.5 border-t border-slate-100">
                            <div class="flex items-baseline justify-between">
                                <span class="text-xs font-black text-orange-600">
                                    {{ formatRp(getDefaultUom(prod)?.prices?.[activeTier] || 0) }}
                                </span>
                                <span class="text-[11px] text-slate-500 font-semibold">
                                    / {{ getDefaultUom(prod)?.unit_code }}
                                </span>
                            </div>

                            <div class="flex items-center justify-between text-[11px] text-slate-500 mt-1">
                                <span>
                                    Stok: <strong>{{ getWarehouseAvailableBase(prod).toLocaleString('id-ID') }}</strong> {{ prod.base_unit_code }}
                                </span>
                                <!-- Strict RBAC: Only OWNER receives & sees weighted_avg_cost -->
                                <span v-if="isOwner && prod.weighted_avg_cost !== undefined" class="text-[10px] text-emerald-700 font-mono">
                                    HPP: {{ formatRp(prod.weighted_avg_cost) }}/{{ prod.base_unit_code }}
                                </span>
                            </div>
                        </div>
                    </button>
                </div>
            </div>

            <!-- RIGHT: Cart, Tier, Up-Price Pemborong, & Totals (5 Cols) -->
            <div class="lg:col-span-5 bg-white border border-slate-200 rounded-2xl p-4 shadow-2xs flex flex-col gap-3">
                <!-- Customer & Delivery Mode -->
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                    <div>
                        <label class="block text-[11px] font-bold uppercase text-slate-500 mb-1">
                            Pelanggan (Tier: {{ activeTier }})
                        </label>
                        <select
                            v-model="selectedCustomerId"
                            class="w-full rounded-lg border border-slate-300 px-2.5 py-2 text-xs font-semibold"
                        >
                            <option :value="null">Pelanggan Umum (RETAIL - Tunai)</option>
                            <option v-for="c in customers" :key="c.id" :value="c.id">
                                [{{ c.tier }}] {{ c.name }}
                            </option>
                        </select>
                    </div>

                    <div>
                        <label class="block text-[11px] font-bold uppercase text-slate-500 mb-1">
                            Metode Pengiriman Barang
                        </label>
                        <select
                            v-model="deliveryMode"
                            class="w-full rounded-lg border border-slate-300 px-2.5 py-2 text-xs font-semibold"
                        >
                            <option value="IMMEDIATE">Ambil Langsung (Potong Stok)</option>
                            <option value="PENDING">Barang Titip / Kirim Bertahap (Reservasi)</option>
                        </select>
                    </div>
                </div>

                <!-- Selected Customer Credit Info -->
                <div v-if="selectedCustomer" class="rounded-lg bg-slate-50 border border-slate-200 px-3 py-2 flex flex-wrap justify-between gap-2 text-[11px]">
                    <span>Kasbon Aktif: <strong class="text-rose-700">{{ formatRp(selectedCustomer.current_ar_balance) }}</strong></span>
                    <span>Limit: <strong>{{ formatRp(selectedCustomer.credit_limit) }}</strong></span>
                    <span>Deposit: <strong class="text-emerald-700">{{ formatRp(selectedCustomer.deposit_balance) }}</strong></span>
                </div>

                <!-- Contractor Up-Price Toggle -->
                <div class="rounded-xl border border-amber-200 bg-amber-50/60 p-2.5 space-y-2">
                    <label class="flex items-center justify-between cursor-pointer">
                        <span class="text-xs font-bold text-amber-950">
                            Titipan Selisih Nota Pemborong (Up-Price)
                        </span>
                        <input v-model="enableContractorUpPrice" type="checkbox" class="rounded text-orange-600" />
                    </label>

                    <div v-if="enableContractorUpPrice">
                        <select
                            v-model="selectedContractorId"
                            class="w-full rounded-lg border border-amber-300 bg-white px-2.5 py-1.5 text-xs font-semibold"
                        >
                            <option v-for="ctr in contractorCandidates" :key="ctr.id" :value="ctr.id">
                                Pemborong: {{ ctr.name }} (Saldo Cair: {{ formatRp(ctr.markup_payable_balance) }})
                            </option>
                        </select>
                    </div>
                </div>

                <!-- Cart Items List -->
                <div v-if="cart.length === 0" class="py-12 text-center text-xs text-slate-400 border border-dashed border-slate-200 rounded-xl">
                    Keranjang masih kosong. Klik produk di kiri atau ketik kode cepat lalu tekan Enter.
                </div>

                <div v-else class="space-y-2.5 max-h-[42vh] overflow-y-auto pr-1">
                    <div
                        v-for="(line, idx) in cart"
                        :key="line.uid"
                        class="rounded-xl border border-slate-200 p-3 space-y-2 bg-slate-50/50"
                    >
                        <div class="flex items-start justify-between gap-2">
                            <div>
                                <span class="font-mono text-[10px] font-bold text-orange-600">{{ line.product.short_code }}</span>
                                <div class="text-xs font-bold text-slate-900">{{ line.product.name }}</div>
                            </div>
                            <button
                                type="button"
                                @click="removeCartLine(idx)"
                                class="text-xs text-rose-600 hover:text-rose-800 font-bold px-1.5 cursor-pointer"
                            >
                                ✕
                            </button>
                        </div>

                        <!-- Qty + UoM Switcher + Harga Toko -->
                        <div class="grid grid-cols-12 gap-2 items-end">
                            <div class="col-span-3">
                                <label class="block text-[10px] font-semibold text-slate-500">Qty</label>
                                <input
                                    v-model.number="line.qty"
                                    type="number"
                                    min="0.0001"
                                    step="any"
                                    class="w-full rounded-lg border border-slate-300 bg-white px-2 py-1.5 text-xs font-bold"
                                />
                            </div>

                            <div class="col-span-4">
                                <label class="block text-[10px] font-semibold text-slate-500">Satuan (UoM)</label>
                                <select
                                    v-model="line.product_uom_id"
                                    @change="onLineUomChange(line)"
                                    class="w-full rounded-lg border border-slate-300 bg-white px-2 py-1.5 text-xs font-semibold"
                                >
                                    <option v-for="u in line.product.uoms" :key="u.id" :value="u.id">
                                        {{ u.unit_code }} ({{ u.conversion_rate }} {{ line.product.base_unit_code }})
                                    </option>
                                </select>
                            </div>

                            <div class="col-span-5">
                                <label class="block text-[10px] font-semibold text-slate-500">Harga Toko / Satuan</label>
                                <input
                                    v-model.number="line.store_unit_price"
                                    @input="line.manualPriceOverride = true"
                                    type="number"
                                    min="0"
                                    step="any"
                                    :class="[
                                        'w-full rounded-lg border bg-white px-2 py-1.5 text-xs font-bold text-right',
                                        isLineBelowMinMargin(line) ? 'border-rose-500 text-rose-700' : 'border-slate-300',
                                    ]"
                                />
                            </div>
                        </div>

                        <!-- Cuttable Off-Cut Selector -->
                        <div v-if="line.product.is_cuttable" class="pt-1">
                            <select
                                v-model="line.offcut_id"
                                @change="onLineOffcutChange(line)"
                                class="w-full rounded-lg border border-sky-300 bg-sky-50 px-2.5 py-1.5 text-[11px] font-medium text-sky-950"
                            >
                                <option :value="null">
                                    Alokasi Potongan Otomatis (Cari sisa potongan terdekat dulu, baru potong utuh)
                                </option>
                                <option
                                    v-for="off in getWarehouseOffcuts(line.product)"
                                    :key="off.id"
                                    :value="off.id"
                                >
                                    Pakai Sisa Potongan #{{ off.id }} — Panjang {{ off.length_base }} {{ line.product.base_unit_code }}
                                </option>
                            </select>
                        </div>

                        <!-- Contractor Up-Price per Item -->
                        <div v-if="enableContractorUpPrice" class="grid grid-cols-2 gap-2 pt-1">
                            <div>
                                <label class="block text-[10px] font-semibold text-amber-800">+ Up-Price Pemborong / UoM</label>
                                <input
                                    v-model.number="line.contractor_markup_unit"
                                    type="number"
                                    min="0"
                                    step="any"
                                    class="w-full rounded-lg border border-amber-300 bg-amber-50 px-2 py-1 text-xs font-bold text-right"
                                />
                            </div>
                            <div class="text-right flex flex-col justify-end">
                                <span class="text-[10px] text-slate-500">Harga Tercetak di Nota:</span>
                                <span class="text-xs font-black text-amber-900">{{ formatRp(getLinePrintedUnitPrice(line)) }}</span>
                            </div>
                        </div>

                        <!-- Margin Guard Warning & Subtotal -->
                        <div class="flex items-center justify-between pt-1 border-t border-slate-200/70 text-xs">
                            <div>
                                <span v-if="isLineBelowMinMargin(line)" class="text-[11px] font-bold text-rose-600">
                                    ⚠ Margin Guard (&lt; {{ formatRp(getLineMinAllowedPrice(line)) }}) — Butuh PIN Owner
                                </span>
                            </div>
                            <div class="font-bold text-slate-900">
                                Subtotal: {{ formatRp(getLinePrintedSubtotal(line)) }}
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Discount, Shipping & Totals -->
                <div class="border-t border-slate-200 pt-3 space-y-2">
                    <div class="grid grid-cols-2 gap-2">
                        <div>
                            <label class="block text-[10px] font-semibold text-slate-500">Diskon Nota (Rp)</label>
                            <input
                                v-model.number="invoiceDiscount"
                                type="number"
                                min="0"
                                class="w-full rounded-lg border border-slate-300 px-2.5 py-1.5 text-xs text-right font-semibold"
                            />
                        </div>
                        <div>
                            <label class="block text-[10px] font-semibold text-slate-500">Ongkos Kirim Armada (Rp)</label>
                            <input
                                v-model.number="shippingFee"
                                type="number"
                                min="0"
                                class="w-full rounded-lg border border-slate-300 px-2.5 py-1.5 text-xs text-right font-semibold"
                            />
                        </div>
                    </div>

                    <div class="bg-slate-900 text-white rounded-xl p-3.5 space-y-1">
                        <div v-if="cartContractorMarkupTotal > 0" class="flex justify-between text-[11px] text-amber-300">
                            <span>Omzet Toko: {{ formatRp(cartStoreSubtotal - invoiceDiscount + shippingFee) }}</span>
                            <span>Up-Price: {{ formatRp(cartContractorMarkupTotal) }}</span>
                        </div>
                        <div class="flex items-baseline justify-between">
                            <span class="text-xs font-semibold text-slate-300">TOTAL CETAK NOTA</span>
                            <span class="text-xl font-black text-orange-400">{{ formatRp(cartGrandTotal) }}</span>
                        </div>
                    </div>

                    <div class="grid grid-cols-12 gap-2">
                        <button
                            type="button"
                            :disabled="cart.length === 0"
                            @click="clearCart"
                            class="col-span-3 py-2.5 rounded-xl border border-slate-300 text-xs font-semibold disabled:opacity-40 cursor-pointer"
                        >
                            Reset
                        </button>
                        <button
                            type="button"
                            :disabled="cart.length === 0"
                            @click="submitHoldCart"
                            class="col-span-4 py-2.5 rounded-xl bg-slate-800 hover:bg-slate-700 text-white text-xs font-semibold disabled:opacity-40 cursor-pointer"
                        >
                            Tahan (Hold)
                        </button>
                        <button
                            type="button"
                            :disabled="cart.length === 0 || (deliveryMode === 'PENDING' && !selectedCustomerId)"
                            @click="showPaymentModal = true"
                            class="col-span-5 py-2.5 rounded-xl bg-orange-600 hover:bg-orange-500 text-white text-xs font-bold disabled:opacity-40 cursor-pointer"
                        >
                            Bayar [F9]
                        </button>
                    </div>
                    <p v-if="deliveryMode === 'PENDING' && !selectedCustomerId" class="text-[11px] text-rose-600 font-semibold">
                        * Pilih pelanggan terlebih dahulu untuk transaksi Barang Titip.
                    </p>
                </div>
            </div>
        </div>

        <!-- Split Payment Modal -->
        <SplitPaymentModal
            :show="showPaymentModal"
            :grand-total="cartGrandTotal"
            :store-subtotal="cartStoreSubtotal"
            :contractor-markup-total="cartContractorMarkupTotal"
            :discount-amount="Number(invoiceDiscount || 0)"
            :shipping-fee="Number(shippingFee || 0)"
            :customer="selectedCustomer"
            :financial-accounts="financialAccounts"
            :open-shift="openShift"
            :processing="checkoutProcessing"
            @close="showPaymentModal = false"
            @confirm="(data) => executeCheckout(data, null)"
        />

        <!-- Owner PIN Approval Modal -->
        <OwnerPinModal
            :show="showPinModal"
            :reason-type="pinReasonType"
            :message="pinMessage"
            :processing="checkoutProcessing"
            @close="showPinModal = false"
            @approve="(pin) => pendingPinCallback && pendingPinCallback(pin)"
        />

        <!-- Thermal Receipt Preview & RawBT / Browser Kiosk Print Modal -->
        <ThermalReceiptModal
            :show="showReceiptModal"
            :invoice-id="receiptInvoiceId"
            :default-width="branch.thermal_paper_width"
            @close="showReceiptModal = false"
        />

        <!-- Hold Carts Modal -->
        <div v-if="showHoldListModal" class="fixed inset-0 z-40 bg-slate-950/60 flex items-center justify-center p-4">
            <div class="bg-white rounded-2xl w-full max-w-lg overflow-hidden shadow-xl">
                <div class="px-5 py-3.5 bg-slate-900 text-white flex justify-between items-center">
                    <h3 class="font-bold text-sm">Daftar Keranjang Ditahan (HOLD)</h3>
                    <button type="button" @click="showHoldListModal = false" class="text-xs cursor-pointer">✕</button>
                </div>
                <div class="p-4 max-h-[70vh] overflow-y-auto space-y-2.5">
                    <div v-if="holdCarts.length === 0" class="text-center text-xs text-slate-400 py-8">
                        Tidak ada keranjang HOLD saat ini.
                    </div>
                    <div
                        v-for="h in holdCarts"
                        :key="h.id"
                        class="border border-slate-200 rounded-xl p-3 flex items-center justify-between gap-2"
                    >
                        <div class="text-xs">
                            <div class="font-bold">{{ h.invoice_number }}</div>
                            <div class="text-slate-500">
                                {{ h.customer?.name || 'Pelanggan Umum' }} · {{ h.items.length }} item · {{ formatRp(h.grand_total) }}
                            </div>
                        </div>
                        <div class="flex items-center gap-1.5">
                            <button
                                type="button"
                                @click="resumeHoldCart(h)"
                                class="px-3 py-1.5 rounded-lg bg-orange-600 text-white text-xs font-semibold cursor-pointer"
                            >
                                Panggil
                            </button>
                            <button
                                type="button"
                                @click="deleteHoldCart(h.id)"
                                class="px-2.5 py-1.5 rounded-lg bg-rose-50 text-rose-700 text-xs font-semibold cursor-pointer"
                            >
                                Hapus
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Recent Invoices & Reprint / Void Modal -->
        <div v-if="showHistoryModal" class="fixed inset-0 z-40 bg-slate-950/60 flex items-center justify-center p-4">
            <div class="bg-white rounded-2xl w-full max-w-2xl overflow-hidden shadow-xl">
                <div class="px-5 py-3.5 bg-slate-900 text-white flex justify-between items-center">
                    <h3 class="font-bold text-sm">Riwayat Nota Terakhir &amp; Cetak Ulang Thermal</h3>
                    <button type="button" @click="showHistoryModal = false" class="text-xs cursor-pointer">✕</button>
                </div>
                <div class="p-4 max-h-[75vh] overflow-y-auto space-y-2">
                    <div v-if="recentInvoices.length === 0" class="text-center text-xs text-slate-400 py-8">
                        Belum ada transaksi pada cabang ini.
                    </div>
                    <div
                        v-for="inv in recentInvoices"
                        :key="inv.id"
                        class="border border-slate-200 rounded-xl p-3 flex flex-wrap items-center justify-between gap-2 text-xs"
                    >
                        <div>
                            <div class="flex items-center gap-2">
                                <span class="font-bold">{{ inv.invoice_number }}</span>
                                <span class="px-1.5 py-0.5 rounded bg-slate-100 font-mono text-[10px]">
                                    #{{ String(inv.daily_queue_no).padStart(3, '0') }}
                                </span>
                                <span
                                    :class="[
                                        'px-1.5 py-0.5 rounded text-[10px] font-bold',
                                        inv.status === 'VOID' ? 'bg-rose-100 text-rose-800' : 'bg-emerald-100 text-emerald-800',
                                    ]"
                                >
                                    {{ inv.status }} / {{ inv.payment_status }}
                                </span>
                            </div>
                            <div class="text-slate-500 mt-0.5">
                                {{ inv.customer?.name || 'Pelanggan Umum' }} · {{ formatRp(inv.grand_total) }} · Dicetak {{ inv.print_count }}x
                            </div>
                        </div>
                        <div class="flex items-center gap-1.5">
                            <button
                                type="button"
                                @click="openReceiptForInvoice(inv.id)"
                                class="px-3 py-1.5 rounded-lg bg-slate-900 text-white font-semibold cursor-pointer"
                            >
                                Lihat / Cetak Struk
                            </button>
                            <button
                                v-if="inv.status === 'COMPLETED'"
                                type="button"
                                @click="promptVoidInvoice(inv)"
                                class="px-2.5 py-1.5 rounded-lg border border-rose-300 text-rose-700 font-semibold cursor-pointer"
                            >
                                VOID
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Open Shift Modal -->
        <div v-if="showOpenShiftModal" class="fixed inset-0 z-40 bg-slate-950/60 flex items-center justify-center p-4">
            <form @submit.prevent="submitOpenShift" class="bg-white rounded-2xl w-full max-w-md p-5 space-y-3 shadow-xl">
                <h3 class="font-bold text-sm">Buka Shift Laci Kasir</h3>
                <div>
                    <label class="block text-xs font-semibold mb-1">Pilih Laci Kasir</label>
                    <select v-model="openShiftForm.financial_account_id" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-xs">
                        <option v-for="d in drawers" :key="d.id" :value="d.id">
                            {{ d.name }} (Saldo: {{ formatRp(d.current_balance) }})
                        </option>
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-semibold mb-1">Modal Awal Fisik Laci (Rp)</label>
                    <input v-model.number="openShiftForm.opening_cash" type="number" min="0" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-xs font-bold" />
                </div>
                <div class="flex justify-end gap-2 pt-2">
                    <button type="button" @click="showOpenShiftModal = false" class="px-3 py-1.5 rounded-lg border text-xs cursor-pointer">Batal</button>
                    <button type="submit" class="px-4 py-1.5 rounded-lg bg-emerald-600 text-white text-xs font-bold cursor-pointer">Buka Shift</button>
                </div>
            </form>
        </div>

        <!-- Close Shift Modal -->
        <div v-if="showCloseShiftModal && openShift" class="fixed inset-0 z-40 bg-slate-950/60 flex items-center justify-center p-4">
            <form @submit.prevent="submitCloseShift" class="bg-white rounded-2xl w-full max-w-md p-5 space-y-3 shadow-xl">
                <h3 class="font-bold text-sm">Tutup Shift Kasir</h3>
                <div class="text-xs bg-slate-50 p-3 rounded-lg border">
                     Kas Sistem Diharapkan: <strong>{{ formatRp(openShift.expected_closing_cash) }}</strong>
                </div>
                <div>
                    <label class="block text-xs font-semibold mb-1">Uang Tunai Fisik Aktual di Laci (Rp)</label>
                    <input v-model.number="closeShiftForm.actual_closing_cash" type="number" min="0" required class="w-full rounded-lg border border-slate-300 px-3 py-2 text-xs font-bold" />
                </div>
                <div>
                    <label class="block text-xs font-semibold mb-1">Catatan Tutup Shift</label>
                    <input v-model="closeShiftForm.notes" type="text" placeholder="Opsional" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-xs" />
                </div>
                <div class="flex justify-end gap-2 pt-2">
                    <button type="button" @click="showCloseShiftModal = false" class="px-3 py-1.5 rounded-lg border text-xs cursor-pointer">Batal</button>
                    <button type="submit" class="px-4 py-1.5 rounded-lg bg-rose-600 text-white text-xs font-bold cursor-pointer">Tutup Shift Sekarang</button>
                </div>
            </form>
        </div>

        <!-- Operational Cash-Out Modal -->
        <div v-if="showExpenseModal" class="fixed inset-0 z-40 bg-slate-950/60 flex items-center justify-center p-4">
            <form @submit.prevent="submitExpense" class="bg-white rounded-2xl w-full max-w-md p-5 space-y-3 shadow-xl">
                <h3 class="font-bold text-sm">Catat Pengeluaran Operasional dari Laci</h3>
                <div>
                    <label class="block text-xs font-semibold mb-1">Nominal (Rp)</label>
                    <input v-model.number="expenseForm.amount" type="number" min="1" required class="w-full rounded-lg border border-slate-300 px-3 py-2 text-xs font-bold" />
                </div>
                <div>
                    <label class="block text-xs font-semibold mb-1">Keterangan (Bensin, Makan, Listrik, dll.)</label>
                    <input v-model="expenseForm.notes" type="text" required placeholder="Contoh: Beli bensin pick-up Rp 50.000" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-xs" />
                </div>
                <div class="flex justify-end gap-2 pt-2">
                    <button type="button" @click="showExpenseModal = false" class="px-3 py-1.5 rounded-lg border text-xs cursor-pointer">Batal</button>
                    <button type="submit" class="px-4 py-1.5 rounded-lg bg-slate-900 text-white text-xs font-bold cursor-pointer">Simpan Kas Keluar</button>
                </div>
            </form>
        </div>
    </AppLayout>
</template>
