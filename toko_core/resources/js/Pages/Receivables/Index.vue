<script setup>
import { computed, ref, watch } from 'vue';
import { Head, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';

const props = defineProps({
    customers: Array,
    unpaidInvoices: Array,
    returnableInvoices: Array,
    financialAccounts: Array,
    warehouses: Array,
    recentArPayments: Array,
    recentPayouts: Array,
    recentReturns: Array,
});

const activeTab = ref('ar'); // ar | contractor | returns

// 1. AR Payment Form
const arCustomerCandidates = computed(() =>
    props.customers.filter((c) => Number(c.current_ar_balance) > 0)
);

const arForm = useForm({
    customer_id: arCustomerCandidates.value[0]?.id || '',
    payment_method: 'CASH',
    financial_account_id: props.financialAccounts?.[0]?.id || '',
    amount: 0,
    reference_no: '',
    notes: '',
    use_manual_allocations: false,
    manual_allocations: [],
});

const customerUnpaidInvoices = computed(() =>
    props.unpaidInvoices.filter((inv) => inv.customer_id === Number(arForm.customer_id))
);

watch(
    () => arForm.customer_id,
    (custId) => {
        const cust = props.customers.find((c) => c.id === Number(custId));
        arForm.amount = cust ? Number(cust.current_ar_balance) : 0;
        arForm.manual_allocations = props.unpaidInvoices
            .filter((i) => i.customer_id === Number(custId))
            .map((i) => ({
                sales_invoice_id: i.id,
                invoice_number: i.invoice_number,
                remaining_ar: i.remaining_ar,
                allocated_amount: i.remaining_ar,
            }));
    },
    { immediate: true }
);

function submitArPayment() {
    arForm
        .transform((data) => ({
            customer_id: data.customer_id,
            payment_method: data.payment_method,
            financial_account_id: data.payment_method === 'DEPOSIT_USE' ? null : data.financial_account_id,
            amount: Number(data.amount),
            reference_no: data.reference_no || null,
            notes: data.notes || null,
            allocations: data.use_manual_allocations
                ? data.manual_allocations
                      .filter((a) => Number(a.allocated_amount) > 0)
                      .map((a) => ({
                          sales_invoice_id: a.sales_invoice_id,
                          allocated_amount: Number(a.allocated_amount),
                      }))
                : [],
        }))
        .post('/receivables/pay', { preserveScroll: true });
}

// 2. Contractor Markup Payout Form
const contractorPayableCandidates = computed(() =>
    props.customers.filter((c) => Number(c.markup_payable_balance) > 0 || c.tier === 'KONTRAKTOR' || c.tier === 'TUKANG')
);

const payoutForm = useForm({
    contractor_id: contractorPayableCandidates.value[0]?.id || '',
    financial_account_id: props.financialAccounts?.[0]?.id || '',
    payment_method: 'CASH',
    amount: Number(contractorPayableCandidates.value[0]?.markup_payable_balance || 0),
    notes: '',
});

watch(
    () => payoutForm.contractor_id,
    (id) => {
        const ctr = props.customers.find((c) => c.id === Number(id));
        if (ctr) {
            payoutForm.amount = Number(ctr.markup_payable_balance);
        }
    }
);

function submitContractorPayout() {
    payoutForm.post('/receivables/contractor-payout', { preserveScroll: true });
}

// 3. Project Sales Return Form
const selectedReturnInvoiceId = ref(props.returnableInvoices?.[0]?.id || '');
const returnForm = useForm({
    sales_invoice_id: '',
    warehouse_id: props.warehouses?.[0]?.id || '',
    settlement_type: 'DEDUCT_AR',
    financial_account_id: props.financialAccounts?.[0]?.id || '',
    notes: '',
    items: [],
});

watch(
    selectedReturnInvoiceId,
    (invId) => {
        const inv = props.returnableInvoices.find((i) => i.id === Number(invId));
        returnForm.sales_invoice_id = inv ? inv.id : '';
        returnForm.settlement_type = inv?.payment_status === 'PAID' ? (inv.customer_id ? 'ADD_DEPOSIT' : 'CASH_REFUND') : 'DEDUCT_AR';
        returnForm.items = inv
            ? inv.items.map((it) => ({
                  sales_invoice_item_id: it.id,
                  product_name: it.product_name,
                  short_code: it.short_code,
                  unit_code: it.unit_code,
                  max_qty: it.max_return_uom_qty,
                  qty: 0,
                  condition: 'GOOD',
              }))
            : [];
    },
    { immediate: true }
);

function submitReturn() {
    const activeItems = returnForm.items
        .filter((i) => Number(i.qty) > 0)
        .map((i) => ({
            sales_invoice_item_id: i.sales_invoice_item_id,
            qty: Number(i.qty),
            condition: i.condition,
        }));

    returnForm
        .transform((data) => ({
            ...data,
            financial_account_id: data.settlement_type === 'CASH_REFUND' ? data.financial_account_id : null,
            items: activeItems,
        }))
        .post('/receivables/returns', { preserveScroll: true });
}

function formatRp(val) {
    return 'Rp ' + Math.round(Number(val) || 0).toLocaleString('id-ID');
}
</script>

<template>
    <Head title="Kasbon Proyek, Retur & Komisi Pemborong" />

    <AppLayout>
        <div class="space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h1 class="text-lg font-bold text-slate-900">Kasbon Proyek (AR), Pencairan Pemborong &amp; Retur Penjualan</h1>
                    <p class="text-xs text-slate-500">
                        Kelola cicilan/pelunasan kasbon lintas nota, pencairan selisih harga pemborong (`PAID`), serta retur material proyek.
                    </p>
                </div>

                <div class="flex items-center gap-1.5 bg-white p-1 rounded-xl border border-slate-200 text-xs">
                    <button
                        type="button"
                        @click="activeTab = 'ar'"
                        :class="['px-3 py-1.5 rounded-lg font-semibold cursor-pointer', activeTab === 'ar' ? 'bg-slate-900 text-white' : 'text-slate-600']"
                    >
                        Kasbon AR ({{ unpaidInvoices.length }} Nota)
                    </button>
                    <button
                        type="button"
                        @click="activeTab = 'contractor'"
                        :class="['px-3 py-1.5 rounded-lg font-semibold cursor-pointer', activeTab === 'contractor' ? 'bg-slate-900 text-white' : 'text-slate-600']"
                    >
                        Up-Price Pemborong
                    </button>
                    <button
                        type="button"
                        @click="activeTab = 'returns'"
                        :class="['px-3 py-1.5 rounded-lg font-semibold cursor-pointer', activeTab === 'returns' ? 'bg-slate-900 text-white' : 'text-slate-600']"
                    >
                        Retur Proyek
                    </button>
                </div>
            </div>

            <div
                v-if="$page.props.errors?.ar || $page.props.errors?.payout || $page.props.errors?.return"
                class="rounded-xl bg-rose-50 border border-rose-300 px-4 py-2.5 text-xs font-semibold text-rose-900"
            >
                {{ $page.props.errors.ar || $page.props.errors.payout || $page.props.errors.return }}
            </div>

            <!-- TAB 1: Kasbon AR Management -->
            <div v-if="activeTab === 'ar'" class="grid grid-cols-1 lg:grid-cols-12 gap-4">
                <form @submit.prevent="submitArPayment" class="lg:col-span-5 bg-white border border-slate-200 rounded-2xl p-4 space-y-3 text-xs">
                    <h2 class="font-bold text-sm">Terima Pelunasan / Cicilan Kasbon</h2>

                    <div>
                        <label class="block font-semibold text-slate-600 mb-1">Pilih Pelanggan Berutang</label>
                        <select v-model="arForm.customer_id" required class="w-full rounded-lg border border-slate-300 px-2.5 py-2 font-semibold">
                            <option v-if="arCustomerCandidates.length === 0" :value="''">-- Tidak ada kasbon aktif --</option>
                            <option v-for="c in arCustomerCandidates" :key="c.id" :value="c.id">
                                {{ c.name }} — Utang: {{ formatRp(c.current_ar_balance) }}
                            </option>
                        </select>
                    </div>

                    <div class="grid grid-cols-2 gap-2.5">
                        <div>
                            <label class="block font-semibold text-slate-600 mb-1">Metode Pembayaran</label>
                            <select v-model="arForm.payment_method" class="w-full rounded-lg border border-slate-300 px-2.5 py-2">
                                <option value="CASH">CASH (Tunai)</option>
                                <option value="TRANSFER">TRANSFER Bank</option>
                                <option value="GIRO">GIRO</option>
                                <option value="DEPOSIT_USE">POTONG DEPOSIT</option>
                            </select>
                        </div>
                        <div v-if="arForm.payment_method !== 'DEPOSIT_USE'">
                            <label class="block font-semibold text-slate-600 mb-1">Masuk ke Akun Kas/Bank</label>
                            <select v-model="arForm.financial_account_id" class="w-full rounded-lg border border-slate-300 px-2.5 py-2">
                                <option v-for="a in financialAccounts" :key="a.id" :value="a.id">{{ a.name }}</option>
                            </select>
                        </div>
                    </div>

                    <div>
                        <label class="block font-semibold text-slate-600 mb-1">Total Nominal Diterima (Rp)</label>
                        <input v-model.number="arForm.amount" type="number" min="1" step="any" required class="w-full rounded-lg border border-slate-300 px-3 py-2 font-bold text-right" />
                    </div>

                    <label class="flex items-center gap-2 cursor-pointer">
                        <input v-model="arForm.use_manual_allocations" type="checkbox" class="rounded text-orange-600" />
                        <span class="font-semibold text-slate-700">Alokasi manual per nota (jika tidak dicentang: otomatis FIFO nota terlama)</span>
                    </label>

                    <div v-if="arForm.use_manual_allocations && arForm.manual_allocations.length > 0" class="space-y-1.5 bg-slate-50 p-2.5 rounded-xl border">
                        <div v-for="alloc in arForm.manual_allocations" :key="alloc.sales_invoice_id" class="flex items-center justify-between gap-2">
                            <span>{{ alloc.invoice_number }} (Sisa: {{ formatRp(alloc.remaining_ar) }})</span>
                            <input v-model.number="alloc.allocated_amount" type="number" min="0" :max="alloc.remaining_ar" class="w-32 rounded border border-slate-300 bg-white px-2 py-1 text-right font-bold" />
                        </div>
                    </div>

                    <button
                        type="submit"
                        :disabled="arForm.processing || !arForm.customer_id"
                        class="w-full py-2.5 rounded-xl bg-orange-600 hover:bg-orange-500 disabled:opacity-40 text-white font-bold cursor-pointer"
                    >
                        Simpan Pelunasan Kasbon
                    </button>
                </form>

                <div class="lg:col-span-7 space-y-4">
                    <div class="bg-white border border-slate-200 rounded-2xl p-4 space-y-2.5 text-xs">
                        <h2 class="font-bold text-sm">Daftar Nota Kasbon Belum Lunas ({{ customerUnpaidInvoices.length || unpaidInvoices.length }})</h2>
                        <div class="overflow-x-auto">
                            <table class="w-full text-left">
                                <thead class="bg-slate-100 text-slate-600">
                                    <tr>
                                        <th class="px-3 py-2">Nota</th>
                                        <th class="px-3 py-2">Pelanggan</th>
                                        <th class="px-3 py-2 text-right">Total Nota</th>
                                        <th class="px-3 py-2 text-right">Terbayar</th>
                                        <th class="px-3 py-2 text-right">Sisa Kasbon</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr v-for="inv in unpaidInvoices" :key="inv.id" class="border-t border-slate-100">
                                        <td class="px-3 py-2 font-bold">{{ inv.invoice_number }}</td>
                                        <td class="px-3 py-2">{{ inv.customer_name }}</td>
                                        <td class="px-3 py-2 text-right">{{ formatRp(inv.grand_total) }}</td>
                                        <td class="px-3 py-2 text-right text-emerald-700">{{ formatRp(inv.paid_amount) }}</td>
                                        <td class="px-3 py-2 text-right font-bold text-rose-700">{{ formatRp(inv.remaining_ar) }}</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <div class="bg-white border border-slate-200 rounded-2xl p-4 space-y-2 text-xs">
                        <h2 class="font-bold text-sm">Riwayat Pelunasan Kasbon Terakhir</h2>
                        <div v-for="p in recentArPayments" :key="p.id" class="border border-slate-200 rounded-xl p-2.5 flex justify-between">
                            <div>
                                <strong>{{ p.payment_number }}</strong> — {{ p.customer?.name }} ({{ p.payment_method }})
                            </div>
                            <strong class="text-emerald-700">{{ formatRp(p.amount) }}</strong>
                        </div>
                    </div>
                </div>
            </div>

            <!-- TAB 2: Contractor Up-Price Payout -->
            <div v-if="activeTab === 'contractor'" class="grid grid-cols-1 lg:grid-cols-12 gap-4">
                <form @submit.prevent="submitContractorPayout" class="lg:col-span-5 bg-white border border-slate-200 rounded-2xl p-4 space-y-3 text-xs">
                    <h2 class="font-bold text-sm">Cairkan Titipan Selisih Nota Pemborong</h2>
                    <p class="text-[11px] text-slate-500">
                        Saldo komisi/up-price hanya bertambah otomatis ketika nota berstatus <strong>PAID</strong>.
                    </p>

                    <div>
                        <label class="block font-semibold text-slate-600 mb-1">Pemborong / Mandor</label>
                        <select v-model="payoutForm.contractor_id" required class="w-full rounded-lg border border-slate-300 px-2.5 py-2 font-semibold">
                            <option v-for="ctr in contractorPayableCandidates" :key="ctr.id" :value="ctr.id">
                                {{ ctr.name }} — Siap Cair: {{ formatRp(ctr.markup_payable_balance) }}
                            </option>
                        </select>
                    </div>

                    <div class="grid grid-cols-2 gap-2.5">
                        <div>
                            <label class="block font-semibold text-slate-600 mb-1">Metode Pencairan</label>
                            <select v-model="payoutForm.payment_method" class="w-full rounded-lg border border-slate-300 px-2.5 py-2">
                                <option value="CASH">CASH (Tunai)</option>
                                <option value="TRANSFER">TRANSFER Bank</option>
                            </select>
                        </div>
                        <div>
                            <label class="block font-semibold text-slate-600 mb-1">Sumber Akun Kas/Bank</label>
                            <select v-model="payoutForm.financial_account_id" class="w-full rounded-lg border border-slate-300 px-2.5 py-2">
                                <option v-for="a in financialAccounts" :key="a.id" :value="a.id">{{ a.name }}</option>
                            </select>
                        </div>
                    </div>

                    <div>
                        <label class="block font-semibold text-slate-600 mb-1">Nominal Pencairan (Rp)</label>
                        <input v-model.number="payoutForm.amount" type="number" min="1" required class="w-full rounded-lg border border-slate-300 px-3 py-2 font-bold text-right" />
                    </div>

                    <div>
                        <label class="block font-semibold text-slate-600 mb-1">Catatan</label>
                        <input v-model="payoutForm.notes" type="text" placeholder="Contoh: Pencairan selisih nota proyek Blok C4" class="w-full rounded-lg border border-slate-300 px-2.5 py-2" />
                    </div>

                    <button type="submit" :disabled="payoutForm.processing" class="w-full py-2.5 rounded-xl bg-amber-600 hover:bg-amber-500 text-white font-bold cursor-pointer">
                        Proses Pencairan Up-Price
                    </button>
                </form>

                <div class="lg:col-span-7 bg-white border border-slate-200 rounded-2xl p-4 space-y-2.5 text-xs">
                    <h2 class="font-bold text-sm">Riwayat Pencairan Up-Price Pemborong</h2>
                    <div v-if="recentPayouts.length === 0" class="text-center text-slate-400 py-8">Belum ada riwayat pencairan.</div>
                    <div v-for="po in recentPayouts" :key="po.id" class="border border-slate-200 rounded-xl p-3 flex justify-between">
                        <div>
                            <strong>{{ po.payout_number }}</strong> — {{ po.contractor?.name }} ({{ po.payment_method }} dari {{ po.financial_account?.name }})
                        </div>
                        <strong class="text-amber-700">{{ formatRp(po.amount) }}</strong>
                    </div>
                </div>
            </div>

            <!-- TAB 3: Project Sales Returns -->
            <div v-if="activeTab === 'returns'" class="grid grid-cols-1 lg:grid-cols-12 gap-4">
                <form @submit.prevent="submitReturn" class="lg:col-span-6 bg-white border border-slate-200 rounded-2xl p-4 space-y-3 text-xs">
                    <h2 class="font-bold text-sm">Proses Retur Material Proyek (`sales_returns`)</h2>

                    <div>
                        <label class="block font-semibold text-slate-600 mb-1">Pilih Nota Penjualan</label>
                        <select v-model="selectedReturnInvoiceId" required class="w-full rounded-lg border border-slate-300 px-2.5 py-2 font-semibold">
                            <option v-for="inv in returnableInvoices" :key="inv.id" :value="inv.id">
                                {{ inv.invoice_number }} — {{ inv.customer_name || 'Umum' }} ({{ inv.payment_status }})
                            </option>
                        </select>
                    </div>

                    <div class="grid grid-cols-2 gap-2.5">
                        <div>
                            <label class="block font-semibold text-slate-600 mb-1">Gudang Penerima Retur</label>
                            <select v-model="returnForm.warehouse_id" class="w-full rounded-lg border border-slate-300 px-2.5 py-2">
                                <option v-for="w in warehouses" :key="w.id" :value="w.id">{{ w.code }} — {{ w.name }}</option>
                            </select>
                        </div>
                        <div>
                            <label class="block font-semibold text-slate-600 mb-1">Penyelesaian Dana</label>
                            <select v-model="returnForm.settlement_type" class="w-full rounded-lg border border-slate-300 px-2.5 py-2 font-semibold">
                                <option value="DEDUCT_AR">DEDUCT_AR (Potong Kasbon)</option>
                                <option value="ADD_DEPOSIT">ADD_DEPOSIT (Saldo Titipan)</option>
                                <option value="CASH_REFUND">CASH_REFUND (Tunai)</option>
                            </select>
                        </div>
                    </div>

                    <div v-if="returnForm.settlement_type === 'CASH_REFUND'">
                        <label class="block font-semibold text-slate-600 mb-1">Sumber Akun Kas Pengembalian</label>
                        <select v-model="returnForm.financial_account_id" class="w-full rounded-lg border border-slate-300 px-2.5 py-2">
                            <option v-for="a in financialAccounts" :key="a.id" :value="a.id">{{ a.name }}</option>
                        </select>
                    </div>

                    <div v-if="returnForm.items.length > 0" class="border border-slate-200 rounded-xl overflow-hidden">
                        <table class="w-full text-left text-xs">
                            <thead class="bg-slate-100">
                                <tr>
                                    <th class="px-2.5 py-2">Material</th>
                                    <th class="px-2.5 py-2 text-right">Maks</th>
                                    <th class="px-2.5 py-2 text-right">Qty Retur</th>
                                    <th class="px-2.5 py-2">Kondisi</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="it in returnForm.items" :key="it.sales_invoice_item_id" class="border-t border-slate-100">
                                    <td class="px-2.5 py-2 font-semibold">{{ it.short_code }} — {{ it.product_name }}</td>
                                    <td class="px-2.5 py-2 text-right">{{ it.max_qty }} {{ it.unit_code }}</td>
                                    <td class="px-2.5 py-2 text-right">
                                        <input v-model.number="it.qty" type="number" min="0" :max="it.max_qty" step="any" class="w-20 rounded border border-slate-300 px-2 py-1 text-right font-bold" />
                                    </td>
                                    <td class="px-2.5 py-2">
                                        <select v-model="it.condition" class="rounded border border-slate-300 px-2 py-1">
                                            <option value="GOOD">GOOD (+Stok)</option>
                                            <option value="DAMAGED">DAMAGED (Rusak)</option>
                                        </select>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <button type="submit" :disabled="returnForm.processing" class="w-full py-2.5 rounded-xl bg-slate-900 hover:bg-slate-800 text-white font-bold cursor-pointer">
                        Proses Retur Penjualan
                    </button>
                </form>

                <div class="lg:col-span-6 bg-white border border-slate-200 rounded-2xl p-4 space-y-2.5 text-xs">
                    <h2 class="font-bold text-sm">Riwayat Retur Proyek</h2>
                    <div v-if="recentReturns.length === 0" class="text-center text-slate-400 py-8">Belum ada retur.</div>
                    <div v-for="ret in recentReturns" :key="ret.id" class="border border-slate-200 rounded-xl p-3 space-y-1">
                        <div class="flex justify-between font-bold">
                            <span>{{ ret.return_number }} ({{ ret.sales_invoice?.invoice_number }})</span>
                            <span class="text-rose-700">{{ formatRp(ret.total_refund_amount) }} ({{ ret.settlement_type }})</span>
                        </div>
                        <div class="text-slate-500">
                            Potongan Up-Price Pemborong: {{ formatRp(ret.contractor_markup_deduction) }}
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
