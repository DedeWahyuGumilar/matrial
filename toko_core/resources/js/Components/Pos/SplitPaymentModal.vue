<script setup>
import { computed, ref, watch } from 'vue';

const props = defineProps({
    show: Boolean,
    grandTotal: { type: Number, default: 0 },
    storeSubtotal: { type: Number, default: 0 },
    contractorMarkupTotal: { type: Number, default: 0 },
    discountAmount: { type: Number, default: 0 },
    shippingFee: { type: Number, default: 0 },
    customer: { type: Object, default: null },
    financialAccounts: { type: Array, default: () => [] },
    openShift: { type: Object, default: null },
    processing: Boolean,
});

const emit = defineEmits(['close', 'confirm']);

const payments = ref([]);
const dueDate = ref('');

const defaultCashAccountId = computed(() => {
    if (props.openShift?.financial_account_id) {
        return props.openShift.financial_account_id;
    }
    const drawer = props.financialAccounts.find((a) => a.account_type === 'CASH_DRAWER');
    return drawer?.id || props.financialAccounts[0]?.id || null;
});

const defaultBankAccountId = computed(() => {
    const bank = props.financialAccounts.find((a) => a.account_type === 'BANK');
    return bank?.id || props.financialAccounts[0]?.id || null;
});

watch(
    () => props.show,
    (isOpen) => {
        if (isOpen) {
            payments.value = [
                {
                    payment_method: 'CASH',
                    financial_account_id: defaultCashAccountId.value,
                    amount: Math.round(props.grandTotal),
                    reference_no: '',
                },
            ];
            dueDate.value = '';
        }
    }
);

function onMethodChange(row) {
    if (row.payment_method === 'CASH') {
        row.financial_account_id = defaultCashAccountId.value;
    } else if (row.payment_method === 'TRANSFER' || row.payment_method === 'QRIS') {
        row.financial_account_id = defaultBankAccountId.value;
    } else if (row.payment_method === 'DEPOSIT_USE') {
        row.financial_account_id = null;
    }
}

function addPaymentRow() {
    const remaining = Math.max(0, Math.round(props.grandTotal - totalEntered.value));
    payments.value.push({
        payment_method: 'TRANSFER',
        financial_account_id: defaultBankAccountId.value,
        amount: remaining,
        reference_no: '',
    });
}

function removePaymentRow(index) {
    payments.value.splice(index, 1);
}

function setFullCash() {
    payments.value = [
        {
            payment_method: 'CASH',
            financial_account_id: defaultCashAccountId.value,
            amount: Math.round(props.grandTotal),
            reference_no: '',
        },
    ];
}

function setFullKasbon() {
    payments.value = [];
}

function setDpHalf() {
    payments.value = [
        {
            payment_method: 'CASH',
            financial_account_id: defaultCashAccountId.value,
            amount: Math.round(props.grandTotal / 2),
            reference_no: '',
        },
    ];
}

const totalEntered = computed(() =>
    payments.value.reduce((sum, p) => sum + (Number(p.amount) || 0), 0)
);

const changeAmount = computed(() =>
    Math.max(0, Math.round(totalEntered.value - props.grandTotal))
);

const remainingKasbon = computed(() =>
    Math.max(0, Math.round(props.grandTotal - totalEntered.value))
);

const exceedsCreditLimit = computed(() => {
    if (remainingKasbon.value <= 0 || !props.customer) return false;
    const projected = Number(props.customer.current_ar_balance || 0) + remainingKasbon.value;
    return projected > Number(props.customer.credit_limit || 0);
});

function formatRp(val) {
    return 'Rp ' + Math.round(Number(val) || 0).toLocaleString('id-ID');
}

function submitCheckout() {
    const validRows = payments.value
        .filter((p) => Number(p.amount) > 0)
        .map((p) => ({
            payment_method: p.payment_method,
            financial_account_id: p.payment_method === 'DEPOSIT_USE' ? null : p.financial_account_id,
            amount: Number(p.amount),
            reference_no: p.reference_no || null,
        }));

    emit('confirm', {
        payments: validRows,
        due_date: dueDate.value || null,
    });
}
</script>

