<script setup>
import DatePicker from '@/Components/UI/DatePicker.vue';
import { computed, ref } from 'vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import Field from '@/Components/UI/Field.vue';
import SelectCreate from '@/Components/UI/SelectCreate.vue';
import { useUnsavedGuard } from '@/composables/useUnsavedGuard';
import { today } from '@/utils/format';

/** One equipment's daily maintenance: tick the items done; a new item can be added to the list without leaving. */
const props = defineProps({ record: Object, equipment: Array, items: Array, defaults: Object });
const editing = props.record;

const line = (item, done = false) => {
    const saved = editing?.lines?.find((l) => Number(l.item_id) === Number(item.id));
    return { item_id: item.id, name: item.name, done: done || !!saved, quantity: saved?.quantity ?? '', notes: saved?.notes ?? '' };
};

const form = useForm({
    equipment_id: editing?.equipment_id ?? props.defaults?.equipment_id ?? '',
    date: editing?.date ?? props.defaults?.date ?? today(),
    technician: editing?.technician ?? '',
    hours_reading: editing?.hours_reading ?? '',
    km_reading: editing?.km_reading ?? '',
    notes: editing?.notes ?? '',
    lines: props.items.map((i) => line(i)),
});
useUnsavedGuard(form);

const selected = computed(() => props.equipment.find((e) => String(e.id) === String(form.equipment_id)));
const usesHours = computed(() => ['hours', 'both'].includes(selected.value?.meter_type));
const usesKm = computed(() => ['km', 'both'].includes(selected.value?.meter_type));
const doneCount = computed(() => form.lines.filter((l) => l.done).length);
const allDone = computed(() => form.lines.length > 0 && doneCount.value === form.lines.length);
const toggleAll = () => { const value = !allDone.value; form.lines.forEach((l) => { l.done = value; }); };

// «إضافة بند صيانة»: saved to the company's list at once and ticked on this record.
const newItem = ref('');
const newItemError = ref('');
const adding = ref(false);
const addItem = async () => {
    const name = newItem.value.trim();
    if (!name || adding.value) return;
    adding.value = true;
    newItemError.value = '';
    try {
        const { data } = await window.axios.post(route('equipment.daily-maintenance.items.store'), { name }, { headers: { Accept: 'application/json' } });
        form.lines.push(line(data.item, true));
        newItem.value = '';
    } catch (e) {
        newItemError.value = e.response?.data?.errors?.name?.[0] || e.response?.data?.message || e.message;
    } finally {
        adding.value = false;
    }
};

const submit = () => {
    form.transform((data) => ({ ...data, lines: data.lines.filter((l) => l.done).map((l) => ({ item_id: l.item_id, quantity: l.quantity, notes: l.notes })) }));
    if (editing) form.put(route('equipment.daily-maintenance.update', editing.id));
    else form.post(route('equipment.daily-maintenance.store'));
};
const input = 'w-full rounded-xl border-slate-200 text-xs';
</script>

