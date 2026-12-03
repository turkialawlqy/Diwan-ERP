<script setup>
import DatePicker from '@/Components/UI/DatePicker.vue';
import { computed, watch } from 'vue';
import { Head, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import Field from '@/Components/UI/Field.vue';
import SelectCreate from '@/Components/UI/SelectCreate.vue';
import PartyPicker from '@/Components/Documents/PartyPicker.vue';
import { useUnsavedGuard } from '@/composables/useUnsavedGuard';
import { taxRate } from '@/utils/tax';
import { today } from '@/utils/format';

/** One contract for a group of equipment: the party, site and dates once, and a line (price, basis) for each equipment. */
const props = defineProps({ equipment: Array, projects: Array, prefillEquipment: Number });

const blankLine = (equipmentId = '') => ({ equipment_id: equipmentId, billing_basis: 'daily', rate: '', min_hours_per_day: '', with_operator: false, start_date: '', end_date: '', dates: false });
const form = useForm({
    type: 'customer', customer_id: null, project_id: '', tax_rate: taxRate(), start_date: today(), end_date: '', site: '', notes: '',
    lines: [blankLine(props.prefillEquipment || '')],
});
useUnsavedGuard(form);

const isCustomer = computed(() => form.type === 'customer');
const find = (id) => props.equipment.find((e) => String(e.id) === String(id));
const suggest = (line) => {
    const e = find(line.equipment_id);
    if (!e) return;
    const price = isCustomer.value
        ? { hourly: e.hourly_rate, daily: e.daily_rate, monthly: e.monthly_rate }[line.billing_basis]
        : (line.billing_basis === 'hourly' ? e.internal_hourly_cost : '');
    if (price) line.rate = price;
};
// A line takes the equipment card's price when its equipment, its basis or the contract type changes.
watch(() => form.lines.map((l) => `${l.equipment_id}|${l.billing_basis}`).join(), (now, before) => {
    const was = (before || '').split(',');
    form.lines.forEach((l, i) => { if (`${l.equipment_id}|${l.billing_basis}` !== was[i]) suggest(l); });
});
watch(() => form.type, () => form.lines.forEach(suggest));

const addLine = () => form.lines.push(blankLine());
const removeLine = (i) => { if (form.lines.length > 1) form.lines.splice(i, 1); };
const taken = (id) => form.lines.some((l) => String(l.equipment_id) === String(id));
const options = (line) => props.equipment.filter((e) => String(e.id) === String(line.equipment_id) || !taken(e.id));

const submit = () => form.transform((d) => ({
    ...d,
    tax_rate: undefined,
    lines: d.lines.map(({ dates, ...l }) => ({ ...l, tax_rate: d.type === 'customer' ? d.tax_rate : 0, start_date: dates ? l.start_date : '', end_date: dates ? l.end_date : '' })),
})).post(route('equipment.contracts.store'));
const input = 'w-full rounded-xl border-slate-200 text-xs';
</script>

<template>
    <AppLayout>
        <Head :title="$t('eq_contract.new')" />
        <PageHeader :title="$t('eq_contract.new')" :subtitle="$t('eq_contract.new_hint')" :crumbs="[{ label: $t('eq2_equipment_rentals_index.equipment_2'), href: route('equipment.index') }, { label: $t('eq2_equipment_rentals_index.rental_contracts'), href: route('equipment.rentals.index') }, { label: $t('eq_contract.new') }]" />

        <form @submit.prevent="submit" class="space-y-4 text-xs">
            <div class="bg-white border border-slate-200 rounded-2xl p-5 space-y-4">
                <div class="flex gap-2" role="radiogroup" :aria-label="$t('eq_contract.type')">
                    <button type="button" role="radio" :aria-checked="isCustomer" @click="form.type = 'customer'" :class="['flex-1 px-3 py-2 rounded-xl border font-bold', isCustomer ? 'bg-indigo-600 text-white border-indigo-600' : 'border-slate-200']">{{ $t('eq2_equipment_rentals_index.rental_to_a_customer_invoice') }}</button>
                    <button type="button" role="radio" :aria-checked="!isCustomer" @click="form.type = 'project'" :class="['flex-1 px-3 py-2 rounded-xl border font-bold', !isCustomer ? 'bg-sky-600 text-white border-sky-600' : 'border-slate-200']">{{ $t('eq2_equipment_rentals_index.operation_on_a_company_project') }}</button>
                </div>
                <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                    <Field v-if="isCustomer" :label="$t('eq2_equipment_rentals_index.customer')" :error="form.errors.customer_id"><PartyPicker v-model="form.customer_id" /></Field>
                    <Field v-else :label="$t('eq2_equipment_rentals_index.project')" :error="form.errors.project_id">
                        <SelectCreate v-model="form.project_id" :options="projects" :label="(p) => `${p.code} — ${p.name}`" :allow-empty="false" required :placeholder="$t('eq2_equipment_rentals_index.choose')" />
                    </Field>
                    <Field :label="$t('eq2_equipment_rentals_index.start_date')" :error="form.errors.start_date"><DatePicker v-model="form.start_date" :class="input" /></Field>
                    <Field :label="$t('eq2_equipment_rentals_index.end_date_optional')" :error="form.errors.end_date"><DatePicker v-model="form.end_date" :class="input" /></Field>
                    <Field :label="$t('eq2_equipment_rentals_index.work_site')" class="md:col-span-2"><input v-model="form.site" :class="input" /></Field>
                    <Field v-if="isCustomer" :label="$t('eq2_equipment_rentals_index.tax_rate')" :error="form.errors.tax_rate"><input v-model.number="form.tax_rate" type="text" inputmode="decimal" data-num :class="input" /></Field>
                    <Field :label="$t('eq2_equipment_rentals_index.notes')" class="md:col-span-3"><textarea v-model="form.notes" rows="2" :class="input"></textarea></Field>
                </div>
            </div>

            <div class="bg-white border border-slate-200 rounded-2xl p-5 space-y-3">
                <div class="flex items-center justify-between"><h3 class="font-black text-slate-800">{{ $t('eq_contract.equipment_lines') }}</h3><span class="text-slate-400">{{ $t('eq_contract.lines_hint') }}</span></div>
                <p v-if="form.errors.lines" class="text-rose-600 font-bold">{{ form.errors.lines }}</p>
                <div v-for="(l, i) in form.lines" :key="i" data-contract-line class="rounded-xl border border-slate-200 p-3 space-y-2">
                    <div class="grid grid-cols-12 gap-2 items-start">
                        <Field :label="$t('eq2_equipment_rentals_index.equipment')" :error="form.errors[`lines.${i}.equipment_id`]" class="col-span-12 md:col-span-4">
                            <SelectCreate v-model="l.equipment_id" :options="options(l)" :label="(e) => `${e.code} — ${e.name}${e.status !== 'available' ? $t('eq2_equipment_rentals_index.occupied') : ''}`" :allow-empty="false" required :placeholder="$t('eq2_equipment_rentals_index.choose')" />
                        </Field>
                        <Field :label="$t('eq2_equipment_rentals_index.billing_basis')" class="col-span-6 md:col-span-3">
                            <select v-model="l.billing_basis" :class="input"><option value="hourly">{{ $t('eq2_equipment_rentals_index.hourly_from_daily_readings') }}</option><option value="daily">{{ $t('eq2_equipment_rentals_index.daily') }}</option><option value="monthly">{{ $t('eq2_equipment_rentals_index.monthly') }}</option></select>
                        </Field>
                        <Field :label="$t('eq_contract.price')" :error="form.errors[`lines.${i}.rate`]" class="col-span-6 md:col-span-2"><input v-model.number="l.rate" type="text" inputmode="decimal" data-num data-line-rate :class="input" class="font-mono" /></Field>
                        <Field v-if="l.billing_basis === 'hourly'" :label="$t('eq2_equipment_rentals_index.minimum_hours_per_day')" :error="form.errors[`lines.${i}.min_hours_per_day`]" class="col-span-6 md:col-span-2"><input v-model.number="l.min_hours_per_day" type="text" inputmode="decimal" data-num :class="input" class="font-mono" /></Field>
                        <div class="col-span-6 md:col-span-1 pt-6 text-end"><button type="button" @click="removeLine(i)" :disabled="form.lines.length === 1" class="text-rose-600 font-bold disabled:opacity-30">{{ $t('eq2_equipment_maintenance_show.delete') }}</button></div>
                    </div>
                    <div class="flex flex-wrap items-center gap-4">
                        <label class="inline-flex items-center gap-2 font-bold text-slate-700"><input v-model="l.with_operator" type="checkbox" class="rounded border-slate-300" /> {{ $t('eq2_equipment_rentals_index.with_operator') }}</label>
                        <label class="inline-flex items-center gap-2 text-slate-500"><input v-model="l.dates" type="checkbox" class="rounded border-slate-300" /> {{ $t('eq_contract.own_dates') }}</label>
                        <template v-if="l.dates">
                            <DatePicker v-model="l.start_date" :class="input" class="w-40" :aria-label="$t('eq2_equipment_rentals_index.start_date')" />
                            <DatePicker v-model="l.end_date" :class="input" class="w-40" :aria-label="$t('eq2_equipment_rentals_index.end_date_optional')" />
                        </template>
                    </div>
                    <p v-if="form.errors[`lines.${i}.start_date`] || form.errors[`lines.${i}.end_date`]" class="text-rose-600">{{ form.errors[`lines.${i}.start_date`] || form.errors[`lines.${i}.end_date`] }}</p>
                </div>
                <button type="button" @click="addLine" data-add-line class="px-3 py-1.5 rounded-xl border border-slate-200 font-bold">{{ $t('eq_contract.add_equipment') }}</button>
            </div>

            <div class="flex justify-end">
                <button type="submit" :disabled="form.processing" class="px-6 py-2.5 rounded-xl bg-indigo-600 text-white font-bold disabled:opacity-50">{{ $t('eq2_equipment_rentals_index.create_the_contract') }}</button>
            </div>
        </form>
    </AppLayout>
</template>
