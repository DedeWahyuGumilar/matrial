<script setup>
import { computed, onMounted, onUnmounted } from 'vue';
import { Head } from '@inertiajs/vue3';

const props = defineProps({
    receipt: {
        type: Object,
        required: true,
    },
});

const paperMm = computed(() => (props.receipt.paper_width === 80 ? '80mm' : '58mm'));

let styleEl = null;

onMounted(() => {
    // Inject exact @page width rule for Chrome --kiosk-printing
    styleEl = document.createElement('style');
    styleEl.innerHTML = `@media print { @page { size: ${paperMm.value} auto; margin: 0mm; } body { margin: 0; padding: 0; background: #fff; } }`;
    document.head.appendChild(styleEl);

    setTimeout(() => {
        window.print();
    }, 250);
});

onUnmounted(() => {
    if (styleEl && styleEl.parentNode) {
        styleEl.parentNode.removeChild(styleEl);
    }
});

function printAgain() {
    window.print();
}
</script>

<template>
    <Head :title="`Cetak ${receipt.invoice_number}`" />

    <div class="min-h-screen bg-slate-100 print:bg-white flex flex-col items-center py-6 print:py-0">
        <!-- Non-printed Toolbar -->
        <div class="print:hidden mb-4 flex items-center gap-2 bg-white px-4 py-2.5 rounded-xl shadow border border-slate-200">
            <span class="text-xs font-semibold text-slate-700">
                Mode Kiosk {{ receipt.paper_width }}mm ({{ receipt.char_width }} char/baris)
            </span>
            <button
                type="button"
                @click="printAgain"
                class="px-3 py-1.5 rounded-lg bg-slate-900 text-white text-xs font-semibold cursor-pointer"
            >
                Print Browser
            </button>
            <a
                :href="receipt.rawbt_url"
                class="px-3 py-1.5 rounded-lg bg-emerald-600 text-white text-xs font-semibold"
            >
                Kirim ke RawBT
            </a>
        </div>

        <!-- Thermal Paper Output -->
        <div
            :style="{ width: paperMm }"
            class="bg-white text-black font-mono text-[11px] leading-[1.35] p-1.5 print:p-0 print:shadow-none shadow"
        >
            <pre class="m-0 font-mono whitespace-pre">{{ receipt.plain_text }}</pre>
        </div>
    </div>
</template>
