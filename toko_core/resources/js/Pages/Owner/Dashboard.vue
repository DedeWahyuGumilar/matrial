<script setup>
import { ref, watch } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';

const props = defineProps({
    filters: Object,
    totals: Object,
    perBranchMetrics: Array,
    accounts: Array,
    recentCashLedger: Array,
    lowStockAlerts: Array,
});

const dateFrom = ref(props.filters.date_from);
const dateTo = ref(props.filters.date_to);

function applyDateFilter() {
    router.get(
        '/owner/dashboard',
        { date_from: dateFrom.value, date_to: dateTo.value },
        { preserveState: true, preserveScroll: true }
    );
}

const capitalForm = useForm({
    branch_id: props.accounts?.[0]?.branch_id || '',
    financial_account_id: props.accounts?.[0]?.id || '',
    transaction_type: 'IN',
    amount: '',
    notes: '',
});

watch(
    () => capitalForm.financial_account_id,
    (accId) => {
        const acc = props.accounts.find((a) => a.id === Number(accId));
        if (acc) {
            capitalForm.branch_id = acc.branch_id;
        }
    }
);

function submitCapital() {
    capitalForm.post('/owner/capital', {
        preserveScroll: true,
        onSuccess: () => capitalForm.reset('amount', 'notes'),
    });
}

function formatRp(val) {
    return 'Rp ' + Math.round(Number(val) || 0).toLocaleString('id-ID');
}
</script>

