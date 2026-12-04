<script setup>
import { ref, watch } from 'vue';

const props = defineProps({
    show: Boolean,
    reasonType: String,
    message: String,
    processing: Boolean,
});

const emit = defineEmits(['close', 'approve']);
const pin = ref('');

watch(
    () => props.show,
    (isOpen) => {
        if (isOpen) {
            pin.value = '';
        }
    }
);

function submitPin() {
    if (!pin.value) return;
    emit('approve', pin.value);
}
</script>

<template>
    <div v-if="show" class="fixed inset-0 z-50 bg-slate-950/75 backdrop-blur-xs flex items-center justify-center p-4">
        <div class="bg-white rounded-2xl shadow-2xl border border-rose-200 w-full max-w-md overflow-hidden">
            <div class="px-5 py-3.5 bg-rose-700 text-white flex items-center justify-between">
                <h3 class="font-bold text-sm">
                    Otorisasi PIN Owner Diperlukan
                </h3>
                <button type="button" @click="emit('close')" class="text-xs px-2 py-0.5 rounded bg-rose-800 cursor-pointer">✕</button>
            </div>

            <form @submit.prevent="submitPin" class="p-5 space-y-4">
                <div class="rounded-lg bg-rose-50 border border-rose-200 p-3 text-xs text-rose-900 leading-relaxed">
                    {{ message || 'Transaksi ini membutuhkan persetujuan PIN khusus Owner.' }}
                </div>

                <div>
                    <label class="block text-xs font-semibold text-slate-700 mb-1">
                        Masukkan PIN Owner
                    </label>
                    <input
                        v-model="pin"
                        type="password"
                        inputmode="numeric"
                        maxlength="12"
                        autofocus
                        required
                        placeholder="••••••"
                        class="w-full rounded-lg border border-slate-300 px-3.5 py-2.5 text-center tracking-[0.4em] font-mono text-lg font-bold focus:outline-none focus:border-rose-600"
                    />
                </div>

                <div class="flex items-center justify-end gap-2 pt-1">
                    <button
                        type="button"
                        @click="emit('close')"
                        class="px-4 py-2 rounded-lg border border-slate-300 text-xs font-semibold cursor-pointer"
                    >
                        Batal
                    </button>
                    <button
                        type="submit"
                        :disabled="processing || !pin"
                        class="px-4 py-2 rounded-lg bg-rose-700 hover:bg-rose-600 disabled:opacity-50 text-white text-xs font-bold cursor-pointer"
                    >
                        {{ processing ? 'Memverifikasi...' : 'Setujui dengan PIN Owner' }}
                    </button>
                </div>
            </form>
        </div>
    </div>
</template>
