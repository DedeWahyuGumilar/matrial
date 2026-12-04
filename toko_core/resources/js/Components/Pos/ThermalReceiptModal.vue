<script setup>
import { ref, watch } from 'vue';

const props = defineProps({
    show: Boolean,
    invoiceId: Number,
    defaultWidth: {
        type: Number,
        default: 58,
    },
});

const emit = defineEmits(['close']);

const loading = ref(false);
const receipt = ref(null);
const selectedWidth = ref(props.defaultWidth);

function getCsrfToken() {
    return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
}

async function fetchPreview() {
    if (!props.invoiceId) return;
    loading.value = true;
    try {
        const params = new URLSearchParams({
            width: String(selectedWidth.value),
        });
        const response = await fetch(`/pos/invoices/${props.invoiceId}/receipt?${params.toString()}`, {
            headers: { Accept: 'application/json' },
        });
        if (response.ok) {
            receipt.value = await response.json();
        }
    } finally {
        loading.value = false;
    }
}

async function recordPrintAndFetch() {
    if (!props.invoiceId) return null;
    loading.value = true;
    try {
        const params = new URLSearchParams({
            width: String(selectedWidth.value),
        });
        const response = await fetch(`/pos/invoices/${props.invoiceId}/receipt/rawbt?${params.toString()}`, {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'X-CSRF-TOKEN': getCsrfToken(),
            },
        });
        if (response.ok) {
            receipt.value = await response.json();
            return receipt.value;
        }
        return null;
    } finally {
        loading.value = false;
    }
}

watch(
    () => [props.show, props.invoiceId],
    ([isOpen, id]) => {
        if (isOpen && id) {
            selectedWidth.value = props.defaultWidth;
            fetchPreview();
        }
    },
    { immediate: true }
);

function switchPaperWidth(width) {
    selectedWidth.value = width;
    fetchPreview();
}

function openBrowserKioskPrint() {
    if (!props.invoiceId) return;
    const url = `/pos/invoices/${props.invoiceId}/print?width=${selectedWidth.value}`;
    window.open(url, '_blank', 'width=420,height=720');
    setTimeout(() => fetchPreview(), 700);
}

async function triggerRawBtPrint() {
    const printed = await recordPrintAndFetch();
    if (printed?.rawbt_url) {
        window.location.href = printed.rawbt_url;
    }
}
</script>

<template>
    <div v-if="show" class="fixed inset-0 z-50 bg-slate-950/70 backdrop-blur-xs flex items-center justify-center p-4">
        <div class="bg-white rounded-2xl shadow-2xl border border-slate-200 w-full max-w-xl max-h-[92vh] flex flex-col overflow-hidden">
            <!-- Header -->
            <div class="px-5 py-3.5 bg-slate-900 text-white flex items-center justify-between">
                <div>
                    <h3 class="font-bold text-sm">Struk Thermal POS ({{ selectedWidth }}mm)</h3>
                    <p v-if="receipt" class="text-[11px] text-slate-400">
                        {{ receipt.invoice_number }} · Antrean #{{ String(receipt.daily_queue_no).padStart(3, '0') }} ·
                        Cetakan ke-{{ receipt.print_count }}
                        <span v-if="receipt.is_copy" class="text-amber-400 font-bold">(COPY)</span>
                    </p>
                </div>

                <div class="flex items-center gap-1.5">
                    <button
                        type="button"
                        @click="switchPaperWidth(58)"
                        :class="[
                            'px-2.5 py-1 rounded text-xs font-semibold cursor-pointer',
                            selectedWidth === 58 ? 'bg-orange-600 text-white' : 'bg-slate-800 text-slate-300',
                        ]"
                    >
                        58mm (32 char)
                    </button>
                    <button
                        type="button"
                        @click="switchPaperWidth(80)"
                        :class="[
                            'px-2.5 py-1 rounded text-xs font-semibold cursor-pointer',
                            selectedWidth === 80 ? 'bg-orange-600 text-white' : 'bg-slate-800 text-slate-300',
                        ]"
                    >
                        80mm (48 char)
                    </button>
                    <button
                        type="button"
                        @click="emit('close')"
                        class="ml-2 px-2 py-1 rounded bg-slate-800 hover:bg-slate-700 text-xs cursor-pointer"
                    >
                        ✕
                    </button>
                </div>
            </div>

            <!-- Receipt Paper Preview -->
            <div class="flex-1 overflow-y-auto bg-slate-100 p-5 flex justify-center">
                <div v-if="loading" class="text-xs text-slate-500 py-12">Memuat format struk thermal...</div>
                <div
                    v-else-if="receipt"
                    :class="[
                        'bg-white shadow-md border border-slate-300 p-4 text-slate-950 font-mono text-[12px] leading-snug select-all',
                        selectedWidth === 80 ? 'w-[380px]' : 'w-[275px]',
                    ]"
                >
                    <pre class="whitespace-pre overflow-x-auto m-0 font-mono">{{ receipt.plain_text }}</pre>
                </div>
            </div>

            <!-- Print Actions -->
            <div class="px-5 py-3.5 bg-white border-t border-slate-200 flex flex-wrap items-center justify-between gap-2">
                <button
                    type="button"
                    @click="recordPrintAndFetch()"
                    class="px-3 py-2 rounded-lg border border-amber-300 bg-amber-50 hover:bg-amber-100 text-amber-900 text-xs font-semibold cursor-pointer"
                >
                    Catat Cetak / Cetak Ulang (+COPY)
                </button>

                <div class="flex items-center gap-2">
                    <button
                        type="button"
                        @click="triggerRawBtPrint()"
                        class="px-3.5 py-2 rounded-lg bg-emerald-600 hover:bg-emerald-500 text-white text-xs font-semibold cursor-pointer"
                    >
                        RawBT Android (ESC/POS)
                    </button>
                    <button
                        type="button"
                        @click="openBrowserKioskPrint()"
                        class="px-4 py-2 rounded-lg bg-slate-900 hover:bg-slate-800 text-white text-xs font-semibold cursor-pointer"
                    >
                        Cetak Browser (@page)
                    </button>
                </div>
            </div>
        </div>
    </div>
</template>