<template>
    <div v-if="show" class="fixed inset-0 z-40 bg-slate-950/70 backdrop-blur-xs flex items-center justify-center p-4">
        <div class="bg-white rounded-2xl shadow-2xl border border-slate-200 w-full max-w-2xl max-h-[92vh] flex flex-col overflow-hidden">
            <!-- Header -->
            <div class="px-5 py-3.5 bg-slate-900 text-white flex items-center justify-between">
                <div>
                    <h3 class="font-bold text-sm">Pembayaran POS (Split Payment &amp; Kasbon)</h3>
                    <p class="text-[11px] text-slate-400">
                        Pelanggan: {{ customer ? `${customer.name} (${customer.tier})` : 'Umum / Walk-in (Wajib Lunas)' }}
                    </p>
                </div>
                <button type="button" @click="emit('close')" class="px-2 py-1 rounded bg-slate-800 text-xs cursor-pointer">✕</button>
            </div>

            <!-- Body -->
            <div class="p-5 overflow-y-auto space-y-4">
                <!-- Summary Cards -->
                <div class="grid grid-cols-2 sm:grid-cols-3 gap-2.5 bg-slate-50 border border-slate-200 rounded-xl p-3.5">
                    <div>
                        <div class="text-[11px] text-slate-500">Omzet Toko</div>
                        <div class="text-sm font-bold text-slate-800">{{ formatRp(storeSubtotal - discountAmount + shippingFee) }}</div>
                    </div>
                    <div v-if="contractorMarkupTotal > 0">
                        <div class="text-[11px] text-amber-700">Titipan Up-Price Pemborong</div>
                        <div class="text-sm font-bold text-amber-700">{{ formatRp(contractorMarkupTotal) }}</div>
                    </div>
                    <div>
                        <div class="text-[11px] text-slate-500">GRAND TOTAL NOTA</div>
                        <div class="text-lg font-black text-orange-600">{{ formatRp(grandTotal) }}</div>
                    </div>
                </div>

                <!-- Quick Presets -->
                <div class="flex flex-wrap items-center gap-2">
                    <button
                        type="button"
                        @click="setFullCash"
                        class="px-3 py-1.5 rounded-lg bg-slate-900 text-white text-xs font-semibold cursor-pointer"
                    >
                        Uang Pas Tunai
                    </button>
                    <button
                        v-if="customer"
                        type="button"
                        @click="setDpHalf"
                        class="px-3 py-1.5 rounded-lg bg-slate-200 hover:bg-slate-300 text-slate-800 text-xs font-semibold cursor-pointer"
                    >
                        DP 50%
                    </button>
                    <button
                        v-if="customer"
                        type="button"
                        @click="setFullKasbon"
                        class="px-3 py-1.5 rounded-lg bg-amber-100 hover:bg-amber-200 text-amber-900 text-xs font-semibold cursor-pointer"
                    >
                        Full Kasbon (Rp 0 Bayar)
                    </button>
                    <button
                        type="button"
                        @click="addPaymentRow"
                        class="ml-auto px-3 py-1.5 rounded-lg border border-orange-500 text-orange-700 hover:bg-orange-50 text-xs font-semibold cursor-pointer"
                    >
                        + Tambah Metode Bayar (Split)
                    </button>
                </div>

                <!-- Payment Split Rows -->
                <div v-if="payments.length === 0" class="rounded-xl border border-dashed border-amber-300 bg-amber-50/60 p-4 text-center text-xs text-amber-900">
                    Tidak ada pembayaran langsung — seluruh tagihan <strong>{{ formatRp(grandTotal) }}</strong> akan dicatat sebagai <strong>Kasbon Proyek (UNPAID)</strong>.
                </div>

                <div v-else class="space-y-2.5">
                    <div
                        v-for="(row, idx) in payments"
                        :key="idx"
                        class="grid grid-cols-1 sm:grid-cols-12 gap-2 items-end bg-slate-50 border border-slate-200 rounded-xl p-3"
                    >
                        <div class="sm:col-span-3">
                            <label class="block text-[11px] font-semibold text-slate-600 mb-1">Metode</label>
                            <select
                                v-model="row.payment_method"
                                @change="onMethodChange(row)"
                                class="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-2 text-xs font-semibold"
                            >
                                <option value="CASH">CASH (Tunai)</option>
                                <option value="TRANSFER">TRANSFER Bank</option>
                                <option value="QRIS">QRIS</option>
                                <option v-if="customer && Number(customer.deposit_balance) > 0" value="DEPOSIT_USE">
                                    DEPOSIT ({{ formatRp(customer.deposit_balance) }})
                                </option>
                            </select>
                        </div>

                        <div class="sm:col-span-4">
                            <label class="block text-[11px] font-semibold text-slate-600 mb-1">Akun Kas / Bank Cabang</label>
                            <select
                                v-if="row.payment_method !== 'DEPOSIT_USE'"
                                v-model="row.financial_account_id"
                                class="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-2 text-xs"
                            >
                                <option v-for="acc in financialAccounts" :key="acc.id" :value="acc.id">
                                    {{ acc.name }} ({{ acc.account_type }})
                                </option>
                            </select>
                            <div v-else class="px-2.5 py-2 text-xs text-emerald-700 font-semibold bg-emerald-50 rounded-lg border border-emerald-200">
                                Potong Deposit Pelanggan
                            </div>
                        </div>

                        <div class="sm:col-span-4">
                            <label class="block text-[11px] font-semibold text-slate-600 mb-1">Nominal (Rp)</label>
                            <input
                                v-model.number="row.amount"
                                type="number"
                                min="0"
                                step="any"
                                class="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-2 text-xs font-bold text-right"
                            />
                        </div>

                        <div class="sm:col-span-1 flex justify-end">
                            <button
                                type="button"
                                @click="removePaymentRow(idx)"
                                class="px-2.5 py-2 rounded-lg bg-rose-50 hover:bg-rose-100 text-rose-700 text-xs font-bold cursor-pointer"
                            >
                                ✕
                            </button>
                        </div>

                        <div v-if="row.payment_method !== 'CASH'" class="sm:col-span-12">
                            <input
                                v-model="row.reference_no"
                                type="text"
                                placeholder="Nomor Referensi Transfer / QRIS (opsional)"
                                class="w-full rounded-lg border border-slate-200 bg-white px-2.5 py-1.5 text-xs"
                            />
                        </div>
                    </div>
                </div>

                <!-- Live Calculation Footer -->
                <div class="rounded-xl border border-slate-200 p-3.5 space-y-2 text-xs">
                    <div class="flex justify-between">
                        <span class="text-slate-600">Total Pembayaran Diterima:</span>
                        <span class="font-bold">{{ formatRp(totalEntered) }}</span>
                    </div>

                    <div v-if="changeAmount > 0" class="flex justify-between text-emerald-700 font-bold text-sm pt-1 border-t border-slate-100">
                        <span>Kembalian Tunai:</span>
                        <span>{{ formatRp(changeAmount) }}</span>
                    </div>

                    <div v-if="remainingKasbon > 0" class="pt-2 border-t border-slate-200 space-y-2">
                        <div class="flex justify-between text-amber-800 font-bold text-sm">
                            <span>Sisa Masuk Kasbon (AR):</span>
                            <span>{{ formatRp(remainingKasbon) }}</span>
                        </div>

                        <div v-if="!customer" class="text-rose-600 font-semibold">
                            ⚠ Pelanggan Umum tidak dapat Kasbon. Pilih pelanggan di keranjang atau lunasi penuh.
                        </div>

                        <div v-else class="flex flex-wrap items-center justify-between gap-2">
                            <span :class="exceedsCreditLimit ? 'text-rose-600 font-semibold' : 'text-slate-600'">
                                Sisa Plafon Kredit: {{ formatRp(Math.max(0, Number(customer.credit_limit) - Number(customer.current_ar_balance))) }}
                                <strong v-if="exceedsCreditLimit"> (Melebihi Plafon — Butuh PIN Owner!)</strong>
                            </span>

                            <div class="flex items-center gap-1.5">
                                <label class="text-[11px] text-slate-600">Jatuh Tempo:</label>
                                <input
                                    v-model="dueDate"
                                    type="date"
                                    class="rounded border border-slate-300 px-2 py-1 text-xs"
                                />
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Footer Actions -->
            <div class="px-5 py-3.5 bg-slate-50 border-t border-slate-200 flex items-center justify-end gap-2">
                <button
                    type="button"
                    @click="emit('close')"
                    class="px-4 py-2 rounded-lg border border-slate-300 text-xs font-semibold cursor-pointer"
                >
                    Kembali
                </button>
                <button
                    type="button"
                    :disabled="processing || (remainingKasbon > 0 && !customer)"
                    @click="submitCheckout"
                    class="px-5 py-2 rounded-lg bg-orange-600 hover:bg-orange-500 disabled:opacity-50 text-white text-xs font-bold cursor-pointer"
                >
                    {{ processing ? 'Memproses Transaksi...' : 'Selesaikan & Cetak Struk' }}
                </button>
            </div>
        </div>
    </div>
</template>
