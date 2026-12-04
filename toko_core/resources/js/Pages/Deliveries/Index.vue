<script setup>
import { computed, ref } from 'vue';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';

const props = defineProps({
    pendingInvoices: Array,
    deliveryOrders: Array,
    warehouses: Array,
    drivers: Array,
});

const page = usePage();
const userRole = computed(() => page.props.auth?.user?.role);
const canCreateDo = computed(() => userRole.value !== 'SUPIR');

const selectedInvoice = ref(null);
const doForm = useForm({
    sales_invoice_id: null,
    warehouse_id: props.warehouses?.[0]?.id || '',
    driver_id: props.drivers?.[0]?.id || '',
    vehicle_plate: 'B 9124 KQA',
    shipping_address: '',
    recipient_name: '',
    notes: '',
    items: [],
});

function selectPendingInvoice(inv) {
    selectedInvoice.value = inv;
    doForm.sales_invoice_id = inv.id;
    doForm.shipping_address = inv.customer?.address || '';
    doForm.recipient_name = inv.customer?.name || '';
    doForm.items = inv.items.map((it) => ({
        sales_invoice_item_id: it.id,
        product_name: it.product_name,
        short_code: it.short_code,
        unit_code: it.unit_code,
        max_qty: it.remaining_uom_qty,
        qty: it.remaining_uom_qty,
    }));
}

function submitCreateDo() {
    const validItems = doForm.items
        .filter((i) => Number(i.qty) > 0)
        .map((i) => ({
            sales_invoice_item_id: i.sales_invoice_item_id,
            qty: Number(i.qty),
        }));

    doForm
        .transform((data) => ({
            ...data,
            items: validItems,
        }))
        .post('/deliveries', {
            preserveScroll: true,
            onSuccess: () => {
                selectedInvoice.value = null;
            },
        });
}

function confirmDelivered(doRow) {
    const recipient = window.prompt('Nama penerima tanda tangan di proyek:', doRow.recipient_name || 'Mandor Proyek');
    if (!recipient) return;

    router.post(
        `/deliveries/${doRow.id}/deliver`,
        {
            recipient_name: recipient,
            notes: 'Barang diterima lengkap di lokasi proyek',
        },
        { preserveScroll: true }
    );
}

function openPrintSj(doId) {
    window.open(`/deliveries/${doId}/print`, '_blank', 'width=820,height=720');
}
</script>