<template>
    <Head title="Dashboard Laba Bersih & Arus Kas Multi-Cabang" />

    <AppLayout>
        <div class="space-y-4">
            <!-- Header & Period Filter -->
            <div class="flex flex-wrap items-center justify-between gap-3 bg-slate-900 text-white rounded-2xl p-5">
                <div>
                    <span class="px-2.5 py-0.5 rounded bg-orange-500/20 text-orange-300 text-[11px] font-bold uppercase">
                        {{ filters.branch_id === 'ALL' ? 'Mode Konsolidasi Semua Cabang' : 'Mode Cabang Spesifik' }}
                    </span>
                    <h1 class="text-xl font-black mt-1">Executive Dashboard Owner — Laba Bersih (HPP) &amp; Arus Kas</h1>
                    <p class="text-xs text-slate-400">
                        Omzet murni toko dipisahkan secara ketat dari titipan selisih harga pemborong (`contractor_markup_total`).
                    </p>
                </div>

                <form @submit.prevent="applyDateFilter" class="flex flex-wrap items-end gap-2 text-xs">
                    <div>
                        <label class="block text-[10px] text-slate-400 mb-1">Dari Tanggal</label>
                        <input v-model="dateFrom" type="date" class="rounded-lg bg-slate-800 border border-slate-700 px-2.5 py-1.5 text-white" />
                    </div>
                    <div>
                        <label class="block text-[10px] text-slate-400 mb-1">Sampai Tanggal</label>
                        <input v-model="dateTo" type="date" class="rounded-lg bg-slate-800 border border-slate-700 px-2.5 py-1.5 text-white" />
                    </div>
                    <button type="submit" class="px-4 py-1.5 rounded-lg bg-orange-600 hover:bg-orange-500 font-bold cursor-pointer">
                        Filter Periode
                    </button>
                </form>
            </div>

            <!-- Primary Profit & Cash KPIs -->
            <div class="grid grid-cols-2 md:grid-cols-5 gap-3">
                <div class="bg-white border border-slate-200 rounded-2xl p-4">
                    <div class="text-[11px] text-slate-500 font-semibold">Omzet Murni Toko ({{ totals.invoice_count }} Nota)</div>
                    <div class="text-lg font-black text-slate-900 mt-1">{{ formatRp(totals.store_net_revenue) }}</div>
                    <div class="text-[10px] text-slate-400 mt-0.5">Diluar Up-Price: {{ formatRp(totals.contractor_markup_billed) }}</div>
                </div>

                <div class="bg-white border border-slate-200 rounded-2xl p-4">
                    <div class="text-[11px] text-slate-500 font-semibold">Total HPP Barang Terjual</div>
                    <div class="text-lg font-black text-slate-700 mt-1">{{ formatRp(totals.cogs_hpp) }}</div>
                    <div class="text-[10px] text-slate-400 mt-0.5">Laba Kotor: {{ formatRp(totals.gross_profit) }}</div>
                </div>

                <div class="bg-white border border-slate-200 rounded-2xl p-4">
                    <div class="text-[11px] text-slate-500 font-semibold">Biaya Operasional &amp; Bongkar</div>
                    <div class="text-lg font-black text-rose-600 mt-1">{{ formatRp(totals.operational_and_unloading_expenses) }}</div>
                </div>

                <div class="bg-emerald-950 text-white border border-emerald-800 rounded-2xl p-4">
                    <div class="text-[11px] text-emerald-300 font-semibold">LABA BERSIH TOKO</div>
                    <div class="text-xl font-black text-emerald-400 mt-1">{{ formatRp(totals.net_profit) }}</div>
                </div>

                <div class="bg-white border border-slate-200 rounded-2xl p-4">
                    <div class="text-[11px] text-slate-500 font-semibold">Total Saldo Kas &amp; Bank</div>
                    <div class="text-lg font-black text-sky-700 mt-1">{{ formatRp(totals.cash_and_bank_balance) }}</div>
                    <div class="text-[10px] text-slate-400 mt-0.5">Nilai Stok HPP: {{ formatRp(totals.inventory_valuation) }}</div>
                </div>
            </div>

            <!-- Balance Sheet Receivables & Payables Row -->
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 text-xs">
                <div class="bg-white border border-slate-200 rounded-xl p-3.5 flex justify-between items-center">
                    <span class="text-slate-600 font-semibold">Total Piutang Kasbon Aktif (AR):</span>
                    <strong class="text-sm text-amber-700">{{ formatRp(totals.global_active_ar) }}</strong>
                </div>
                <div class="bg-white border border-slate-200 rounded-xl p-3.5 flex justify-between items-center">
                    <span class="text-slate-600 font-semibold">Total Utang Faktur Supplier (AP):</span>
                    <strong class="text-sm text-rose-700">{{ formatRp(totals.unpaid_supplier_ap) }}</strong>
                </div>
                <div class="bg-white border border-slate-200 rounded-xl p-3.5 flex justify-between items-center">
                    <span class="text-slate-600 font-semibold">Titipan Up-Price Pemborong Siap Cair:</span>
                    <strong class="text-sm text-orange-700">{{ formatRp(totals.global_contractor_payable) }}</strong>
                </div>
            </div>

            <!-- Multi-Branch Comparison Table -->
            <div class="bg-white border border-slate-200 rounded-2xl overflow-hidden">
                <div class="px-4 py-3 border-b border-slate-200 font-bold text-sm">
                    Perbandingan Kinerja Laba &amp; Posisi Keuangan per Cabang
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-xs">
                        <thead class="bg-slate-100 text-slate-600">
                            <tr>
                                <th class="px-4 py-2.5">Cabang</th>
                                <th class="px-4 py-2.5 text-right">Nota</th>
                                <th class="px-4 py-2.5 text-right">Omzet Murni</th>
                                <th class="px-4 py-2.5 text-right">HPP</th>
                                <th class="px-4 py-2.5 text-right">Biaya Ops/Bongkar</th>
                                <th class="px-4 py-2.5 text-right">Laba Bersih</th>
                                <th class="px-4 py-2.5 text-right">Saldo Kas &amp; Bank</th>
                                <th class="px-4 py-2.5 text-right">Nilai Stok (HPP)</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="row in perBranchMetrics" :key="row.branch_id" class="border-t border-slate-100">
                                <td class="px-4 py-2.5 font-bold">{{ row.branch_code }} — {{ row.branch_name }}</td>
                                <td class="px-4 py-2.5 text-right">{{ row.invoice_count }}</td>
                                <td class="px-4 py-2.5 text-right font-semibold">{{ formatRp(row.store_net_revenue) }}</td>
                                <td class="px-4 py-2.5 text-right text-slate-600">{{ formatRp(row.cogs_hpp) }}</td>
                                <td class="px-4 py-2.5 text-right text-rose-600">{{ formatRp(row.expenses) }}</td>
                                <td class="px-4 py-2.5 text-right font-black text-emerald-700">{{ formatRp(row.net_profit) }}</td>
                                <td class="px-4 py-2.5 text-right font-semibold text-sky-700">{{ formatRp(row.cash_and_bank_balance) }}</td>
                                <td class="px-4 py-2.5 text-right">{{ formatRp(row.inventory_valuation) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Accounts + Owner Capital Mutation + Cash Ledger -->
            <div class="grid grid-cols-1 lg:grid-cols-12 gap-4 text-xs">
                <div class="lg:col-span-5 space-y-4">
                    <!-- Branch Financial Accounts -->
                    <div class="bg-white border border-slate-200 rounded-2xl p-4 space-y-2">
                        <h2 class="font-bold text-sm">Saldo Akun Kas, Brankas &amp; Bank per Cabang</h2>
                        <div v-for="acc in accounts" :key="acc.id" class="border border-slate-100 rounded-xl p-2.5 flex justify-between items-center">
                            <div>
                                <span class="font-mono text-[10px] px-1.5 py-0.5 rounded bg-slate-100 font-bold">{{ acc.branch?.code }}</span>
                                <span class="font-semibold ml-1.5">{{ acc.name }}</span>
                                <span class="text-[10px] text-slate-400 ml-1">({{ acc.account_type }})</span>
                            </div>
                            <strong class="text-slate-900">{{ formatRp(acc.current_balance) }}</strong>
                        </div>
                    </div>

                    <!-- Owner Inject / Draw Form -->
                    <form @submit.prevent="submitCapital" class="bg-white border border-slate-200 rounded-2xl p-4 space-y-2.5">
                        <h2 class="font-bold text-sm">Setor Modal / Tarik Profit Owner (`OWNER_DRAW_INJECT`)</h2>
                        <p v-if="$page.props.errors?.capital" class="text-rose-600 font-semibold">{{ $page.props.errors.capital }}</p>
                        <div>
                            <label class="block font-semibold text-slate-600 mb-1">Akun Kas / Bank</label>
                            <select v-model="capitalForm.financial_account_id" required class="w-full rounded-lg border border-slate-300 px-2.5 py-2">
                                <option v-for="acc in accounts" :key="acc.id" :value="acc.id">
                                    [{{ acc.branch?.code }}] {{ acc.name }} ({{ formatRp(acc.current_balance) }})
                                </option>
                            </select>
                        </div>
                        <div class="grid grid-cols-2 gap-2">
                            <select v-model="capitalForm.transaction_type" class="rounded-lg border border-slate-300 px-2.5 py-2 font-bold">
                                <option value="IN">IN — Setor Modal</option>
                                <option value="OUT">OUT — Tarik Profit</option>
                            </select>
                            <input v-model.number="capitalForm.amount" type="number" min="1" required placeholder="Nominal Rp" class="rounded-lg border border-slate-300 px-2.5 py-2 font-bold text-right" />
                        </div>
                        <input v-model="capitalForm.notes" type="text" required placeholder="Keterangan mutasi modal/prive Owner" class="w-full rounded-lg border border-slate-300 px-2.5 py-2" />
                        <button type="submit" :disabled="capitalForm.processing" class="w-full py-2 rounded-xl bg-slate-900 text-white font-bold cursor-pointer">
                            Catat Mutasi Owner
                        </button>
                    </form>
                </div>

                <!-- Append-Only Cash Flow Ledger -->
                <div class="lg:col-span-7 bg-white border border-slate-200 rounded-2xl p-4 space-y-2.5">
                    <h2 class="font-bold text-sm">Buku Besar Arus Kas (`cash_transactions`)</h2>
                    <div class="max-h-[54vh] overflow-y-auto space-y-1.5 pr-1">
                        <div v-for="tx in recentCashLedger" :key="tx.id" class="border border-slate-100 rounded-xl p-2.5 flex justify-between items-center gap-2">
                            <div>
                                <div class="flex items-center gap-1.5">
                                    <span class="font-mono text-[10px] px-1.5 py-0.5 rounded bg-slate-900 text-orange-300 font-bold">
                                        {{ tx.branch?.code }}
                                    </span>
                                    <span class="font-mono text-[11px] font-bold">{{ tx.category }}</span>
                                    <span class="text-slate-500">· {{ tx.financial_account?.name }}</span>
                                </div>
                                <div class="text-slate-500 mt-0.5">{{ tx.notes }}</div>
                            </div>
                            <div class="text-right">
                                <div :class="['font-bold', tx.transaction_type === 'IN' ? 'text-emerald-700' : 'text-rose-700']">
                                    {{ tx.transaction_type === 'IN' ? '+' : '-' }}{{ formatRp(tx.amount) }}
                                </div>
                                <div class="text-[10px] text-slate-400">Saldo: {{ formatRp(tx.balance_after) }}</div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
