<script setup>
import { Head, useForm } from '@inertiajs/vue3';

const form = useForm({
    username: '',
    password: '',
});

const quickAccounts = [
    { label: 'Owner (PIN: 123456)', username: 'owner', role: 'OWNER — Semua Cabang' },
    { label: 'Kasir Pusat (80mm)', username: 'kasir1', role: 'KASIR — TOKO-01' },
    { label: 'Kasir Cibitung (58mm)', username: 'kasir2', role: 'KASIR — TOKO-02' },
    { label: 'Admin Gudang Pusat', username: 'gudang1', role: 'ADMIN_GUDANG — TOKO-01' },
];

const fillAccount = (username) => {
    form.username = username;
    form.password = 'password';
};

const submit = () => {
    form.post('/login', {
        onFinish: () => form.reset('password'),
    });
};
</script>

<template>
    <Head title="Login Sistem" />
    <div class="min-h-screen bg-slate-950 text-slate-100 flex items-center justify-center p-4">
        <div class="w-full max-w-md bg-slate-900 border border-slate-800 rounded-2xl shadow-2xl p-6 space-y-6">
            <div class="text-center space-y-1.5">
                <div class="w-12 h-12 rounded-xl bg-orange-600 text-white font-black text-xl flex items-center justify-center mx-auto shadow-lg">
                    SJ
                </div>
                <h1 class="text-xl font-bold tracking-tight">TB SUMBER JAYA</h1>
                <p class="text-xs text-slate-400">POS Multi-Cabang, Kasbon Proyek &amp; Gudang Material</p>
            </div>

            <form @submit.prevent="submit" class="space-y-4">
                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1">Username</label>
                    <input
                        v-model="form.username"
                        type="text"
                        autofocus
                        required
                        placeholder="Masukkan username (misal: kasir1 / owner)"
                        class="w-full rounded-xl bg-slate-950 border border-slate-700 px-3.5 py-2.5 text-sm text-white focus:outline-none focus:ring-2 focus:ring-orange-500"
                    />
                    <p v-if="form.errors.username" class="text-xs text-red-400 mt-1">{{ form.errors.username }}</p>
                </div>

                <div>
                    <label class="block text-xs font-semibold text-slate-300 mb-1">Password</label>
                    <input
                        v-model="form.password"
                        type="password"
                        required
                        placeholder="••••••••"
                        class="w-full rounded-xl bg-slate-950 border border-slate-700 px-3.5 py-2.5 text-sm text-white focus:outline-none focus:ring-2 focus:ring-orange-500"
                    />
                </div>

                <button
                    type="submit"
                    :disabled="form.processing"
                    class="w-full py-2.5 rounded-xl bg-orange-600 hover:bg-orange-500 disabled:opacity-50 font-bold text-sm text-white transition cursor-pointer"
                >
                    {{ form.processing ? 'Memproses...' : 'Masuk ke POS' }}
                </button>
            </form>

            <!-- Quick Fill Seeded Accounts -->
            <div class="pt-4 border-t border-slate-800 space-y-2">
                <div class="text-[11px] font-semibold text-slate-400 uppercase tracking-wider">
                    Akun Cepat (Password: <code class="text-orange-400">password</code>)
                </div>
                <div class="grid grid-cols-2 gap-2">
                    <button
                        v-for="acc in quickAccounts"
                        :key="acc.username"
                        type="button"
                        @click="fillAccount(acc.username)"
                        class="text-left p-2 rounded-lg bg-slate-950 hover:bg-slate-800 border border-slate-800 transition cursor-pointer"
                    >
                        <div class="text-xs font-semibold text-slate-200">{{ acc.label }}</div>
                        <div class="text-[10px] text-slate-400 font-mono">{{ acc.role }}</div>
                    </button>
                </div>
            </div>
        </div>
    </div>
</template>
