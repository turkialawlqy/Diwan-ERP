<script setup>
import { ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import Pagination from '@/Components/UI/Pagination.vue';

const props = defineProps({ run: Object, columns: Array, items: Object, filters: Object, hasGrid: Boolean });
const search = ref(props.filters?.search || '');
const go = (only = props.filters?.only) => router.get(route('manufacturing.mrp.projection', props.run.id), { search: search.value || undefined, only: only || undefined }, { preserveState: true, replace: true });
const num = (v) => (Number(v || 0) === 0 ? '' : Number(v).toLocaleString('en-US', { maximumFractionDigits: 2 }));
const flat = (v) => Number(v || 0).toLocaleString('en-US', { maximumFractionDigits: 2 });
const day = (v) => String(v || '').slice(0, 10);
// The balance a period ends with: its own, or the one carried from the period before when nothing moved in it.
const balances = (item) => {
    let last = item.opening;
    return props.columns.map((c) => (last = item.periods[c] ? item.periods[c].balance : last));
};
const tone = (item, v) => (v < 0 ? 'text-rose-600 bg-rose-50' : item.reorder_level > 0 && v < item.reorder_level ? 'text-amber-700 bg-amber-50' : 'text-slate-800');
const rows = [['demand', 'demand', 'text-slate-700'], ['receipts', 'receipts', 'text-sky-700'], ['planned', 'planned_row', 'text-indigo-700 font-bold'], ['release', 'release', 'text-slate-500']];
const tabs = [['', 'all'], ['short', 'short'], ['planned', 'planned']];
</script>

<template>
    <AppLayout>
        <Head :title="$t('mfg_manufacturing_mrp_projection.title')" />
        <PageHeader :title="$t('mfg_manufacturing_mrp_projection.title')" :subtitle="$t('mfg_manufacturing_mrp_projection.subtitle_n', { n0: day(run.run_date), n1: run.horizon_days })" :crumbs="[{ label: $t('mfg_manufacturing_mrp_projection.manufacturing') }, { label: $t('mfg_manufacturing_mrp_projection.requirements_planning'), href: route('manufacturing.mrp.index', { run: run.id }) }, { label: $t('mfg_manufacturing_mrp_projection.title') }]">
            <template #actions><Link :href="route('manufacturing.mrp.index', { run: run.id })" class="px-4 py-2.5 rounded-xl border border-slate-200 text-slate-700 text-xs font-bold">{{ $t('mfg_manufacturing_mrp_projection.back') }}</Link></template>
        </PageHeader>

        <p v-if="!hasGrid" class="bg-amber-50 text-amber-800 text-xs rounded-2xl p-4">{{ $t('mfg_manufacturing_mrp_projection.no_grid') }}</p>
        <template v-else>
            <div class="flex flex-wrap items-center gap-2 mb-4">
                <button v-for="[k, l] in tabs" :key="k" type="button" @click="go(k)" :class="(filters?.only || '') === k ? 'bg-indigo-600 text-white' : 'bg-white text-slate-600 border border-slate-200'" class="px-3 py-1.5 rounded-full text-xs font-bold">{{ $t('mfg_manufacturing_mrp_projection.' + l) }}</button>
                <input v-model="search" @keyup.enter="go()" :placeholder="$t('mfg_manufacturing_mrp_projection.search')" class="ms-auto text-xs rounded-xl border-slate-200 w-64" />
            </div>
            <p class="text-3xs text-slate-500 mb-3">{{ $t('mfg_manufacturing_mrp_projection.legend') }}</p>

            <div v-for="item in items.data" :key="item.id" class="bg-white border border-slate-200/80 rounded-2xl overflow-x-auto mb-4">
                <div class="flex flex-wrap items-center gap-x-4 gap-y-1 px-4 pt-3 pb-2 text-xs">
                    <span class="font-black text-slate-800">{{ item.name }}</span><span class="font-mono text-slate-400">{{ item.sku }}</span>
                    <span class="text-slate-500">{{ $t('mfg_manufacturing_mrp_projection.opening_n', { n0: flat(item.opening) }) }}</span>
                    <span v-if="item.reorder_level > 0" class="text-slate-500">{{ $t('mfg_manufacturing_mrp_projection.reorder_n', { n0: flat(item.reorder_level) }) }}</span>
                    <span v-if="item.lead_time_days > 0" class="text-slate-500">{{ $t('mfg_manufacturing_mrp_projection.lead_n', { n0: item.lead_time_days }) }}</span>
                </div>
                <table class="w-full text-xs">
                    <thead class="bg-slate-50 text-slate-500"><tr><th class="text-start px-4 py-2 w-40">{{ run.bucket === 'day' ? $t('mfg_manufacturing_mrp_projection.period_day') : $t('mfg_manufacturing_mrp_projection.period_week') }}</th><th v-for="c in columns" :key="c" class="px-3 py-2 font-mono text-center whitespace-nowrap">{{ c.slice(5) }}</th></tr></thead>
                    <tbody class="divide-y divide-slate-100">
                        <tr v-for="[key, label, cls] in rows" :key="key"><td class="px-4 py-1.5 text-slate-500">{{ $t('mfg_manufacturing_mrp_projection.' + label) }}</td><td v-for="c in columns" :key="c" class="px-3 py-1.5 font-mono text-center" :class="cls">{{ num(item.periods[c]?.[key]) }}</td></tr>
                        <tr class="bg-slate-50/60"><td class="px-4 py-1.5 font-bold text-slate-700">{{ $t('mfg_manufacturing_mrp_projection.balance') }}</td><td v-for="(v, k) in balances(item)" :key="k" class="px-3 py-1.5 font-mono font-black text-center" :class="tone(item, v)">{{ flat(v) }}</td></tr>
                    </tbody>
                </table>
            </div>
            <p v-if="!items.data.length" class="bg-white border border-slate-200/80 rounded-2xl p-10 text-center text-xs text-slate-400">{{ $t('mfg_manufacturing_mrp_projection.none') }}</p>
            <Pagination :paginator="items" class="mt-4" />
        </template>
    </AppLayout>
</template>
