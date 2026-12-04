<script setup>
import { computed } from 'vue';
import { Head, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';

const props = defineProps({
    openShift: Object,
    shiftTransactions: Array,
    drawers: Array,
    closedShifts: Array,
});

const openForm = useForm({
    financial_account_id: props.drawers?.[0]?.id || '',
    opening_cash: Number(props.drawers?.[0]?.current_balance || 0),
    notes: '',
});

const closeForm = useForm({
    actual_closing_cash: Number(props.openShift?.expected_closing_cash || 0),
    notes: '',
});

const expenseForm = useForm({
    financial_account_id: props.openShift?.financial_account_id || props.drawers?.[0]?.id || '',
    cashier_shift_id: props.openShift?.id || null,
    amount: '',
    notes: '',
});

const liveDifference = computed(() => {
    if (!props.openShift) return 0;
    return Math.round(Number(closeForm.actual_closing_cash || 0) - Number(props.openShift.expected_closing_cash || 0));
});

function submitOpen() {
    openForm.post('/pos/shifts/open', { preserveScroll: true });
}

function submitClose() {
    if (!props.openShift) return;
    closeForm.post(`/pos/shifts/${props.openShift.id}/close`, { preserveScroll: true });
}

function submitExpense() {
    expenseForm.cashier_shift_id = props.openShift?.id || null;
    expenseForm.post('/pos/shifts/expense', {
        preserveScroll: true,
        onSuccess: () => expenseForm.reset('amount', 'notes'),
    });
}

function formatRp(val) {
    return 'Rp ' + Math.round(Number(val) || 0).toLocaleString('id-ID');
}
</script>

<template>
    <Head title="Rekonsiliasi & Tutup Shift Kasir" />

    <AppLayout>
        <div class="space-y-4">
            <div>
                <h1 class="text-lg font-bold text-slate-900">Manajemen Shift Laci Kasir &amp; Rekonsiliasi Uang Fisik</h1>
                <p class="text-xs text-slate-500">
                    Buka/tutup shift kasir, catat kas keluar operasional harian, dan audit selisih uang fisik laci vs sistem.
                </p>
            </div>

            <div class="grid grid-cols-1 lg:grid-cols-12 gap-4">
                <!-- Active Shift / Open Shift Card -->
                <div class="lg:col-span-5 space-y-4 text-xs">
                    <form
                        v-if="!openShift"
                        @submit.prevent="submitOpen"
                        class="bg-white border border-slate-200 rounded-2xl p-5 space-y-3"
                    >
                        <h2 class="font-bold text-sm">Buka Shift Baru</h2>
                        <div>
                            <label class="block font-semibold text-slate-600 mb-1">Pilih Laci Kasir (`CASH_DRAWER`)</label>
                            <select v-model="openForm.financial_account_id" required class="w-full rounded-lg border border-slate-300 px-3 py-2">
                                <option v-for="d in drawers" :key="d.id" :value="d.id">
                                    {{ d.name }} (Saldo: {{ formatRp(d.current_balance) }})
                                </option>
                            </select>
                        </div>
                        <div>
                            <label class="block font-semibold text-slate-600 mb-1">Modal Awal Tunai Laci (Rp)</label>
                            <input v-model.number="openForm.opening_cash" type="number" min="0" required class="w-full rounded-lg border border-slate-300 px-3 py-2 font-bold" />
                        </div>
                        <button type="submit" class="w-full py-2.5 rounded-xl bg-emerald-600 text-white font-bold cursor-pointer">
                            Buka Shift Kasir
                        </button>
                    </form>

                    <template v-else>
                        <!-- Reconciliation & Close Shift Form -->
                        <form @submit.prevent="submitClose" class="bg-white border-2 border-emerald-500 rounded-2xl p-5 space-y-3">
                            <div class="flex items-center justify-between">
                                <span class="px-2.5 py-1 rounded bg-emerald-100 text-emerald-900 font-bold">SHIFT AKTIF (OPEN)</span>
                                <span class="text-slate-500">{{ openShift.financial_account?.name }}</span>
                            </div>

                            <div class="grid grid-cols-2 gap-2.5 bg-slate-50 p-3 rounded-xl border">
                                <div>
                                    <div class="text-[11px] text-slate-500">Modal Awal Buka</div>
                                    <div class="font-bold text-sm">{{ formatRp(openShift.opening_cash) }}</div>
                                </div>
                                <div>
                                    <div class="text-[11px] text-slate-500">Kas Sistem Diharapkan</div>
                                    <div class="font-black text-sm text-emerald-700">{{ formatRp(openShift.expected_closing_cash) }}</div>
                                </div>
                            </div>

                            <div>
                                <label class="block font-semibold text-slate-700 mb-1">Hitung Uang Tunai Fisik Aktual di Laci (Rp)</label>
                                <input
                                    v-model.number="closeForm.actual_closing_cash"
                                    type="number"
                                    min="0"
                                    required
                                    class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-black text-right"
                                />
                            </div>

                            <div class="flex justify-between items-center px-3 py-2 rounded-lg bg-slate-100 font-bold">
                                <span>Estimasi Selisih Fisik vs Sistem:</span>
                                <span :class="liveDifference < 0 ? 'text-rose-600' : liveDifference > 0 ? 'text-amber-700' : 'text-emerald-700'">
                                    {{ liveDifference > 0 ? '+' : '' }}{{ formatRp(liveDifference) }}
                                </span>
                            </div>

                            <div>
                                <label class="block font-semibold text-slate-700 mb-1">Catatan Tutup Shift</label>
                                <input v-model="closeForm.notes" type="text" placeholder="Catatan setoran / selisih..." class="w-full rounded-lg border border-slate-300 px-3 py-2" />
                            </div>

                            <button type="submit" :disabled="closeForm.processing" class="w-full py-2.5 rounded-xl bg-rose-600 hover:bg-rose-500 text-white font-bold cursor-pointer">
                                Tutup Shift &amp; Kunci Rekonsiliasi
                            </button>
                        </form>

                        <!-- Operational Expense Form -->
                        <form @submit.prevent="submitExpense" class="bg-white border border-slate-200 rounded-2xl p-4 space-y-2.5">
                            <h3 class="font-bold text-sm">Pengeluaran Operasional dari Laci</h3>
                            <input v-model.number="expenseForm.amount" type="number" min="1" required placeholder="Nominal Rp" class="w-full rounded-lg border border-slate-300 px-3 py-2 font-bold" />
                            <input v-model="expenseForm.notes" type="text" required placeholder="Keterangan (Bensin armada, makan kuli, dll.)" class="w-full rounded-lg border border-slate-300 px-3 py-2" />
                            <button type="submit" class="w-full py-2 rounded-xl bg-slate-900 text-white font-semibold cursor-pointer">
                                Catat Kas Keluar Laci
                            </button>
                        </form>
                    </template>
                </div>

                <!-- Shift Transactions & Past Shifts History -->
                <div class="lg:col-span-7 space-y-4 text-xs">
                    <div v-if="openShift" class="bg-white border border-slate-200 rounded-2xl p-4 space-y-2.5">
                        <h2 class="font-bold text-sm">Mutasi Kas Selama Shift Ini ({{ shiftTransactions.length }})</h2>
                        <div v-if="shiftTransactions.length === 0" class="text-slate-400 text-center py-6">Belum ada transaksi di shift ini.</div>
                        <div v-for="tx in shiftTransactions" :key="tx.id" class="border border-slate-100 rounded-lg p-2.5 flex justify-between">
                            <div>
                                <span class="font-mono text-[11px] font-bold">{{ tx.category }}</span> · {{ tx.financial_account?.name }}
                                <div class="text-slate-500">{{ tx.notes }}</div>
                            </div>
                            <strong :class="tx.transaction_type === 'IN' ? 'text-emerald-700' : 'text-rose-700'">
                                {{ tx.transaction_type === 'IN' ? '+' : '-' }}{{ formatRp(tx.amount) }}
                            </strong>
                        </div>
                    </div>

                    <div class="bg-white border border-slate-200 rounded-2xl p-4 space-y-2.5">
                        <h2 class="font-bold text-sm">Riwayat Rekonsiliasi Shift Cabang</h2>
                        <div class="overflow-x-auto">
                            <table class="w-full text-left">
                                <thead class="bg-slate-100 text-slate-600">
                                    <tr>
                                        <th class="px-3 py-2">Kasir</th>
                                        <th class="px-3 py-2">Laci</th>
                                        <th class="px-3 py-2">Status</th>
                                        <th class="px-3 py-2 text-right">Ekspektasi</th>
                                        <th class="px-3 py-2 text-right">Aktual</th>
                                        <th class="px-3 py-2 text-right">Selisih</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr v-for="s in closedShifts" :key="s.id" class="border-t border-slate-100">
                                        <td class="px-3 py-2 font-semibold">{{ s.user?.full_name }}</td>
                                        <td class="px-3 py-2">{{ s.financial_account?.name }}</td>
                                        <td class="px-3 py-2 font-bold">{{ s.status }}</td>
                                        <td class="px-3 py-2 text-right">{{ formatRp(s.expected_closing_cash) }}</td>
                                        <td class="px-3 py-2 text-right">{{ s.actual_closing_cash !== null ? formatRp(s.actual_closing_cash) : '-' }}</td>
                                        <td :class="['px-3 py-2 text-right font-bold', Number(s.difference_amount) < 0 ? 'text-rose-600' : 'text-emerald-700']">
                                            {{ s.difference_amount !== null ? formatRp(s.difference_amount) : '-' }}
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
