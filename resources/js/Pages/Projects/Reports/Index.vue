<script setup>
import { computed, reactive } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import DatePicker from '@/Components/UI/DatePicker.vue';
import ExportButtons from '@/Components/UI/ExportButtons.vue';
import { money, date, qty } from '@/utils/format';

const props = defineProps({ type: String, types: Object, columns: Object, filters: Object, report: Object, projects: { type: Array, default: () => [] }, statuses: Object });
const f = reactive({ ...props.filters });
const params = computed(() => Object.fromEntries(Object.entries(f).filter(([, v]) => v !== '' && v !== null && v !== undefined)));
const go = (type = props.type) => router.get(route('projects.reports.index'), { type, ...params.value }, { preserveState: false });

const cell = (kind, value) => {
    if (value === null || value === undefined || value === '') return '—';
    if (kind === 'money') return money(value);
    if (kind === 'percent') return `${value}%`;
    if (kind === 'date') return date(value);
    if (kind === 'number') return qty(value);
    return value;
};
// Figures that call for attention are red: a loss, a ratio under one, late stages, cash to be found.
const tone = (key, row) => {
    const v = Number(row[key]);
    if (['profit', 'expected_profit', 'margin', 'position', 'final'].includes(key)) return v < 0 ? 'text-rose-600 font-bold' : '';
    if (['spi', 'cpi'].includes(key)) return row[key] !== null && v < 1 ? 'text-rose-600 font-bold' : '';
    if (['delayed', 'peak_need', 'outstanding'].includes(key)) return v > 0 ? 'text-rose-600 font-bold' : '';
    if (key === 'actual' && props.type === 'progress') return v < Number(row.planned) ? 'text-rose-600 font-bold' : 'text-emerald-700 font-bold';
    return '';
};
const first = computed(() => Object.keys(props.columns)[0]);
</script>

<template>
    <AppLayout>
        <Head :title="$t('projreports.title')" />
        <PageHeader :title="$t('projreports.title')" :subtitle="types[type].hint" :crumbs="[{ label: $t('nav.projects'), href: route('projects.index') }, { label: $t('projreports.title') }]">
            <template #actions>
                <ExportButtons :report="`projects-${type}`" :params="params" permission="projects.reports.export" :printable="true" />
            </template>
        </PageHeader>

        <div class="flex flex-wrap gap-1 border-b border-slate-200 mb-4 text-xs" role="tablist">
            <button v-for="(item, key) in types" :key="key" role="tab" :aria-selected="type === key" @click="go(key)" :data-report-tab="key" :class="['px-4 py-2 font-bold border-b-2 -mb-px', type === key ? 'border-indigo-600 text-indigo-700' : 'border-transparent text-slate-500']">{{ item.title }}</button>
        </div>

        <form @submit.prevent="go()" class="flex flex-wrap items-end gap-3 mb-4 text-xs">
            <template v-if="types[type].period">
                <label class="font-bold text-slate-600">{{ $t('projreports.from') }} <DatePicker v-model="f.from" class="block rounded-xl border-slate-200 text-xs" /></label>
                <label class="font-bold text-slate-600">{{ $t('projreports.to') }} <DatePicker v-model="f.to" class="block rounded-xl border-slate-200 text-xs" /></label>
            </template>
            <label class="font-bold text-slate-600">{{ $t('projreports.project') }}
                <select v-model="f.project_id" class="block rounded-xl border-slate-200 text-xs min-w-48" data-filter-project><option :value="null">{{ $t('projreports.all_projects') }}</option><option v-for="p in projects" :key="p.id" :value="p.id">{{ p.code }} — {{ p.name }}</option></select>
            </label>
            <label class="font-bold text-slate-600">{{ $t('projreports.status') }}
                <select v-model="f.status" class="block rounded-xl border-slate-200 text-xs" data-filter-status><option :value="null">{{ $t('projreports.all_statuses') }}</option><option v-for="(label, key) in statuses" :key="key" :value="key">{{ label }}</option></select>
            </label>
            <button class="px-4 py-2 rounded-xl bg-indigo-600 text-white font-bold">{{ $t('projreports.show') }}</button>
        </form>

        <p v-if="report.note" class="mb-3 rounded-xl bg-amber-50 border border-amber-200 text-amber-800 text-xs px-3 py-2">{{ report.note }}</p>

        <div class="bg-white border border-slate-200 rounded-2xl overflow-x-auto text-xs" data-report-table>
            <table class="w-full">
                <thead class="bg-slate-50 text-slate-500"><tr><th v-for="(c, k) in columns" :key="k" :class="['px-3 py-2 whitespace-nowrap', c.kind === 'text' || c.kind === 'date' ? 'text-start' : 'text-end']">{{ c.label }}</th></tr></thead>
                <tbody>
                    <tr v-for="(row, n) in report.rows" :key="n" class="border-t border-slate-100" data-report-row>
                        <td v-for="(c, k) in columns" :key="k" :class="['px-3 py-2', k === 'description' || k === 'title' || k === 'name' ? '' : 'whitespace-nowrap', c.kind === 'text' || c.kind === 'date' ? '' : 'text-end font-mono', tone(k, row)]">
                            <Link v-if="k === first && row.id" :href="route('projects.show', row.id)" class="font-bold hover:text-indigo-700">{{ cell(c.kind, row[k]) }}</Link>
                            <template v-else>{{ cell(c.kind, row[k]) }}</template>
                        </td>
                    </tr>
                    <tr v-if="!report.rows.length"><td :colspan="Object.keys(columns).length" class="px-3 py-10 text-center text-slate-400">{{ $t('projreports.empty') }}</td></tr>
                </tbody>
                <tfoot v-if="report.rows.length && report.totals" class="bg-slate-50 font-bold">
                    <tr><td v-for="(c, k) in columns" :key="k" :class="['px-3 py-2 whitespace-nowrap', c.kind === 'text' || c.kind === 'date' ? '' : 'text-end font-mono']">{{ k in report.totals ? cell(c.kind, report.totals[k]) : (k === first ? $t('projreports.total') : '') }}</td></tr>
                </tfoot>
            </table>
        </div>
    </AppLayout>
</template>
