<script setup>
import { computed } from 'vue';
import { usePage } from '@inertiajs/vue3';

/** «Excel» and «PDF» download buttons of a report, carrying the page's current filters. */
const props = defineProps({ report: { type: String, required: true }, params: { type: Object, default: () => ({}) }, permission: { type: String, default: null }, printable: { type: Boolean, default: false } });

const clean = computed(() => Object.fromEntries(Object.entries(props.params || {}).filter(([, v]) => v !== '' && v !== null && v !== undefined && v !== false)));
const href = (format) => route('reports.export', { report: props.report, format, ...clean.value });
// A report with a print design of the company prints as that PDF (opened to print); without one, the page itself prints.
const page = usePage();
const print = () => {
    if (page.props.reportTemplates?.[props.report]) window.open(route('reports.export', { report: props.report, format: 'pdf', inline: 1, ...clean.value }), '_blank');
    else window.print();
};
const cls = 'inline-flex items-center gap-1 px-3 py-2 rounded-xl border border-slate-200 bg-white text-xs font-bold text-slate-600 hover:text-indigo-600 print:hidden';
</script>

<template>
    <span v-if="!permission || $can(permission)" class="inline-flex items-center gap-1.5" data-export-buttons>
        <a :href="href('xlsx')" :class="cls" data-export-xlsx>Excel</a>
        <a :href="href('pdf')" :class="cls" data-export-pdf>PDF</a>
        <button v-if="printable" type="button" :class="cls" @click="print" data-export-print>{{ $t('a_ledger.print') }}</button>
    </span>
</template>
