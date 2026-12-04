<script setup>
import { computed, ref } from 'vue';
import { Head, useForm, usePage } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';

const props = defineProps({
    suppliers: Array,
    warehouses: Array,
    financialAccounts: Array,
    products: Array,
    purchaseOrders: Array,
    receipts: Array,
    supplierPayments: Array,
});

const page = usePage();
const isOwner = computed(() => Boolean(page.props.auth?.user?.is_owner));
const activeTab = ref('receive'); // receive | list | po

const firstProd = props.products?.[0];
const firstUom = firstProd?.uoms?.find((u) => u.is_default_purchase) || firstProd?.uoms?.[0];

const receiveForm = useForm({
    supplier_id: props.suppliers?.[0]?.id || '',
    warehouse_id: props.warehouses?.[0]?.id || '',
    purchase_order_id: '',
    supplier_invoice_number: '',
    pricing_status: 'PRICED',
    unloading_cost: 0,
    unloading_account_id: props.financialAccounts?.[0]?.id || '',
    notes: '',
    items: [
        {
            product_id: firstProd?.id || '',
            product_uom_id: firstUom?.id || '',
            paid_qty: 10,
            bonus_qty: 0,
            rejected_qty: 0,
            unit_cost: 50000,
        },
    ],
});

function getProductUoms(productId) {
    const p = props.products.find((x) => x.id === Number(productId));
    return p ? p.uoms : [];
}

function onReceiveProductChange(line) {
    const uoms = getProductUoms(line.product_id);
    const def = uoms.find((u) => u.is_default_purchase) || uoms[0];
    if (def) line.product_uom_id = def.id;
}

function addReceiveItem() {
    receiveForm.items.push({
        product_id: firstProd?.id || '',
        product_uom_id: firstUom?.id || '',
        paid_qty: 1,
        bonus_qty: 0,
        rejected_qty: 0,
        unit_cost: 0,
    });
}

function submitReceive() {
    receiveForm
        .transform((data) => ({
            ...data,
            purchase_order_id: data.purchase_order_id || null,
            unloading_account_id: Number(data.unloading_cost) > 0 ? data.unloading_account_id : null,
        }))
        .post('/purchases/receipts', { preserveScroll: true });
}

// Finalize UNPRICED Receipt Modal
const finalizingReceipt = ref(null);
const finalizeForm = useForm({
    supplier_invoice_number: '',
    due_date: '',
    items: [],
});

function openFinalizeModal(rec) {
    finalizingReceipt.value = rec;
    finalizeForm.supplier_invoice_number = rec.supplier_invoice_number || '';
    finalizeForm.due_date = rec.due_date || '';
    finalizeForm.items = rec.items.map((it) => ({
        purchase_receipt_item_id: it.id,
        product_name: it.product?.name,
        paid_qty: Number(it.paid_qty),
        bonus_qty: Number(it.bonus_qty),
        unit_code: it.product_uom?.unit?.code,
        unit_cost: 50000,
    }));
}

function submitFinalizePrice() {
    if (!finalizingReceipt.value) return;
    finalizeForm.post(`/purchases/receipts/${finalizingReceipt.value.id}/finalize-price`, {
        preserveScroll: true,
        onSuccess: () => {
            finalizingReceipt.value = null;
        },
    });
}

// Pay Supplier Invoice (Owner Only)
const payingReceipt = ref(null);
const paySupplierForm = useForm({
    supplier_id: '',
    financial_account_id: props.financialAccounts?.[0]?.id || '',
    payment_method: 'TRANSFER',
    amount: 0,
    reference_no: '',
    notes: '',
    allocations: [],
});

function openPaySupplierModal(rec) {
    const remaining = Math.max(0, Number(rec.total_amount) - Number(rec.paid_amount));
    payingReceipt.value = rec;
    paySupplierForm.supplier_id = rec.supplier_id;
    paySupplierForm.amount = remaining;
    paySupplierForm.allocations = [
        {
            purchase_receipt_id: rec.id,
            allocated_amount: remaining,
        },
    ];
}

function submitPaySupplier() {
    paySupplierForm
        .transform((data) => ({
            ...data,
            allocations: [{ purchase_receipt_id: payingReceipt.value.id, allocated_amount: Number(data.amount) }],
        }))
        .post('/purchases/supplier-payments', {
            preserveScroll: true,
            onSuccess: () => {
                payingReceipt.value = null;
            },
        });
}

