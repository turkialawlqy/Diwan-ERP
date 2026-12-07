<script setup>
import { useI18n } from 'vue-i18n';
import { Head, Link, router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';

defineProps({ rows: Array, late: Array, scheduledAt: String });
const { t } = useI18n();
const schedule = () => confirm(t('mfg_manufacturing_capacity_index.schedule_confirm')) && router.post(route('manufacturing.capacity.schedule'), {}, { preserveScroll: true });
const color = (pct) => (pct > 100 ? 'bg-rose-500' : pct > 80 ? 'bg-amber-500' : pct > 0 ? 'bg-emerald-500' : 'bg-slate-200');
const num = (v) => Number(v || 0).toLocaleString('en-US', { maximumFractionDigits: 0 });
</script>

<template>
    <AppLayout>
        <Head :title="$t('mfg_manufacturing_capacity_index.production_capacity')" />
        <PageHeader :title="$t('mfg_manufacturing_capacity_index.production_capacity')" :subtitle="$t('mfg_manufacturing_capacity_index.each_work_center_s_load_against')" :crumbs="[{ label: $t('mfg_manufacturing_capacity_index.manufacturing') }, { label: $t('mfg_manufacturing_capacity_index.capacity') }]">
            <template #actions>
                <span v-if="scheduledAt" class="text-3xs text-slate-400 self-center">{{ $t('mfg_manufacturing_capacity_index.last_scheduled_n', { n0: scheduledAt.slice(0, 16) }) }}</span>
                <button v-if="$can('manufacturing.mrp.manage')" type="button" @click="schedule" class="px-4 py-2.5 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white text-xs font-bold">{{ $t('mfg_manufacturing_capacity_index.schedule_within_capacity') }}</button>
            </template>
        </PageHeader>
        <p v-if="!rows.length" class="bg-white border border-slate-200/80 rounded-2xl p-10 text-center text-slate-400 text-sm">{{ $t('mfg_manufacturing_capacity_index.no_work_centers') }}</p>
        <div v-else class="bg-white border border-slate-200/80 rounded-2xl overflow-x-auto">
            <table class="w-full text-xs">
                <thead class="bg-slate-50 text-slate-500"><tr><th class="text-start px-4 py-3">{{ $t('mfg_manufacturing_capacity_index.work_center') }}</th><th class="text-start px-4 py-3">{{ $t('mfg_manufacturing_capacity_index.weekly_capacity_min') }}</th><th v-for="w in rows[0].weeks" :key="w.start" class="px-3 py-3 font-mono">{{ w.start.slice(5) }}</th></tr></thead>
                <tbody class="divide-y divide-slate-100">
                    <tr v-for="r in rows" :key="r.id">
                        <td class="px-4 py-3 font-bold text-slate-800">{{ r.name }}<span class="block text-3xs font-mono text-slate-400">{{ r.code }}</span></td><td class="px-4 py-3 font-mono">{{ num(r.weekly_capacity) }}</td>
                        <td v-for="w in r.weeks" :key="w.start" class="px-3 py-3 min-w-24">
                            <div class="h-2 bg-slate-100 rounded-full overflow-hidden"><div :class="color(w.pct)" class="h-full" :style="{ width: Math.min(100, w.pct) + '%' }"></div></div>
                            <p class="text-3xs mt-1 font-mono text-center" :class="w.pct > 100 ? 'text-rose-600 font-bold' : 'text-slate-500'">{{ w.pct }}% · {{ num(w.load) }}</p>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <div v-if="late?.length" class="bg-white border border-slate-200/80 rounded-2xl overflow-x-auto mt-6">
            <h2 class="font-black text-slate-800 text-sm px-4 pt-4">{{ $t('mfg_manufacturing_capacity_index.orders_finishing_late') }}</h2><p class="text-3xs text-slate-500 px-4 pb-3">{{ $t('mfg_manufacturing_capacity_index.orders_finishing_late_hint') }}</p>
            <table class="w-full text-xs">
                <thead class="bg-slate-50 text-slate-500"><tr><th class="text-start px-4 py-3">{{ $t('mfg_manufacturing_capacity_index.order') }}</th><th class="text-start px-4 py-3">{{ $t('mfg_manufacturing_capacity_index.product') }}</th><th class="text-start px-4 py-3">{{ $t('mfg_manufacturing_capacity_index.due') }}</th><th class="text-start px-4 py-3">{{ $t('mfg_manufacturing_capacity_index.scheduled_start') }}</th><th class="text-start px-4 py-3">{{ $t('mfg_manufacturing_capacity_index.scheduled_end') }}</th><th class="text-start px-4 py-3">{{ $t('mfg_manufacturing_capacity_index.days_late') }}</th></tr></thead>
                <tbody class="divide-y divide-slate-100"><tr v-for="o in late" :key="o.id"><td class="px-4 py-3"><Link :href="route('manufacturing.orders.show', o.id)" class="font-mono font-bold text-indigo-700">{{ o.number }}</Link></td><td class="px-4 py-3 font-bold">{{ o.product }}</td><td class="px-4 py-3 font-mono">{{ o.due }}</td><td class="px-4 py-3 font-mono">{{ o.start || '—' }}</td><td class="px-4 py-3 font-mono">{{ o.end }}</td><td class="px-4 py-3 font-mono font-black text-rose-600">{{ o.days_late }}</td></tr></tbody>
            </table>
        </div>
    </AppLayout>
</template>