<template>
    <AppLayout>
        <Head :title="editing ? $t('eq_dm.edit_title') : $t('eq_dm.new')" />
        <PageHeader :title="editing ? $t('eq_dm.edit_title') : $t('eq_dm.new')" :subtitle="$t('eq_dm.form_hint')" :crumbs="[{ label: $t('eq_dm.equipment_module'), href: route('equipment.index') }, { label: $t('eq_dm.title'), href: route('equipment.daily-maintenance.index') }, { label: editing ? $t('eq_dm.edit_title') : $t('eq_dm.new') }]" />

        <form @submit.prevent="submit" class="space-y-4 text-xs">
            <div class="bg-white border border-slate-200 rounded-2xl p-5 grid grid-cols-1 md:grid-cols-3 gap-4">
                <Field :label="$t('eq_dm.equipment')" :error="form.errors.equipment_id" class="md:col-span-2">
                    <SelectCreate v-model="form.equipment_id" :options="equipment" :label="(e) => `${e.code} — ${e.name}`" :allow-empty="false" required :placeholder="$t('eq_dm.pick_equipment')" data-dm-equipment />
                </Field>
                <Field :label="$t('ui.date')" :error="form.errors.date"><DatePicker v-model="form.date" :max="today()" :class="input" /></Field>
                <Field :label="$t('eq_dm.technician')" :error="form.errors.technician"><input v-model="form.technician" :class="input" /></Field>
                <Field v-if="usesHours" :label="$t('eq_dm.hours_reading')" :error="form.errors.hours_reading" :hint="$t('eq_dm.current_meter', { n: selected.current_hours })"><input v-model="form.hours_reading" type="text" inputmode="decimal" data-num :class="input" class="font-mono" /></Field>
                <Field v-if="usesKm" :label="$t('eq_dm.km_reading')" :error="form.errors.km_reading" :hint="$t('eq_dm.current_meter', { n: selected.current_km })"><input v-model="form.km_reading" type="text" inputmode="decimal" data-num :class="input" class="font-mono" /></Field>
                <Field :label="$t('eq_dm.notes')" :error="form.errors.notes" class="md:col-span-3"><textarea v-model="form.notes" rows="2" :class="input"></textarea></Field>
            </div>

            <div class="bg-white border border-slate-200 rounded-2xl overflow-hidden" data-dm-lines>
                <div class="px-5 py-3 border-b border-slate-100 flex flex-wrap items-center justify-between gap-2">
                    <h3 class="font-black text-slate-800">{{ $t('eq_dm.table_title') }} <span class="text-slate-400 font-bold">({{ $t('eq_dm.done_n', { n: doneCount, total: form.lines.length }) }})</span></h3>
                    <button type="button" @click="toggleAll" class="px-3 py-1.5 rounded-lg bg-slate-100 text-slate-700 font-bold hover:bg-slate-200">{{ allDone ? $t('eq_dm.untick_all') : $t('eq_dm.tick_all') }}</button>
                </div>
                <p v-if="form.errors.lines" class="px-5 py-2 text-rose-600 font-bold">{{ form.errors.lines }}</p>
                <div class="overflow-x-auto">
                    <table class="w-full">
                        <thead class="bg-slate-50 text-slate-500">
                            <tr>
                                <th class="px-3 py-2 w-10"></th>
                                <th class="px-3 py-2 text-start">{{ $t('eq_dm.item') }}</th>
                                <th class="px-3 py-2 text-start w-32">{{ $t('eq_dm.quantity') }}</th>
                                <th class="px-3 py-2 text-start">{{ $t('eq_dm.notes') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="(l, i) in form.lines" :key="l.item_id" class="border-t border-slate-100" :class="l.done ? 'bg-emerald-50/40' : ''" data-dm-line>
                                <td class="px-3 py-2 text-center"><input :id="`dm-line-${l.item_id}`" v-model="l.done" type="checkbox" class="rounded border-slate-300 text-emerald-600" data-dm-check /></td>
                                <td class="px-3 py-2"><label :for="`dm-line-${l.item_id}`" class="font-bold text-slate-800 cursor-pointer">{{ l.name }}</label></td>
                                <td class="px-3 py-2">
                                    <input v-model="l.quantity" type="text" inputmode="decimal" data-num :disabled="!l.done" :aria-label="$t('eq_dm.quantity')" class="w-full rounded-lg border-slate-200 text-xs font-mono disabled:bg-slate-50" />
                                    <p v-if="form.errors[`lines.${i}.quantity`]" class="text-rose-600 mt-1">{{ form.errors[`lines.${i}.quantity`] }}</p>
                                </td>
                                <td class="px-3 py-2"><input v-model="l.notes" type="text" :disabled="!l.done" :aria-label="$t('eq_dm.notes')" class="w-full rounded-lg border-slate-200 text-xs disabled:bg-slate-50" /></td>
                            </tr>
                            <tr v-if="!form.lines.length"><td colspan="4" class="px-4 py-6 text-center text-slate-400">{{ $t('eq_dm.no_items') }}</td></tr>
                        </tbody>
                    </table>
                </div>
                <div v-if="$can('equipment.daily_maintenance.create')" class="px-5 py-3 border-t border-slate-100 bg-slate-50/60" data-dm-add-item>
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="font-bold text-slate-600">{{ $t('eq_dm.add_item') }}</span>
                        <input v-model="newItem" type="text" maxlength="120" :placeholder="$t('eq_dm.item_placeholder')" class="flex-1 min-w-48 rounded-xl border-slate-200 text-xs" @keydown.enter.prevent="addItem" data-dm-new-item />
                        <button type="button" :disabled="adding || !newItem.trim()" @click="addItem" class="px-4 py-2 rounded-xl bg-slate-800 text-white font-bold disabled:opacity-50" data-dm-add-item-do>+ {{ $t('ui.add') }}</button>
                    </div>
                    <p v-if="newItemError" class="text-rose-600 font-bold mt-1">{{ newItemError }}</p>
                    <p v-else class="text-slate-400 mt-1">{{ $t('eq_dm.add_item_hint') }}</p>
                </div>
            </div>

            <div class="flex gap-2">
                <button type="submit" :disabled="form.processing" class="px-5 py-2 rounded-xl bg-indigo-600 text-white font-bold" data-dm-save>{{ $t('eq_dm.save') }}</button>
                <Link :href="route('equipment.daily-maintenance.index', { date: form.date })" class="px-5 py-2 rounded-xl border border-slate-200 font-bold text-slate-600">{{ $t('ui.cancel') }}</Link>
            </div>
        </form>
    </AppLayout>
</template>
