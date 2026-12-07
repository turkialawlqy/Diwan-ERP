<script setup>
import { Link } from '@inertiajs/vue3';

// One document of a lot's story, the lots it took or made, and (nested) their own documents.
defineProps({ node: { type: Object, required: true } });
const num = (v) => Number(v || 0).toLocaleString('en-US', { maximumFractionDigits: 4 });
</script>

<template>
    <div class="border-s-2 border-slate-200 ps-3 py-1">
        <p class="text-xs">
            <span class="font-black text-slate-800">{{ node.label }}</span>
            <Link v-if="node.url" :href="node.url" class="ms-2 font-mono font-bold text-indigo-700">{{ node.reference }}</Link>
            <span v-else-if="node.reference" class="ms-2 font-mono text-slate-600">{{ node.reference }}</span>
            <span class="ms-2 font-mono text-slate-500">{{ num(node.quantity) }}</span>
            <span v-if="node.date" class="ms-2 font-mono text-slate-400">{{ node.date }}</span>
            <span v-if="node.party" class="ms-2 text-emerald-700 font-bold">{{ node.party }}</span>
        </p>
        <div v-for="(child, i) in node.children" :key="i" class="ms-3 mt-1">
            <p class="text-xs text-slate-600">
                {{ child.product }} <span class="font-mono text-slate-500">× {{ num(child.quantity) }}</span>
                <Link v-if="child.lot" :href="route('manufacturing.trace.index', { kind: child.lot.kind, id: child.lot.id })" class="ms-2 font-mono font-bold text-indigo-700">{{ child.lot.number }}</Link>
                <span v-else class="ms-2 text-3xs text-slate-400">{{ $t('mfg_manufacturing_trace_index.not_tracked') }}</span>
            </p>
            <TraceNode v-for="(n, j) in child.children" :key="j" :node="n" class="ms-3" />
        </div>
    </div>
</template>
