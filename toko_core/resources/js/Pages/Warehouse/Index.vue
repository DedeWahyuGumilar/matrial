<script setup>
import { ref } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';

const props = defineProps({
    branchWarehouses: Array,
    allWarehouses: Array,
    stocks: Array,
    offcuts: Array,
    productsForTransfer: Array,
    recentTransfers: Array,
    recentMovements: Array,
});

const activeTab = ref('stocks'); // stocks | offcuts | transfers | movements

const transferForm = useForm({
    from_warehouse_id: props.branchWarehouses?.[0]?.id || '',
    to_warehouse_id: props.allWarehouses?.[1]?.id || '',
    notes: '',
    items: [
        {
            product_id: props.productsForTransfer?.[0]?.id || '',
            product_uom_id: props.productsForTransfer?.[0]?.uoms?.[0]?.id || '',
            qty: 1,
        },
    ],
});

function getProductUoms(productId) {
    const prod = props.productsForTransfer.find((p) => p.id === Number(productId));
    return prod ? prod.uoms : [];
}

function onTransferProductChange(line) {
    const uoms = getProductUoms(line.product_id);
    if (uoms.length > 0) {
        line.product_uom_id = uoms[0].id;
    }
}

function addTransferLine() {
    const first = props.productsForTransfer?.[0];
    transferForm.items.push({
        product_id: first?.id || '',
        product_uom_id: first?.uoms?.[0]?.id || '',
        qty: 1,
    });
}

function removeTransferLine(idx) {
    if (transferForm.items.length > 1) {
        transferForm.items.splice(idx, 1);
    }
}

function submitTransfer() {
    transferForm.post('/warehouse/transfers', {
        preserveScroll: true,
        onSuccess: () => {
            transferForm.notes = '';
        },
    });
}

function scrapOffcut(offcutId) {
    if (!window.confirm('Tandai sisa potongan ini sebagai SCRAPPED (tidak layak jual)?')) return;
    router.post(`/warehouse/offcuts/${offcutId}/scrap`, {}, { preserveScroll: true });
}
</script>

