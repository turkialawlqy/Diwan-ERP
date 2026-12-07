<script setup>
import { computed, ref, watch } from 'vue';
import SelectCreate from '@/Components/UI/SelectCreate.vue';

/**
 * Type-ahead picker for customers / suppliers (bounded server lookup). It is the app's SelectCreate with the
 * lookup wired in: a name that is not found offers «create», which opens the full customer / supplier dialog.
 */
const props = defineProps({
    modelValue: [Number, String, null],
    routeName: { type: String, default: 'lookup.customers' },
    initial: { type: Object, default: null },
    placeholder: { type: String, default: '' },
});
const emit = defineEmits(['update:modelValue', 'select']);

// Parties met so far (the initial one, those picked or created), so the chosen name stays shown after the search is cleared.
const known = ref(props.initial ? [props.initial] : []);
const remember = (party) => { if (party && !known.value.some((k) => k.id === party.id)) known.value.push(party); };
watch(() => props.initial, remember);

const entity = computed(() => ({ 'lookup.customers': 'customer', 'lookup.suppliers': 'supplier' })[props.routeName] || '');
const label = (p) => [p.name, p.company_name ? `(${p.company_name})` : ''].filter(Boolean).join(' ');
const set = (value) => emit('update:modelValue', value === '' || value === undefined ? null : value);
const picked = (party) => { remember(party); if (party) emit('select', party); };
</script>

<template>
    <SelectCreate :model-value="modelValue ?? ''" :options="known" :search="routeName" v-bind="{ entity }" :label="label" :placeholder="placeholder || $t('cmp.party_search')" data-party-picker @update:model-value="set" @picked="picked" @created="picked" />
</template>
