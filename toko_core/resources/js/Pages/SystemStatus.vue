<script setup>
import { Head } from '@inertiajs/vue3';

defineProps({
    branches: Array,
    stats: Object,
});
</script>

<template>
    <Head title="Phase 1 Ready" />
    <div class="min-h-screen bg-slate-950 text-slate-100 p-8">
        <div class="max-w-5xl mx-auto space-y-6">
            <header class="border-b border-slate-800 pb-5 flex items-center justify-between">
                <div>
                    <span class="inline-block px-2.5 py-1 text-xs font-semibold rounded bg-orange-500/20 text-orange-400 border border-orange-500/30 mb-2">
                        PHASE 1 FOUNDATION VERIFIED
                    </span>
                    <h1 class="text-2xl font-bold tracking-tight">TB Sumber Jaya — Multi-Branch POS &amp; Inventory</h1>
                    <p class="text-sm text-slate-400 mt-1">Laravel + Inertia Vue 3 + MySQL 8.4 (cPanel Separated Core Architecture)</p>
                </div>
            </header>

            <div class="grid grid-cols-2 md:grid-cols-4 gap-4">
                <div class="bg-slate-900 border border-slate-800 rounded-xl p-4">
                    <div class="text-xs text-slate-400">Cabang Aktif</div>
                    <div class="text-2xl font-bold mt-1">{{ stats.branches }}</div>
                </div>
                <div class="bg-slate-900 border border-slate-800 rounded-xl p-4">
                    <div class="text-xs text-slate-400">Master Produk</div>
                    <div class="text-2xl font-bold mt-1">{{ stats.products }}</div>
                </div>
                <div class="bg-slate-900 border border-slate-800 rounded-xl p-4">
                    <div class="text-xs text-slate-400">Potongan Layak Jual (Off-Cut)</div>
                    <div class="text-2xl font-bold mt-1 text-emerald-400">{{ stats.offcuts }}</div>
                </div>
                <div class="bg-slate-900 border border-slate-800 rounded-xl p-4">
                    <div class="text-xs text-slate-400">Pelanggan &amp; Kontraktor</div>
                    <div class="text-2xl font-bold mt-1">{{ stats.customers }}</div>
                </div>
            </div>

            <div class="grid md:grid-cols-2 gap-4">
                <div v-for="branch in branches" :key="branch.id" class="bg-slate-900 border border-slate-800 rounded-xl p-5">
                    <div class="flex items-center justify-between">
                        <span class="text-xs font-mono text-orange-400">{{ branch.code }}</span>
                        <span class="text-xs px-2 py-0.5 rounded bg-slate-800 text-slate-300">
                            Thermal {{ branch.thermal_paper_width }}mm
                        </span>
                    </div>
                    <h2 class="text-lg font-semibold mt-1">{{ branch.name }}</h2>
                    <p class="text-xs text-slate-400 mt-1">{{ branch.receipt_address }}</p>
                </div>
            </div>
        </div>
    </div>
</template>
