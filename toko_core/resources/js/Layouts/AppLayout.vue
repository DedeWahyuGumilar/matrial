<script setup>
import { computed } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';

const page = usePage();
const auth = computed(() => page.props.auth || {});
const user = computed(() => auth.value.user);
const activeBranch = computed(() => auth.value.active_branch);
const availableBranches = computed(() => auth.value.available_branches || []);
const flash = computed(() => page.props.flash || {});
const currentUrl = computed(() => page.url || '');

const navItems = computed(() => {
    const role = user.value?.role;
    if (!role) return [];

    const all = [
        { label: 'Dashboard Owner', href: '/owner/dashboard', roles: ['OWNER'] },
        { label: 'Kasir POS', href: '/pos', roles: ['OWNER', 'KASIR'] },
        { label: 'Shift Laci', href: '/shifts', roles: ['OWNER', 'KASIR'] },
        { label: 'Kasbon & Retur', href: '/receivables', roles: ['OWNER', 'KASIR'] },
        { label: 'Surat Jalan', href: '/deliveries', roles: ['OWNER', 'KASIR', 'ADMIN_GUDANG', 'SUPIR'] },
        { label: 'Gudang & Off-Cut', href: '/warehouse', roles: ['OWNER', 'ADMIN_GUDANG'] },
        { label: 'Penerimaan Supplier', href: '/purchases', roles: ['OWNER', 'ADMIN_GUDANG'] },
    ];

    return all.filter((item) => item.roles.includes(role));
});

function isActive(href) {
    return currentUrl.value === href || currentUrl.value.startsWith(href + '?') || currentUrl.value.startsWith(href + '/');
}

function handleBranchSwitch(event) {
    router.post('/branch/switch', {
        branch_id: event.target.value,
    }, {
        preserveScroll: true,
    });
}

function logout() {
    router.post('/logout');
}
</script>

<template>
    <div class="min-h-screen bg-slate-100 text-slate-900 flex flex-col">
        <!-- Top Bar -->
        <header class="bg-slate-900 text-white border-b border-slate-800 px-4 py-2.5 sticky top-0 z-30">
            <div class="max-w-[1600px] mx-auto flex flex-wrap items-center justify-between gap-3">
                <div class="flex items-center gap-3 flex-wrap">
                    <Link href="/" class="flex items-center gap-2.5">
                        <span class="w-8 h-8 rounded-lg bg-orange-600 flex items-center justify-center font-black text-sm">TB</span>
                        <div>
                            <div class="font-bold text-sm leading-tight">TB Sumber Jaya</div>
                            <div class="text-[11px] text-slate-400 leading-tight">
                                {{ activeBranch ? `${activeBranch.code} · Thermal ${activeBranch.thermal_paper_width}mm` : 'Konsolidasi Semua Cabang' }}
                            </div>
                        </div>
                    </Link>

                    <nav class="flex flex-wrap items-center gap-1 ml-1 md:ml-3">
                        <Link
                            v-for="nav in navItems"
                            :key="nav.href"
                            :href="nav.href"
                            :class="[
                                'px-2.5 py-1.5 rounded-md text-xs font-semibold transition',
                                isActive(nav.href)
                                    ? 'bg-orange-600 text-white'
                                    : 'text-slate-300 hover:bg-slate-800 hover:text-white',
                            ]"
                        >
                            {{ nav.label }}
                        </Link>
                    </nav>
                </div>

                <div class="flex items-center gap-3">
                    <!-- Branch Switcher for Owner / Multi-Branch Users -->
                    <div v-if="availableBranches.length > 1 || user?.is_owner" class="flex items-center gap-1.5">
                        <span class="text-xs text-slate-400 hidden sm:inline">Cabang:</span>
                        <select
                            :value="auth.active_branch_id"
                            @change="handleBranchSwitch"
                            class="bg-slate-800 border border-slate-700 text-xs text-white rounded-md px-2.5 py-1.5 focus:outline-none focus:border-orange-500"
                        >
                            <option v-if="user?.is_owner" value="ALL">
                                🌐 Semua Cabang (Konsolidasi)
                            </option>
                            <option v-for="b in availableBranches" :key="b.id" :value="b.id">
                                {{ b.code }} — {{ b.name }} ({{ b.thermal_paper_width }}mm)
                            </option>
                        </select>
                    </div>

                    <div v-if="user" class="flex items-center gap-2.5 pl-2 border-l border-slate-800">
                        <div class="text-right hidden sm:block">
                            <div class="text-xs font-semibold leading-tight">{{ user.full_name }}</div>
                            <div class="text-[10px] font-mono text-orange-400">{{ user.role }}</div>
                        </div>
                        <button
                            type="button"
                            @click="logout"
                            class="px-2.5 py-1.5 rounded-md bg-slate-800 hover:bg-rose-600 text-xs font-medium transition cursor-pointer"
                        >
                            Keluar
                        </button>
                    </div>
                </div>
            </div>
        </header>

        <!-- Flash Banners -->
        <div v-if="flash.success || flash.error || flash.warning" class="max-w-[1600px] w-full mx-auto px-4 pt-3">
            <div
                v-if="flash.success"
                class="rounded-lg bg-emerald-50 border border-emerald-300 text-emerald-900 px-4 py-2.5 text-xs font-medium"
            >
                {{ flash.success }}
            </div>
            <div
                v-if="flash.error"
                class="rounded-lg bg-rose-50 border border-rose-300 text-rose-900 px-4 py-2.5 text-xs font-medium mt-1"
            >
                {{ flash.error }}
            </div>
            <div
                v-if="flash.warning"
                class="rounded-lg bg-amber-50 border border-amber-300 text-amber-900 px-4 py-2.5 text-xs font-medium mt-1"
            >
                {{ flash.warning }}
            </div>
        </div>

        <!-- Main Content -->
        <main class="flex-1 max-w-[1600px] w-full mx-auto p-3 md:p-4">
            <slot />
        </main>
    </div>
</template>