<template>
    <Head title="Surat Jalan & Barang Titip" />

    <AppLayout>
        <div class="space-y-4">
            <div class="flex items-center justify-between">
                <div>
                    <h1 class="text-lg font-bold text-slate-900">Surat Jalan &amp; Pengiriman Bertahap (Barang Titip)</h1>
                    <p class="text-xs text-slate-500">
                        Terbitkan Surat Jalan parsial dari nota Barang Titip (otomatis memotong stok fisik &amp; melepas reservasi).
                    </p>
                </div>
            </div>

            <div
                v-if="$page.props.errors?.delivery"
                class="rounded-xl bg-rose-50 border border-rose-300 px-4 py-2.5 text-xs font-semibold text-rose-900"
            >
                {{ $page.props.errors.delivery }}
            </div>

            <div class="grid grid-cols-1 lg:grid-cols-12 gap-4">
                <!-- Pending / Partial Barang Titip Invoices -->
                <div v-if="canCreateDo" class="lg:col-span-5 bg-white border border-slate-200 rounded-2xl p-4 space-y-3">
                    <h2 class="font-bold text-sm text-slate-800">
                        Antrean Barang Titip Belum Terkirim ({{ pendingInvoices.length }})
                    </h2>

                    <div v-if="pendingInvoices.length === 0" class="text-xs text-slate-400 py-8 text-center border border-dashed rounded-xl">
                        Tidak ada antrean Barang Titip saat ini.
                    </div>

                    <div v-else class="space-y-2.5 max-h-[68vh] overflow-y-auto pr-1">
                        <div
                            v-for="inv in pendingInvoices"
                            :key="inv.id"
                            :class="[
                                'rounded-xl border p-3 space-y-2 text-xs transition',
                                selectedInvoice?.id === inv.id ? 'border-orange-500 bg-orange-50/40' : 'border-slate-200 bg-slate-50/50',
                            ]"
                        >
                            <div class="flex items-center justify-between">
                                <span class="font-bold text-slate-900">{{ inv.invoice_number }}</span>
                                <span class="px-2 py-0.5 rounded bg-amber-100 text-amber-900 text-[10px] font-bold">
                                    {{ inv.delivery_status }}
                                </span>
                            </div>
                            <div class="text-slate-600">
                                Pelanggan: <strong>{{ inv.customer?.name }}</strong> · {{ inv.invoice_date }}
                            </div>
                            <ul class="text-[11px] text-slate-700 space-y-0.5 pl-3 list-disc">
                                <li v-for="it in inv.items" :key="it.id">
                                    {{ it.product_name }} — Sisa kirim: <strong>{{ it.remaining_uom_qty }} {{ it.unit_code }}</strong>
                                </li>
                            </ul>
                            <button
                                type="button"
                                @click="selectPendingInvoice(inv)"
                                class="w-full py-1.5 rounded-lg bg-slate-900 hover:bg-orange-600 text-white font-semibold cursor-pointer"
                            >
                                Buat Surat Jalan Kirim →
                            </button>
                        </div>
                    </div>
                </div>

                <!-- Right Column: Create DO Form (if selected) + History -->
                <div :class="canCreateDo ? 'lg:col-span-7 space-y-4' : 'lg:col-span-12 space-y-4'">
                    <!-- Issue Partial Surat Jalan Form -->
                    <form
                        v-if="selectedInvoice && canCreateDo"
                        @submit.prevent="submitCreateDo"
                        class="bg-white border-2 border-orange-500 rounded-2xl p-4 space-y-3 shadow-sm text-xs"
                    >
                        <div class="flex items-center justify-between border-b pb-2">
                            <h3 class="font-bold text-sm text-orange-700">
                                Terbitkan Surat Jalan — {{ selectedInvoice.invoice_number }}
                            </h3>
                            <button type="button" @click="selectedInvoice = null" class="text-slate-400 hover:text-slate-700 cursor-pointer">✕</button>
                        </div>

                        <div class="grid grid-cols-1 sm:grid-cols-3 gap-2.5">
                            <div>
                                <label class="block font-semibold text-slate-600 mb-1">Gudang Muat Barang</label>
                                <select v-model="doForm.warehouse_id" required class="w-full rounded-lg border border-slate-300 px-2.5 py-2">
                                    <option v-for="wh in warehouses" :key="wh.id" :value="wh.id">
                                        {{ wh.code }} — {{ wh.name }}
                                    </option>
                                </select>
                            </div>
                            <div>
                                <label class="block font-semibold text-slate-600 mb-1">Supir Pengantar</label>
                                <select v-model="doForm.driver_id" class="w-full rounded-lg border border-slate-300 px-2.5 py-2">
                                    <option :value="''">-- Tanpa Supir --</option>
                                    <option v-for="d in drivers" :key="d.id" :value="d.id">{{ d.full_name }}</option>
                                </select>
                            </div>
                            <div>
                                <label class="block font-semibold text-slate-600 mb-1">Plat Nomor Armada</label>
                                <input v-model="doForm.vehicle_plate" type="text" class="w-full rounded-lg border border-slate-300 px-2.5 py-2" />
                            </div>
                        </div>

                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                            <div>
                                <label class="block font-semibold text-slate-600 mb-1">Penerima di Proyek</label>
                                <input v-model="doForm.recipient_name" type="text" class="w-full rounded-lg border border-slate-300 px-2.5 py-2" />
                            </div>
                            <div>
                                <label class="block font-semibold text-slate-600 mb-1">Alamat Pengiriman Proyek</label>
                                <input v-model="doForm.shipping_address" type="text" class="w-full rounded-lg border border-slate-300 px-2.5 py-2" />
                            </div>
                        </div>

                        <!-- Partial Shipment Item Quantities -->
                        <div class="border border-slate-200 rounded-xl overflow-hidden">
                            <table class="w-full text-left text-xs">
                                <thead class="bg-slate-100 text-slate-600">
                                    <tr>
                                        <th class="px-3 py-2">Material</th>
                                        <th class="px-3 py-2 text-right">Sisa Hak</th>
                                        <th class="px-3 py-2 text-right w-36">Qty Dikirim Sekarang</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr v-for="row in doForm.items" :key="row.sales_invoice_item_id" class="border-t border-slate-100">
                                        <td class="px-3 py-2 font-semibold">{{ row.short_code }} — {{ row.product_name }}</td>
                                        <td class="px-3 py-2 text-right text-slate-500">{{ row.max_qty }} {{ row.unit_code }}</td>
                                        <td class="px-3 py-2">
                                            <div class="flex items-center gap-1 justify-end">
                                                <input
                                                    v-model.number="row.qty"
                                                    type="number"
                                                    min="0"
                                                    :max="row.max_qty"
                                                    step="any"
                                                    class="w-24 rounded border border-slate-300 px-2 py-1 text-right font-bold"
                                                />
                                                <span class="text-[11px] font-semibold">{{ row.unit_code }}</span>
                                            </div>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>

                        <div class="flex justify-end gap-2">
                            <button
                                type="submit"
                                :disabled="doForm.processing"
                                class="px-5 py-2 rounded-xl bg-orange-600 hover:bg-orange-500 text-white font-bold cursor-pointer"
                            >
                                {{ doForm.processing ? 'Memproses...' : 'Terbitkan & Potong Stok Gudang' }}
                            </button>
                        </div>
                    </form>

                    <!-- Delivery Orders History & Driver Confirmation -->
                    <div class="bg-white border border-slate-200 rounded-2xl p-4 space-y-3">
                        <h2 class="font-bold text-sm text-slate-800">Daftar Surat Jalan ({{ deliveryOrders.length }})</h2>

                        <div v-if="deliveryOrders.length === 0" class="text-xs text-slate-400 py-8 text-center">
                            Belum ada Surat Jalan diterbitkan pada cabang ini.
                        </div>

                        <div v-else class="space-y-2.5">
                            <div
                                v-for="sj in deliveryOrders"
                                :key="sj.id"
                                class="border border-slate-200 rounded-xl p-3.5 flex flex-wrap items-center justify-between gap-3 text-xs"
                            >
                                <div class="space-y-1">
                                    <div class="flex items-center gap-2">
                                        <span class="font-bold text-slate-900">{{ sj.do_number }}</span>
                                        <span class="text-slate-500">({{ sj.sales_invoice?.invoice_number }})</span>
                                        <span
                                            :class="[
                                                'px-2 py-0.5 rounded text-[10px] font-bold',
                                                sj.status === 'DELIVERED' ? 'bg-emerald-100 text-emerald-800' : 'bg-sky-100 text-sky-800',
                                            ]"
                                        >
                                            {{ sj.status }}
                                        </span>
                                    </div>
                                    <div class="text-slate-600">
                                        Tujuan: <strong>{{ sj.recipient_name || sj.sales_invoice?.customer?.name }}</strong> ·
                                        Gudang: {{ sj.warehouse?.code }} · Armada: {{ sj.vehicle_plate || '-' }} ({{ sj.driver?.full_name || 'Tanpa Supir' }})
                                    </div>
                                    <div class="text-[11px] text-slate-500">
                                        Muatan:
                                        <span v-for="(it, idx) in sj.items" :key="it.id">
                                            {{ Number(it.qty) }} {{ it.product_uom?.unit?.code }} {{ it.product?.name }}<span v-if="idx < sj.items.length - 1">, </span>
                                        </span>
                                    </div>
                                </div>

                                <div class="flex items-center gap-2">
                                    <button
                                        type="button"
                                        @click="openPrintSj(sj.id)"
                                        class="px-3 py-1.5 rounded-lg border border-slate-300 hover:bg-slate-50 font-semibold cursor-pointer"
                                    >
                                        Cetak SJ
                                    </button>
                                    <button
                                        v-if="sj.status === 'SHIPPED' || sj.status === 'DRAFT'"
                                        type="button"
                                        @click="confirmDelivered(sj)"
                                        class="px-3 py-1.5 rounded-lg bg-emerald-600 hover:bg-emerald-500 text-white font-bold cursor-pointer"
                                    >
                                        Konfirmasi Sampai
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