// PO Form
const poForm = useForm({
    supplier_id: props.suppliers?.[0]?.id || '',
    notes: '',
    items: [
        {
            product_id: firstProd?.id || '',
            product_uom_id: firstUom?.id || '',
            ordered_qty: 50,
            estimated_unit_cost: 50000,
        },
    ],
});

function submitPo() {
    poForm.post('/purchases/orders', { preserveScroll: true });
}

function formatRp(val) {
    return 'Rp ' + Math.round(Number(val) || 0).toLocaleString('id-ID');
}
</script>

<template>
    <Head title="Penerimaan Barang Supplier & HPP" />

    <AppLayout>
        <div class="space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h1 class="text-lg font-bold text-slate-900">Penerimaan Barang Supplier, Barang Bonus &amp; HPP Rata-Rata</h1>
                    <p class="text-xs text-slate-500">
                        Mendukung barang datang duluan tanpa harga (`UNPRICED`), barang bonus gratis, barang rusak ditolak, upah kuli bongkar, &amp; kalkulasi otomatis HPP.
                    </p>
                </div>

                <div class="flex items-center gap-1.5 bg-white p-1 rounded-xl border border-slate-200 text-xs">
                    <button
                        type="button"
                        @click="activeTab = 'receive'"
                        :class="['px-3 py-1.5 rounded-lg font-semibold cursor-pointer', activeTab === 'receive' ? 'bg-slate-900 text-white' : 'text-slate-600']"
                    >
                        Terima Barang (GRN)
                    </button>
                    <button
                        type="button"
                        @click="activeTab = 'list'"
                        :class="['px-3 py-1.5 rounded-lg font-semibold cursor-pointer', activeTab === 'list' ? 'bg-slate-900 text-white' : 'text-slate-600']"
                    >
                        Daftar Penerimaan ({{ receipts.length }})
                    </button>
                    <button
                        type="button"
                        @click="activeTab = 'po'"
                        :class="['px-3 py-1.5 rounded-lg font-semibold cursor-pointer', activeTab === 'po' ? 'bg-slate-900 text-white' : 'text-slate-600']"
                    >
                        Purchase Order ({{ purchaseOrders.length }})
                    </button>
                </div>
            </div>

            <div
                v-if="$page.props.errors?.purchase"
                class="rounded-xl bg-rose-50 border border-rose-300 px-4 py-2.5 text-xs font-semibold text-rose-900"
            >
                {{ $page.props.errors.purchase }}
            </div>

            <!-- TAB 1: Receive Goods -->
            <form v-if="activeTab === 'receive'" @submit.prevent="submitReceive" class="bg-white border border-slate-200 rounded-2xl p-5 space-y-4 text-xs">
                <div class="grid grid-cols-1 sm:grid-cols-4 gap-3">
                    <div>
                        <label class="block font-semibold text-slate-600 mb-1">Supplier</label>
                        <select v-model="receiveForm.supplier_id" required class="w-full rounded-lg border border-slate-300 px-2.5 py-2">
                            <option v-for="s in suppliers" :key="s.id" :value="s.id">{{ s.name }}</option>
                        </select>
                    </div>
                    <div>
                        <label class="block font-semibold text-slate-600 mb-1">Gudang Bongkar</label>
                        <select v-model="receiveForm.warehouse_id" required class="w-full rounded-lg border border-slate-300 px-2.5 py-2">
                            <option v-for="w in warehouses" :key="w.id" :value="w.id">{{ w.code }} — {{ w.name }}</option>
                        </select>
                    </div>
                    <div>
                        <label class="block font-semibold text-slate-600 mb-1">Status Faktur Harga</label>
                        <select v-model="receiveForm.pricing_status" class="w-full rounded-lg border border-slate-300 px-2.5 py-2 font-bold">
                            <option value="PRICED">PRICED (Ada Nota Harga)</option>
                            <option value="UNPRICED">UNPRICED (Surat Jalan Dulu)</option>
                        </select>
                    </div>
                    <div>
                        <label class="block font-semibold text-slate-600 mb-1">No Faktur / SJ Supplier</label>
                        <input v-model="receiveForm.supplier_invoice_number" type="text" placeholder="FAK-SUP-001" class="w-full rounded-lg border border-slate-300 px-2.5 py-2" />
                    </div>
                </div>

                <!-- Unloading Cost (Upah Kuli Bongkar) -->
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 bg-amber-50/60 border border-amber-200 rounded-xl p-3">
                    <div>
                        <label class="block font-semibold text-amber-900 mb-1">Upah Kuli Bongkar Truk (Rp)</label>
                        <input v-model.number="receiveForm.unloading_cost" type="number" min="0" class="w-full rounded-lg border border-amber-300 bg-white px-2.5 py-1.5 font-bold" />
                    </div>
                    <div v-if="Number(receiveForm.unloading_cost) > 0">
                        <label class="block font-semibold text-amber-900 mb-1">Dibayar dari Akun Kas Cabang</label>
                        <select v-model="receiveForm.unloading_account_id" class="w-full rounded-lg border border-amber-300 bg-white px-2.5 py-1.5">
                            <option v-for="a in financialAccounts" :key="a.id" :value="a.id">{{ a.name }}</option>
                        </select>
                    </div>
                    <div>
                        <label class="block font-semibold text-amber-900 mb-1">Catatan Penerimaan</label>
                        <input v-model="receiveForm.notes" type="text" placeholder="Opsional" class="w-full rounded-lg border border-amber-300 bg-white px-2.5 py-1.5" />
                    </div>
                </div>

                <!-- Receipt Items -->
                <div class="space-y-2">
                    <div
                        v-for="(line, idx) in receiveForm.items"
                        :key="idx"
                        class="grid grid-cols-1 sm:grid-cols-12 gap-2 items-end bg-slate-50 border border-slate-200 rounded-xl p-3"
                    >
                        <div class="sm:col-span-4">
                            <label class="block text-[10px] font-semibold text-slate-500">Material</label>
                            <select v-model="line.product_id" @change="onReceiveProductChange(line)" class="w-full rounded border border-slate-300 bg-white px-2 py-1.5 font-semibold">
                                <option v-for="p in products" :key="p.id" :value="p.id">
                                    {{ p.short_code }} — {{ p.name }}
                                    <template v-if="isOwner && p.weighted_avg_cost !== undefined"> (HPP: {{ formatRp(p.weighted_avg_cost) }}/{{ p.base_unit_code }})</template>
                                </option>
                            </select>
                        </div>
                        <div class="sm:col-span-2">
                            <label class="block text-[10px] font-semibold text-slate-500">UoM Beli</label>
                            <select v-model="line.product_uom_id" class="w-full rounded border border-slate-300 bg-white px-2 py-1.5">
                                <option v-for="u in getProductUoms(line.product_id)" :key="u.id" :value="u.id">
                                    {{ u.unit_code }} (x{{ u.conversion_rate }})
                                </option>
                            </select>
                        </div>
                        <div class="sm:col-span-1">
                            <label class="block text-[10px] font-semibold text-slate-500">Qty Bayar</label>
                            <input v-model.number="line.paid_qty" type="number" min="0" step="any" class="w-full rounded border border-slate-300 bg-white px-2 py-1.5 font-bold" />
                        </div>
                        <div class="sm:col-span-1">
                            <label class="block text-[10px] font-semibold text-emerald-700">Qty Bonus</label>
                            <input v-model.number="line.bonus_qty" type="number" min="0" step="any" class="w-full rounded border border-emerald-300 bg-emerald-50 px-2 py-1.5 font-bold" />
                        </div>
                        <div class="sm:col-span-1">
                            <label class="block text-[10px] font-semibold text-rose-700">Ditolak</label>
                            <input v-model.number="line.rejected_qty" type="number" min="0" step="any" class="w-full rounded border border-rose-300 bg-rose-50 px-2 py-1.5" />
                        </div>
                        <div class="sm:col-span-2">
                            <label class="block text-[10px] font-semibold text-slate-500">Harga Beli / UoM</label>
                            <input
                                v-model.number="line.unit_cost"
                                :disabled="receiveForm.pricing_status === 'UNPRICED'"
                                type="number"
                                min="0"
                                step="any"
                                class="w-full rounded border border-slate-300 bg-white disabled:bg-slate-200 px-2 py-1.5 font-bold text-right"
                            />
                        </div>
                        <div class="sm:col-span-1 flex justify-end">
                            <button
                                v-if="receiveForm.items.length > 1"
                                type="button"
                                @click="receiveForm.items.splice(idx, 1)"
                                class="px-2 py-1.5 rounded bg-rose-100 text-rose-700 font-bold cursor-pointer"
                            >
                                ✕
                            </button>
                        </div>
                    </div>

                    <button type="button" @click="addReceiveItem" class="text-orange-600 font-bold">+ Tambah Baris Barang</button>
                </div>

                <div class="flex justify-end">
                    <button type="submit" :disabled="receiveForm.processing" class="px-6 py-2.5 rounded-xl bg-orange-600 hover:bg-orange-500 text-white font-bold cursor-pointer">
                        Simpan Penerimaan &amp; Tambah Stok Gudang
                    </button>
                </div>
            </form>

            <!-- TAB 2: Receipts List + Finalize UNPRICED + Pay Supplier -->
            <div v-if="activeTab === 'list'" class="bg-white border border-slate-200 rounded-2xl p-4 space-y-3 text-xs">
                <div v-for="rec in receipts" :key="rec.id" class="border border-slate-200 rounded-xl p-3.5 flex flex-wrap items-center justify-between gap-3">
                    <div class="space-y-1">
                        <div class="flex items-center gap-2">
                            <span class="font-bold text-slate-900">{{ rec.receipt_number }}</span>
                            <span :class="['px-2 py-0.5 rounded text-[10px] font-bold', rec.pricing_status === 'UNPRICED' ? 'bg-amber-100 text-amber-900' : 'bg-sky-100 text-sky-900']">
                                {{ rec.pricing_status }}
                            </span>
                            <span :class="['px-2 py-0.5 rounded text-[10px] font-bold', rec.payment_status === 'PAID' ? 'bg-emerald-100 text-emerald-900' : 'bg-rose-100 text-rose-900']">
                                {{ rec.payment_status }}
                            </span>
                        </div>
                        <div class="text-slate-600">
                            Supplier: <strong>{{ rec.supplier?.name }}</strong> · Gudang: {{ rec.warehouse?.code }} ·
                            Total Tagihan: <strong>{{ formatRp(rec.total_amount) }}</strong> (Dibayar: {{ formatRp(rec.paid_amount) }})
                        </div>
                    </div>

                    <div class="flex items-center gap-2">
                        <button
                            v-if="rec.pricing_status === 'UNPRICED'"
                            type="button"
                            @click="openFinalizeModal(rec)"
                            class="px-3 py-1.5 rounded-lg bg-amber-600 text-white font-bold cursor-pointer"
                        >
                            Input Harga Susulan
                        </button>
                        <button
                            v-if="isOwner && rec.pricing_status === 'PRICED' && rec.payment_status !== 'PAID'"
                            type="button"
                            @click="openPaySupplierModal(rec)"
                            class="px-3 py-1.5 rounded-lg bg-slate-900 text-white font-bold cursor-pointer"
                        >
                            Bayar Supplier
                        </button>
                    </div>
                </div>
            </div>

            <!-- TAB 3: Purchase Orders -->
            <div v-if="activeTab === 'po'" class="grid grid-cols-1 lg:grid-cols-12 gap-4 text-xs">
                <form @submit.prevent="submitPo" class="lg:col-span-5 bg-white border border-slate-200 rounded-2xl p-4 space-y-3">
                    <h2 class="font-bold text-sm">Buat Purchase Order (PO) ke Supplier</h2>
                    <div>
                        <label class="block font-semibold mb-1">Supplier</label>
                        <select v-model="poForm.supplier_id" class="w-full rounded-lg border border-slate-300 px-2.5 py-2">
                            <option v-for="s in suppliers" :key="s.id" :value="s.id">{{ s.name }}</option>
                        </select>
                    </div>
                    <div v-for="(it, idx) in poForm.items" :key="idx" class="grid grid-cols-12 gap-2 bg-slate-50 p-2 rounded-lg border">
                        <div class="col-span-6">
                            <select v-model="it.product_id" @change="onReceiveProductChange(it)" class="w-full rounded border bg-white px-2 py-1">
                                <option v-for="p in products" :key="p.id" :value="p.id">{{ p.short_code }} — {{ p.name }}</option>
                            </select>
                        </div>
                        <div class="col-span-3">
                            <select v-model="it.product_uom_id" class="w-full rounded border bg-white px-2 py-1">
                                <option v-for="u in getProductUoms(it.product_id)" :key="u.id" :value="u.id">{{ u.unit_code }}</option>
                            </select>
                        </div>
                        <div class="col-span-3">
                            <input v-model.number="it.ordered_qty" type="number" min="1" class="w-full rounded border bg-white px-2 py-1 font-bold" />
                        </div>
                    </div>
                    <button type="submit" class="w-full py-2 rounded-xl bg-slate-900 text-white font-bold cursor-pointer">Simpan PO</button>
                </form>

                <div class="lg:col-span-7 bg-white border border-slate-200 rounded-2xl p-4 space-y-2">
                    <h2 class="font-bold text-sm">Daftar PO</h2>
                    <div v-for="po in purchaseOrders" :key="po.id" class="border border-slate-200 rounded-xl p-3 flex justify-between">
                        <span><strong>{{ po.po_number }}</strong> — {{ po.supplier?.name }}</span>
                        <span class="font-bold">{{ po.status }}</span>
                    </div>
                </div>
            </div>

            <!-- Finalize UNPRICED Modal -->
            <div v-if="finalizingReceipt" class="fixed inset-0 z-50 bg-slate-950/70 flex items-center justify-center p-4">
                <form @submit.prevent="submitFinalizePrice" class="bg-white rounded-2xl w-full max-w-lg p-5 space-y-3 text-xs">
                    <h3 class="font-bold text-sm">Finalisasi Harga Faktur — {{ finalizingReceipt.receipt_number }}</h3>
                    <input v-model="finalizeForm.supplier_invoice_number" type="text" placeholder="Nomor Faktur Supplier" class="w-full rounded-lg border px-3 py-2" />
                    <div v-for="it in finalizeForm.items" :key="it.purchase_receipt_item_id" class="flex items-center justify-between gap-2 bg-slate-50 p-2.5 rounded-lg border">
                        <div>
                            <div class="font-bold">{{ it.product_name }}</div>
                            <div class="text-slate-500">Qty Bayar: {{ it.paid_qty }} {{ it.unit_code }} (+Bonus {{ it.bonus_qty }})</div>
                        </div>
                        <input v-model.number="it.unit_cost" type="number" min="1" required class="w-32 rounded border bg-white px-2 py-1.5 text-right font-bold" />
                    </div>
                    <div class="flex justify-end gap-2 pt-2">
                        <button type="button" @click="finalizingReceipt = null" class="px-3 py-1.5 rounded border cursor-pointer">Batal</button>
                        <button type="submit" class="px-4 py-1.5 rounded bg-orange-600 text-white font-bold cursor-pointer">Simpan &amp; Hitung HPP</button>
                    </div>
                </form>
            </div>

            <!-- Pay Supplier Modal -->
            <div v-if="payingReceipt" class="fixed inset-0 z-50 bg-slate-950/70 flex items-center justify-center p-4">
                <form @submit.prevent="submitPaySupplier" class="bg-white rounded-2xl w-full max-w-md p-5 space-y-3 text-xs">
                    <h3 class="font-bold text-sm">Bayar Faktur Supplier — {{ payingReceipt.receipt_number }}</h3>
                    <div>
                        <label class="block font-semibold mb-1">Akun Kas / Bank Pembayar</label>
                        <select v-model="paySupplierForm.financial_account_id" class="w-full rounded-lg border px-3 py-2">
                            <option v-for="a in financialAccounts" :key="a.id" :value="a.id">{{ a.name }}</option>
                        </select>
                    </div>
                    <div>
                        <label class="block font-semibold mb-1">Nominal Bayar (Rp)</label>
                        <input v-model.number="paySupplierForm.amount" type="number" min="1" required class="w-full rounded-lg border px-3 py-2 font-bold text-right" />
                    </div>
                    <div class="flex justify-end gap-2 pt-2">
                        <button type="button" @click="payingReceipt = null" class="px-3 py-1.5 rounded border cursor-pointer">Batal</button>
                        <button type="submit" class="px-4 py-1.5 rounded bg-emerald-600 text-white font-bold cursor-pointer">Konfirmasi Bayar</button>
                    </div>
                </form>
            </div>
        </div>
    </AppLayout>
</template>
