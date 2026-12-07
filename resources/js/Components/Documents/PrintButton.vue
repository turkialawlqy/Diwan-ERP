<script setup>
import { PrinterIcon } from '@heroicons/vue/24/outline';

/**
 * The one way a document prints: its server PDF, drawn by the company's print template of that kind (or the
 * built-in design when it has none). The page itself is never sent to the printer.
 */
const props = defineProps({
    // A key of DocumentSharing::TYPES.
    type: { type: String, required: true },
    id: { type: [Number, String], required: true },
    label: { type: String, default: '' },
    // A specific template of the kind; the default one otherwise.
    template: { type: [Number, String, null], default: null },
    // Extra query parameters the document's PDF understands (a period, a filter).
    params: { type: Object, default: () => ({}) },
});
const open = () => window.open(route('documents.pdf', { type: props.type, id: props.id, ...(props.template ? { template: props.template } : {}), ...props.params }), '_blank');
</script>

<template>
    <button type="button" @click="open" data-print-document class="inline-flex items-center gap-1.5 px-3 py-2 rounded-xl border border-slate-200 text-xs font-bold hover:bg-slate-50">
        <PrinterIcon class="w-4 h-4" /> {{ label || $t('ui.print') }}
    </button>
</template>
