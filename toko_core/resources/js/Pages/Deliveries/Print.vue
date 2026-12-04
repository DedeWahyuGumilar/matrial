<script setup>
import { onMounted } from 'vue';
import { Head } from '@inertiajs/vue3';

defineProps({
    deliveryOrder: Object,
});

onMounted(() => {
    setTimeout(() => window.print(), 250);
});

function triggerPrint() {
    window.print();
}
</script>

<template>
    <Head :title="`Surat Jalan ${deliveryOrder.do_number}`" />

    <div class="max-w-3xl mx-auto p-6 bg-white text-slate-950 text-xs">
        <div class="print:hidden mb-4 flex justify-end">
            <button
                type="button"
                @click="triggerPrint"
                class="px-4 py-2 rounded-lg bg-slate-900 text-white font-semibold cursor-pointer"
            >
                Cetak Surat Jalan
            </button>
        </div>

        <div class="border-2 border-slate-900 p-5 space-y-4">
            <div class="flex justify-between items-start border-b-2 border-slate-900 pb-3">
                <div>
                    <h1 class="text-lg font-black uppercase">{{ deliveryOrder.branch?.receipt_header_name }}</h1>
                    <p class="text-[11px]">{{ deliveryOrder.branch?.receipt_address }}</p>
                    <p class="text-[11px]">Telp/WA: {{ deliveryOrder.branch?.receipt_phone }}</p>
                </div>
                <div class="text-right">
                    <div class="text-base font-black tracking-wide">SURAT JALAN PENGIRIMAN</div>
                    <div class="font-mono font-bold text-sm mt-0.5">{{ deliveryOrder.do_number }}</div>
                    <div class="text-[11px]">Ref Nota: {{ deliveryOrder.sales_invoice?.invoice_number }}</div>
                </div>
            </div>

            <div class="grid grid-cols-2 gap-4 text-xs">
                <div class="space-y-1">
                    <div><strong>Kepada Yth:</strong> {{ deliveryOrder.recipient_name || deliveryOrder.sales_invoice?.customer?.name }}</div>
                    <div><strong>Alamat Proyek:</strong> {{ deliveryOrder.shipping_address || '-' }}</div>
                </div>
                <div class="space-y-1 text-right">
                    <div><strong>Gudang Muat:</strong> {{ deliveryOrder.warehouse?.name }}</div>
                    <div><strong>Supir / Nopol:</strong> {{ deliveryOrder.driver?.full_name || '-' }} / {{ deliveryOrder.vehicle_plate || '-' }}</div>
                </div>
            </div>

            <!-- Quantities Only (Zero Prices on Project Delivery Note) -->
            <table class="w-full border-collapse border border-slate-900 text-xs">
                <thead>
                    <tr class="bg-slate-100">
                        <th class="border border-slate-900 px-3 py-2 text-left w-10">No</th>
                        <th class="border border-slate-900 px-3 py-2 text-left">Kode</th>
                        <th class="border border-slate-900 px-3 py-2 text-left">Nama Barang Material</th>
                        <th class="border border-slate-900 px-3 py-2 text-right">Kuantitas Kirim</th>
                        <th class="border border-slate-900 px-3 py-2 text-left">Satuan</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="(item, idx) in deliveryOrder.items" :key="item.id">
                        <td class="border border-slate-900 px-3 py-2">{{ idx + 1 }}</td>
                        <td class="border border-slate-900 px-3 py-2 font-mono">{{ item.product?.short_code }}</td>
                        <td class="border border-slate-900 px-3 py-2 font-semibold">{{ item.product?.name }}</td>
                        <td class="border border-slate-900 px-3 py-2 text-right font-bold">{{ Number(item.qty) }}</td>
                        <td class="border border-slate-900 px-3 py-2">{{ item.product_uom?.unit?.code }}</td>
                    </tr>
                </tbody>
            </table>

            <p class="text-[11px] italic">
                Catatan: Mohon periksa jumlah dan kondisi fisik material sebelum armada meninggalkan lokasi proyek.
            </p>

            <div class="grid grid-cols-3 gap-4 pt-4 text-center">
                <div>
                    <div class="font-semibold mb-12">Admin Gudang</div>
                    <div class="border-t border-slate-900 pt-1">( {{ deliveryOrder.creator?.full_name || '................' }} )</div>
                </div>
                <div>
                    <div class="font-semibold mb-12">Pengemudi / Supir</div>
                    <div class="border-t border-slate-900 pt-1">( {{ deliveryOrder.driver?.full_name || '................' }} )</div>
                </div>
                <div>
                    <div class="font-semibold mb-12">Penerima Proyek</div>
                    <div class="border-t border-slate-900 pt-1">( {{ deliveryOrder.recipient_name || '................' }} )</div>
                </div>
            </div>
        </div>
    </div>
</template>
