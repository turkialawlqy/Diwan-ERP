<script setup>
import { ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import TraceNode from '@/Components/Mfg/TraceNode.vue';

const props = defineProps({ filters: Object, matches: Array, trace: Object });
const q = ref(props.filters?.q || '');
const go = () => router.get(route('manufacturing.trace.index'), { q: q.value || undefined }, { preserveState: true, replace: true });
const num = (v) => Number(v || 0).toLocaleString('en-US', { maximumFractionDigits: 4 });
const card = 'bg-white border border-slate-200/80 rounded-2xl p-5';
</script>

<template>
    <AppLayout>
        <Head :title="$t('mfg_manufacturing_trace_index.traceability')" />
        <PageHeader :title="$t('mfg_manufacturing_trace_index.traceability')" :subtitle="$t('mfg_manufacturing_trace_index.subtitle')" :crumbs="[{ label: $t('mfg_manufacturing_trace_index.manufacturing') }, { label: $t('mfg_manufacturing_trace_index.traceability') }]" />

        <div :class="[card, 'mb-6 flex flex-wrap items-center gap-3']">
            <input v-model="q" @keyup.enter="go()" :placeholder="$t('mfg_manufacturing_trace_index.batch_or_serial_number')" class="text-xs rounded-xl border-slate-200 w-72" />
            <button type="button" @click="go()" class="px-5 py-2.5 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white text-xs font-bold">{{ $t('mfg_manufacturing_trace_index.trace') }}</button>
        </div>

        <div v-if="matches.length > 1" :class="[card, 'mb-6']">
            <h2 class="font-black text-slate-800 text-sm mb-3">{{ $t('mfg_manufacturing_trace_index.matching_lots') }}</h2>
            <div class="overflow-x-auto"><table class="w-full text-xs"><tbody>
                <tr v-for="m in matches" :key="m.key" class="border-t border-slate-100">
                    <td class="p-2"><Link :href="route('manufacturing.trace.index', { q: filters.q, kind: m.kind, id: m.id })" class="font-mono font-bold text-indigo-700">{{ m.number }}</Link></td>
                    <td class="p-2">{{ m.kind === 'serial' ? $t('mfg_manufacturing_trace_index.serial') : $t('mfg_manufacturing_trace_index.batch') }}</td>
                    <td class="p-2 font-bold">{{ m.product }}</td><td class="p-2 font-mono text-slate-500">{{ m.sku }}</td>
                </tr>
            </tbody></table></div>
        </div>
        <p v-else-if="filters.q && !matches.length && !trace" :class="[card, 'text-center text-slate-400 text-sm']">{{ $t('mfg_manufacturing_trace_index.nothing_found') }}</p>

        <template v-if="trace">
            <div :class="[card, 'mb-6 flex flex-wrap items-center gap-x-8 gap-y-2 text-xs']">
                <div><p class="text-3xs font-bold text-slate-400">{{ trace.lot.kind === 'serial' ? $t('mfg_manufacturing_trace_index.serial') : $t('mfg_manufacturing_trace_index.batch') }}</p><p class="font-mono font-black text-lg text-slate-800">{{ trace.lot.number }}</p></div>
                <div><p class="text-3xs font-bold text-slate-400">{{ $t('mfg_manufacturing_trace_index.item') }}</p><p class="font-bold">{{ trace.lot.product }} <span class="font-mono text-slate-400">{{ trace.lot.sku }}</span></p></div>
                <div v-if="trace.lot.kind === 'batch'"><p class="text-3xs font-bold text-slate-400">{{ $t('mfg_manufacturing_trace_index.on_hand') }}</p><p class="font-mono font-bold">{{ num(trace.lot.on_hand) }}</p></div>
                <div v-if="trace.lot.expiry_date"><p class="text-3xs font-bold text-slate-400">{{ $t('mfg_manufacturing_trace_index.expiry') }}</p><p class="font-mono font-bold">{{ trace.lot.expiry_date }}</p></div>
            </div>
            <div class="grid lg:grid-cols-2 gap-6">
                <div :class="card">
                    <h2 class="font-black text-slate-800 text-sm">{{ $t('mfg_manufacturing_trace_index.where_it_came_from') }}</h2><p class="text-3xs text-slate-500 mb-3">{{ $t('mfg_manufacturing_trace_index.where_it_came_from_hint') }}</p>
                    <p v-if="!trace.origin.length" class="text-xs text-slate-400">{{ $t('mfg_manufacturing_trace_index.no_receipts_recorded') }}</p>
                    <TraceNode v-for="(n, i) in trace.origin" :key="i" :node="n" class="mb-2" />
                </div>
                <div :class="card">
                    <h2 class="font-black text-slate-800 text-sm">{{ $t('mfg_manufacturing_trace_index.where_it_went') }}</h2><p class="text-3xs text-slate-500 mb-3">{{ $t('mfg_manufacturing_trace_index.where_it_went_hint') }}</p>
                    <p v-if="!trace.usage.length" class="text-xs text-slate-400">{{ $t('mfg_manufacturing_trace_index.not_used_yet') }}</p>
                    <TraceNode v-for="(n, i) in trace.usage" :key="i" :node="n" class="mb-2" />
                </div>
            </div>
        </template>
    </AppLayout>
</template>
