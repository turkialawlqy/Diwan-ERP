<script setup>
import { computed, reactive } from 'vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import SelectCreate from '@/Components/UI/SelectCreate.vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import StatusPill from '@/Components/Mfg/StatusPill.vue';
import Field from '@/Components/UI/Field.vue';

const props = defineProps({ inspection: Object, kind: String, from: Object, serials: Array, workCenters: Array, reworkOperation: Object });
const i = computed(() => props.inspection);
const checks = computed(() => i.value.plan?.checks || []);
const num = (v) => Number(v || 0).toLocaleString('en-US', { maximumFractionDigits: 4 });
const values = reactive({});
const form = useForm({ accepted: i.value.inspected_quantity, rejected: 0, rework: 0, disposition: props.kind === 'purchase' ? 'return' : 'scrap', values: {}, notes: '', rework_work_center_id: '', rework_minutes: '', serials: [] });
const money = (v) => Number(v || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
// Units that go back to the shop floor: what is marked for rework, and the rejects when they are reworked too.
const reworked = computed(() => props.kind === 'production' && (Number(form.rework || 0) > 0 || (Number(form.rejected || 0) > 0 && form.disposition === 'rework')));
const sum = computed(() => Number(form.accepted || 0) + Number(form.rejected || 0) + Number(form.rework || 0));
const submit = () => { form.values = { ...values }; form.post(route('manufacturing.inspections.complete', i.value.id)); };
const input = 'w-full text-xs rounded-xl border-slate-200';
const card = 'bg-white border border-slate-200/80 rounded-2xl p-5';
</script>

<template>
    <AppLayout>
        <Head :title="$t('mfg_manufacturing_quality_inspections_show.inspection_n', { n0: i.inspection_number })" />
        <PageHeader :title="$t('mfg_manufacturing_quality_inspections_show.inspection_n', { n0: i.inspection_number })" :subtitle="i.product?.name_ar" :crumbs="[{ label: $t('mfg_manufacturing_quality_inspections_show.manufacturing') }, { label: $t('mfg_manufacturing_quality_inspections_show.quality_inspections'), href: route('manufacturing.inspections.index') }, { label: i.inspection_number }]">
            <template #actions><StatusPill :status="i.result" /></template>
        </PageHeader>
        <p v-if="from" class="text-xs text-slate-500 mb-4">{{ kind === 'purchase' ? $t('mfg_manufacturing_quality_inspections_show.from_goods_receipt') : $t('mfg_manufacturing_quality_inspections_show.from_production_order') }} <Link :href="from.url" class="font-mono font-bold text-indigo-700">{{ from.number }}</Link><span v-if="from.supplier"> · {{ from.supplier }}</span></p>
        <div class="grid grid-cols-2 lg:grid-cols-4 gap-4 mb-6">
            <div :class="card"><p class="text-3xs font-bold text-slate-400">{{ $t('mfg_manufacturing_quality_inspections_show.inspected') }}</p><p class="text-xl font-black font-mono">{{ num(i.inspected_quantity) }}</p></div>
            <div :class="card"><p class="text-3xs font-bold text-slate-400">{{ $t('mfg_manufacturing_quality_inspections_show.accepted') }}</p><p class="text-xl font-black font-mono text-emerald-600">{{ num(i.accepted_quantity) }}</p></div>
            <div :class="card"><p class="text-3xs font-bold text-slate-400">{{ $t('mfg_manufacturing_quality_inspections_show.rejected') }}</p><p class="text-xl font-black font-mono text-rose-600">{{ num(i.rejected_quantity) }}</p></div>
            <div :class="card"><p class="text-3xs font-bold text-slate-400">{{ $t('mfg_manufacturing_quality_inspections_show.rework') }}</p><p class="text-xl font-black font-mono">{{ num(i.rework_quantity) }}</p></div>
        </div>

        <div v-if="i.result !== 'pending'" :class="card">
            <h2 class="font-black text-slate-800 text-sm mb-3">{{ $t('mfg_manufacturing_quality_inspections_show.item_results') }}</h2>
            <p v-if="!(i.results || []).length" class="text-xs text-slate-400">{{ $t('mfg_manufacturing_quality_inspections_show.no_items_recorded') }}</p>
            <table v-else class="w-full text-xs"><tbody><tr v-for="(r, k) in i.results" :key="k" class="border-t border-slate-100"><td class="p-2 font-bold">{{ r.name }}</td><td class="p-2 font-mono">{{ r.value }}</td><td class="p-2"><span :class="r.passed ? 'text-emerald-600' : 'text-rose-600'" class="font-bold">{{ r.passed ? $t('mfg_manufacturing_quality_inspections_show.conforming') : $t('mfg_manufacturing_quality_inspections_show.non_conforming') }}</span></td></tr></tbody></table>
            <p v-if="i.notes" class="text-xs text-slate-500 mt-3">{{ i.notes }}</p>
            <p v-if="Number(i.rejected_quantity) > 0 && i.disposition === 'return'" class="text-xs text-rose-700 bg-rose-50 rounded-xl p-3 mt-3">{{ $t('mfg_manufacturing_quality_inspections_show.returned_n_worth_n', { n0: num(i.rejected_quantity), n1: money(i.return_value) }) }}</p>
            <p v-if="Number(i.rejected_quantity) > 0 && i.disposition === 'scrap'" class="text-xs text-rose-700 bg-rose-50 rounded-xl p-3 mt-3">{{ $t('mfg_manufacturing_quality_inspections_show.scrapped_n', { n0: num(i.rejected_quantity) }) }}</p>
            <p v-if="kind === 'production' && (Number(i.rework_quantity) > 0 || i.disposition === 'rework')" class="text-xs text-amber-800 bg-amber-50 rounded-xl p-3 mt-3">{{ reworkOperation ? $t('mfg_manufacturing_quality_inspections_show.rework_operation_n_at_n', { n0: reworkOperation.name, n1: reworkOperation.work_center?.name || '—' }) : $t('mfg_manufacturing_quality_inspections_show.rework_stays_in_wip') }}</p>
        </div>

        <form v-else-if="$can('manufacturing.quality.manage')" @submit.prevent="submit" :class="[card, 'space-y-5']">
            <div v-if="checks.length">
                <h2 class="font-black text-slate-800 text-sm mb-3">{{ $t('mfg_manufacturing_quality_inspections_show.inspection_items_n', { n0: i.plan.name }) }}</h2>
                <div class="grid md:grid-cols-2 xl:grid-cols-3 gap-3">
                    <Field v-for="(c, k) in checks" :key="k" :label="c.type === 'numeric' ? `${c.name} (${c.min ?? '—'} → ${c.max ?? '—'})` : c.name">
                        <input v-if="c.type === 'numeric'" v-model.number="values[k]" type="text" inputmode="decimal" data-num step="any" :class="input" />
                        <select v-else v-model="values[k]" :class="input"><option value="">—</option><option value="pass">{{ $t('mfg_manufacturing_quality_inspections_show.good') }}</option><option value="fail">{{ $t('mfg_manufacturing_quality_inspections_show.defective') }}</option></select>
                    </Field>
                </div>
            </div>
            <div class="grid md:grid-cols-4 gap-3">
                <Field :label="$t('mfg_manufacturing_quality_inspections_show.accepted')" :error="form.errors.accepted"><input v-model.number="form.accepted" type="text" inputmode="decimal" data-num step="0.0001" :class="input" /></Field>
                <Field :label="$t('mfg_manufacturing_quality_inspections_show.rejected')"><input v-model.number="form.rejected" type="text" inputmode="decimal" data-num step="0.0001" :class="input" /></Field>
                <Field v-if="kind !== 'purchase'" :label="$t('mfg_manufacturing_quality_inspections_show.rework')"><input v-model.number="form.rework" type="text" inputmode="decimal" data-num step="0.0001" :class="input" /></Field>
                <Field v-if="Number(form.rejected || 0) > 0" :label="$t('mfg_manufacturing_quality_inspections_show.disposition_of_rejects')" :error="form.errors.disposition || form.errors.rejected"><select v-model="form.disposition" :class="input"><option v-if="kind !== 'purchase'" value="scrap">{{ $t('mfg_manufacturing_quality_inspections_show.scrap_charged_as_a_loss') }}</option><option v-if="kind !== 'purchase'" value="rework">{{ $t('mfg_manufacturing_quality_inspections_show.rework') }}</option><option v-if="kind !== 'production'" value="return">{{ $t('mfg_manufacturing_quality_inspections_show.return_to_the_supplier') }}</option></select></Field>
            </div>
            <div v-if="reworked" class="grid md:grid-cols-4 gap-3 bg-amber-50/60 rounded-xl p-3">
                <Field class="md:col-span-2" :label="$t('mfg_manufacturing_quality_inspections_show.rework_work_centre')" :hint="$t('mfg_manufacturing_quality_inspections_show.rework_work_centre_hint')" :error="form.errors.rework_work_center_id"><SelectCreate v-model="form.rework_work_center_id" :options="workCenters" entity="work_center" label="name" :placeholder="$t('mfg_manufacturing_quality_inspections_show.no_operation')" /></Field>
                <Field :label="$t('mfg_manufacturing_quality_inspections_show.rework_minutes')"><input v-model.number="form.rework_minutes" type="text" inputmode="decimal" data-num :class="input" /></Field>
            </div>
            <div v-if="kind === 'purchase' && Number(form.rejected || 0) > 0 && serials?.length">
                <p class="text-xs font-bold text-slate-700 mb-2">{{ $t('mfg_manufacturing_quality_inspections_show.rejected_serials') }}</p>
                <p v-if="form.errors.serials" class="text-xs text-rose-600 mb-2">{{ form.errors.serials }}</p>
                <div class="flex flex-wrap gap-2"><label v-for="s in serials" :key="s" class="inline-flex items-center gap-1.5 text-xs font-mono border border-slate-200 rounded-lg px-2 py-1"><input v-model="form.serials" :value="s" type="checkbox" class="rounded" /> {{ s }}</label></div>
            </div>
            <p class="text-xs" :class="Math.abs(sum - Number(i.inspected_quantity)) < 0.0001 ? 'text-slate-500' : 'text-rose-600'">{{ $t('mfg_manufacturing_quality_inspections_show.total_n_of_n_inspected', { n0: num(sum), n1: num(i.inspected_quantity) }) }}</p>
            <Field :label="$t('mfg_manufacturing_quality_inspections_show.notes')"><textarea v-model="form.notes" rows="2" :class="input"></textarea></Field>
            <p v-if="kind === 'production'" class="text-xs text-indigo-700 bg-indigo-50 rounded-xl p-3">{{ $t('mfg_manufacturing_quality_inspections_show.production_receipt_inspection_th') }}</p>
            <p v-else-if="kind === 'purchase'" class="text-xs text-indigo-700 bg-indigo-50 rounded-xl p-3">{{ $t('mfg_manufacturing_quality_inspections_show.purchase_receipt_inspection_note', { n0: num(from?.open) }) }}</p>
            <p v-else class="text-xs text-slate-500 bg-slate-50 rounded-xl p-3">{{ $t('mfg_manufacturing_quality_inspections_show.manual_inspection_note') }}</p>
            <button type="submit" :disabled="form.processing || Math.abs(sum - Number(i.inspected_quantity)) > 0.0001" class="px-6 py-2.5 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white text-xs font-bold disabled:opacity-40">{{ $t('mfg_manufacturing_quality_inspections_show.approve_the_inspection_result') }}</button>
        </form>
    </AppLayout>
</template>