<template>
    <Head title="Gudang, Off-Cut & Mutasi Stok" />

    <AppLayout>
        <div class="space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h1 class="text-lg font-bold text-slate-900">Manajemen Gudang, Potongan (Off-Cut) &amp; Mutasi Stok</h1>
                    <p class="text-xs text-slate-500">
                        Pantau stok fisik vs reservasi Barang Titip, kelola sisa potongan pipa/kabel, dan transfer stok antar etalase/gudang/cabang.
                    </p>
                </div>

                <div class="flex items-center gap-1.5 bg-white p-1 rounded-xl border border-slate-200 text-xs">
                    <button
                        type="button"
                        @click="activeTab = 'stocks'"
                        :class="['px-3 py-1.5 rounded-lg font-semibold cursor-pointer', activeTab === 'stocks' ? 'bg-slate-900 text-white' : 'text-slate-600']"
                    >
                        Stok Gudang ({{ stocks.length }})
                    </button>
                    <button
                        type="button"
                        @click="activeTab = 'offcuts'"
                        :class="['px-3 py-1.5 rounded-lg font-semibold cursor-pointer', activeTab === 'offcuts' ? 'bg-slate-900 text-white' : 'text-slate-600']"
                    >
                        Sisa Potongan ({{ offcuts.length }})
                    </button>
                    <button
                        type="button"
                        @click="activeTab = 'transfers'"
                        :class="['px-3 py-1.5 rounded-lg font-semibold cursor-pointer', activeTab === 'transfers' ? 'bg-slate-900 text-white' : 'text-slate-600']"
                    >
                        Transfer Stok
                    </button>
                    <button
                        type="button"
                        @click="activeTab = 'movements'"
                        :class="['px-3 py-1.5 rounded-lg font-semibold cursor-pointer', activeTab === 'movements' ? 'bg-slate-900 text-white' : 'text-slate-600']"
                    >
                        Kartu Stok Audit
                    </button>
                </div>
            </div>

            <div
                v-if="$page.props.errors?.transfer || $page.props.errors?.offcut"
                class="rounded-xl bg-rose-50 border border-rose-300 px-4 py-2.5 text-xs font-semibold text-rose-900"
            >
                {{ $page.props.errors.transfer || $page.props.errors.offcut }}
            </div>

            <!-- TAB 1: Warehouse Stocks -->
            <div v-if="activeTab === 'stocks'" class="bg-white border border-slate-200 rounded-2xl overflow-hidden">
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-xs">
                        <thead class="bg-slate-900 text-white">
                            <tr>
                                <th class="px-4 py-2.5">Gudang</th>
                                <th class="px-4 py-2.5">Kode</th>
                                <th class="px-4 py-2.5">Material</th>
                                <th class="px-4 py-2.5 text-right">Stok Fisik (`base_qty`)</th>
                                <th class="px-4 py-2.5 text-right">Barang Titip (`reserved`)</th>
                                <th class="px-4 py-2.5 text-right">Stok Bebas (`available`)</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="st in stocks" :key="st.id" class="border-t border-slate-100 hover:bg-slate-50">
                                <td class="px-4 py-2.5 font-semibold">{{ st.warehouse?.code }}</td>
                                <td class="px-4 py-2.5 font-mono text-orange-600 font-bold">{{ st.product?.short_code }}</td>
                                <td class="px-4 py-2.5">{{ st.product?.name }}</td>
                                <td class="px-4 py-2.5 text-right font-mono">{{ Number(st.base_qty).toLocaleString('id-ID') }} {{ st.product?.base_unit?.code }}</td>
                                <td class="px-4 py-2.5 text-right font-mono text-amber-700">{{ Number(st.reserved_base_qty).toLocaleString('id-ID') }}</td>
                                <td class="px-4 py-2.5 text-right font-mono font-bold text-emerald-700">
                                    {{ Number(st.available_base_qty).toLocaleString('id-ID') }} {{ st.product?.base_unit?.code }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- TAB 2: Offcuts -->
            <div v-if="activeTab === 'offcuts'" class="bg-white border border-slate-200 rounded-2xl p-4 space-y-3">
                <h2 class="font-bold text-sm">Daftar Potongan Pipa / Kabel / Seng (`product_offcuts`)</h2>
                <div v-if="offcuts.length === 0" class="text-xs text-slate-400 py-8 text-center">Tidak ada potongan aktif.</div>
                <div v-else class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-2.5">
                    <div v-for="oc in offcuts" :key="oc.id" class="border border-slate-200 rounded-xl p-3 flex items-center justify-between text-xs">
                        <div>
                            <div class="font-bold">{{ oc.product?.short_code }} — {{ oc.product?.name }}</div>
                            <div class="text-slate-600 mt-0.5">
                                Gudang: <strong>{{ oc.warehouse?.code }}</strong> · Panjang:
                                <strong class="text-sky-700">{{ Number(oc.length_base) }} {{ oc.product?.base_unit?.code }}</strong>
                            </div>
                            <div class="text-[11px] text-slate-400">Ref: {{ oc.source_reference || '-' }} · Status: {{ oc.status }}</div>
                        </div>
                        <button
                            v-if="oc.status === 'AVAILABLE'"
                            type="button"
                            @click="scrapOffcut(oc.id)"
                            class="px-2.5 py-1.5 rounded-lg bg-rose-50 hover:bg-rose-100 text-rose-700 font-semibold cursor-pointer"
                        >
                            Scrap
                        </button>
                    </div>
                </div>
            </div>

            <!-- TAB 3: Stock Transfers -->
            <div v-if="activeTab === 'transfers'" class="grid grid-cols-1 lg:grid-cols-12 gap-4">
                <form @submit.prevent="submitTransfer" class="lg:col-span-5 bg-white border border-slate-200 rounded-2xl p-4 space-y-3 text-xs">
                    <h2 class="font-bold text-sm">Buat Mutasi / Transfer Stok Antar Gudang</h2>
                    <div class="grid grid-cols-2 gap-2.5">
                        <div>
                            <label class="block font-semibold text-slate-600 mb-1">Dari Gudang Asal</label>
                            <select v-model="transferForm.from_warehouse_id" class="w-full rounded-lg border border-slate-300 px-2.5 py-2">
                                <option v-for="w in branchWarehouses" :key="w.id" :value="w.id">{{ w.code }} — {{ w.name }}</option>
                            </select>
                        </div>
                        <div>
                            <label class="block font-semibold text-slate-600 mb-1">Ke Gudang Tujuan</label>
                            <select v-model="transferForm.to_warehouse_id" class="w-full rounded-lg border border-slate-300 px-2.5 py-2">
                                <option v-for="w in allWarehouses" :key="w.id" :value="w.id">
                                    [{{ w.branch?.code }}] {{ w.code }} — {{ w.name }}
                                </option>
                            </select>
                        </div>
                    </div>

                    <div class="space-y-2">
                        <div v-for="(line, idx) in transferForm.items" :key="idx" class="grid grid-cols-12 gap-1.5 items-end bg-slate-50 p-2 rounded-lg border">
                            <div class="col-span-6">
                                <label class="block text-[10px] text-slate-500">Produk</label>
                                <select
                                    v-model="line.product_id"
                                    @change="onTransferProductChange(line)"
                                    class="w-full rounded border border-slate-300 bg-white px-2 py-1.5"
                                >
                                    <option v-for="p in productsForTransfer" :key="p.id" :value="p.id">
                                        {{ p.short_code }} — {{ p.name }}
                                    </option>
                                </select>
                            </div>
                            <div class="col-span-3">
                                <label class="block text-[10px] text-slate-500">UoM</label>
                                <select v-model="line.product_uom_id" class="w-full rounded border border-slate-300 bg-white px-2 py-1.5">
                                    <option v-for="u in getProductUoms(line.product_id)" :key="u.id" :value="u.id">
                                        {{ u.unit?.code }}
                                    </option>
                                </select>
                            </div>
                            <div class="col-span-2">
                                <label class="block text-[10px] text-slate-500">Qty</label>
                                <input v-model.number="line.qty" type="number" min="0.01" step="any" class="w-full rounded border border-slate-300 bg-white px-2 py-1.5 font-bold" />
                            </div>
                            <div class="col-span-1 text-right">
                                <button type="button" @click="removeTransferLine(idx)" class="text-rose-600 font-bold px-1 py-1.5 cursor-pointer">✕</button>
                            </div>
                        </div>
                        <button type="button" @click="addTransferLine" class="text-orange-600 font-semibold">+ Tambah Baris Barang</button>
                    </div>

                    <div>
                        <label class="block font-semibold text-slate-600 mb-1">Catatan</label>
                        <input v-model="transferForm.notes" type="text" placeholder="Contoh: Isi ulang stok etalase depan" class="w-full rounded-lg border border-slate-300 px-2.5 py-2" />
                    </div>

                    <button
                        type="submit"
                        :disabled="transferForm.processing"
                        class="w-full py-2.5 rounded-xl bg-orange-600 hover:bg-orange-500 text-white font-bold cursor-pointer"
                    >
                        Eksekusi Mutasi Stok
                    </button>
                </form>

                <div class="lg:col-span-7 bg-white border border-slate-200 rounded-2xl p-4 space-y-2.5 text-xs">
                    <h2 class="font-bold text-sm">Riwayat Mutasi Gudang</h2>
                    <div v-for="tr in recentTransfers" :key="tr.id" class="border border-slate-200 rounded-xl p-3 space-y-1">
                        <div class="flex justify-between font-bold">
                            <span>{{ tr.transfer_number }}</span>
                            <span class="text-emerald-700">{{ tr.from_warehouse?.code }} → {{ tr.to_warehouse?.code }}</span>
                        </div>
                        <div class="text-slate-600">
                            <span v-for="(it, idx) in tr.items" :key="it.id">
                                {{ Number(it.qty) }} {{ it.product_uom?.unit?.code }} {{ it.product?.short_code }}<span v-if="idx < tr.items.length - 1">, </span>
                            </span>
                        </div>
                    </div>
                </div>
            </div>

            <!-- TAB 4: Append-Only Stock Movements Audit -->
            <div v-if="activeTab === 'movements'" class="bg-white border border-slate-200 rounded-2xl overflow-hidden">
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-xs">
                        <thead class="bg-slate-900 text-white">
                            <tr>
                                <th class="px-3 py-2.5">Waktu</th>
                                <th class="px-3 py-2.5">Gudang</th>
                                <th class="px-3 py-2.5">Produk</th>
                                <th class="px-3 py-2.5">Tipe</th>
                                <th class="px-3 py-2.5 text-right">Mutasi (`base_qty`)</th>
                                <th class="px-3 py-2.5 text-right">Saldo Akhir</th>
                                <th class="px-3 py-2.5">Keterangan</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="mv in recentMovements" :key="mv.id" class="border-t border-slate-100">
                                <td class="px-3 py-2 text-slate-500">{{ mv.created_at }}</td>
                                <td class="px-3 py-2 font-semibold">{{ mv.warehouse?.code }}</td>
                                <td class="px-3 py-2">{{ mv.product?.short_code }} — {{ mv.product?.name }}</td>
                                <td class="px-3 py-2 font-mono text-[11px]">{{ mv.movement_type }}</td>
                                <td :class="['px-3 py-2 text-right font-mono font-bold', Number(mv.base_qty_delta) >= 0 ? 'text-emerald-700' : 'text-rose-700']">
                                    {{ Number(mv.base_qty_delta) > 0 ? '+' : '' }}{{ Number(mv.base_qty_delta) }}
                                </td>
                                <td class="px-3 py-2 text-right font-mono">{{ Number(mv.balance_after) }}</td>
                                <td class="px-3 py-2 text-slate-600">{{ mv.notes }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
