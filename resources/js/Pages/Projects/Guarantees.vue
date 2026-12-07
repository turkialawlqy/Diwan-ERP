<script setup>
import { useI18n } from 'vue-i18n';
import DatePicker from '@/Components/UI/DatePicker.vue';
import SelectCreate from '@/Components/UI/SelectCreate.vue';
import HijriDate from '@/Components/UI/HijriDate.vue';
import { ref, computed } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import Dialog from '@/Components/UI/Dialog.vue';
import Field from '@/Components/UI/Field.vue';
import Pagination from '@/Components/UI/Pagination.vue';
import { money, date } from '@/utils/format';
import { PlusIcon } from '@heroicons/vue/24/outline';
const { t } = useI18n();

const props = defineProps({ guarantees: Object, totals: Array, projects: Array, bankAccounts: { type: Array, default: () => [] }, filters: Object });
const types = computed(() => ({ bid: t('prj_projects_guarantees.bid'), performance: t('prj_projects_guarantees.performance_final'), advance_payment: t('prj_projects_guarantees.advance_payment'), retention: t('prj_projects_guarantees.retention') }));
const statuses = computed(() => ({ active: t('prj_projects_guarantees.valid'), released: t('prj_projects_guarantees.released'), expired: t('prj_projects_guarantees.expired'), liquidated: t('prj_projects_guarantees.liquidated') }));
const open = ref(false);
const editing = ref(null);
const blank = { project_id: '', type: 'performance', number: '', bank_name: '', beneficiary: '', amount: 0, cash_margin: 0, bank_account_id: '', commission: 0, issue_date: '', expiry_date: '', notes: '', status: 'active' };
const form = useForm({ ...blank });
const edit = (g) => { editing.value = g; Object.assign(form, { ...blank, ...Object.fromEntries(Object.keys(blank).filter((k) => k in g).map((k) => [k, g[k]])), commission: 0, issue_date: g.issue_date?.substring(0, 10), expiry_date: g.expiry_date?.substring(0, 10), project_id: g.project_id || '', bank_account_id: g.bank_account_id || '' }); form.clearErrors(); open.value = true; };
// A letter with entries in the ledger changes its state through release / liquidation, not through the form.
const booked = (g) => (g?.events || []).some((e) => e.journal_entry_id);
const isOpen = (g) => ['active', 'expired'].includes(g.status);
const action = ref(null);
const target = ref(null);
const actForm = useForm({ date: '', expiry_date: '', commission: 0, bank_account_id: '', amount: 0, notes: '' });
const act = (g, kind) => { target.value = g; action.value = kind; actForm.reset(); actForm.clearErrors(); Object.assign(actForm, { date: new Date().toISOString().substring(0, 10), expiry_date: '', commission: 0, bank_account_id: g.bank_account_id || '', amount: Number(g.amount), notes: '' }); };
const submitAct = () => actForm.transform((d) => ({ ...d, bank_account_id: d.bank_account_id || null })).post(route(`projects.guarantees.${action.value}`, target.value.id), { preserveScroll: true, onSuccess: () => (action.value = null) });
const actTitle = computed(() => ({ extend: t('prj_projects_guarantees.extend'), release: t('prj_projects_guarantees.release'), liquidate: t('prj_projects_guarantees.liquidate') })[action.value] || '');
const create = () => { editing.value = null; Object.assign(form, blank); open.value = true; };
const save = () => editing.value
    ? form.put(route('projects.guarantees.update', editing.value.id), { onSuccess: () => (open.value = false) })
    : form.post(route('projects.guarantees.store'), { onSuccess: () => (open.value = false) });
const filter = (key, value) => router.get(route('projects.guarantees.index'), { ...props.filters, [key]: value || undefined }, { preserveState: true });
const daysLeft = (d) => Math.ceil((new Date(d) - new Date()) / 86400000);
</script>

<template>
    <AppLayout>
        <Head :title="$t('prj_projects_guarantees.bank_guarantees')" />
        <PageHeader :title="$t('prj_projects_guarantees.bank_guarantees')" :subtitle="$t('prj_projects_guarantees.bid_performance_advance_payment')" :crumbs="[{ label: $t('prj_projects_guarantees.contracting') }, { label: $t('prj_projects_guarantees.bank_guarantees') }]">
            <template #actions><button v-if="$can('projects.guarantees.create')" @click="create" class="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-indigo-600 text-white text-xs font-bold"><PlusIcon class="w-4 h-4" /> {{ $t('prj_projects_guarantees.bank_guarantee') }}</button></template>
        </PageHeader>
        <div class="grid grid-cols-2 md:grid-cols-4 gap-3 mb-4">
            <div v-for="t in totals" :key="t.type" class="bg-white border border-slate-200 rounded-2xl p-3 text-xs"><div class="text-slate-400">{{ $t('prj_projects_guarantees.n_valid', { n0: types[t.type] }) }}</div><b class="font-mono text-sm">{{ money(t.amount) }}</b><div class="text-slate-400">{{ $t('prj_projects_guarantees.cash_margin_n', { n0: money(t.margin) }) }}</div></div>
        </div>
        <div class="bg-white border border-slate-200 rounded-2xl overflow-hidden">
            <div class="flex gap-2 p-3 border-b border-slate-100 text-xs">
                <select :value="filters.status || ''" @change="filter('status', $event.target.value)" class="rounded-xl border-slate-200 text-xs"><option value="">{{ $t('prj_projects_guarantees.all_statuses') }}</option><option v-for="(l, k) in statuses" :key="k" :value="k">{{ l }}</option></select>
                <select :value="filters.type || ''" @change="filter('type', $event.target.value)" class="rounded-xl border-slate-200 text-xs"><option value="">{{ $t('prj_projects_guarantees.all_types') }}</option><option v-for="(l, k) in types" :key="k" :value="k">{{ l }}</option></select>
            </div>
            <div class="overflow-x-auto"><table class="w-full text-xs">
                <thead class="bg-slate-50 text-slate-500"><tr><th class="text-start px-3 py-2">{{ $t('prj_projects_guarantees.number') }}</th><th class="px-3 py-2">{{ $t('prj_projects_guarantees.type') }}</th><th class="px-3 py-2">{{ $t('prj_projects_guarantees.project') }}</th><th class="px-3 py-2">{{ $t('prj_projects_guarantees.bank') }}</th><th class="px-3 py-2">{{ $t('prj_projects_guarantees.beneficiary') }}</th><th class="px-3 py-2 text-end">{{ $t('prj_projects_guarantees.amount') }}</th><th class="px-3 py-2 text-end">{{ $t('prj_projects_guarantees.margin_held') }}</th><th class="px-3 py-2 text-end">{{ $t('prj_projects_guarantees.commissions') }}</th><th class="px-3 py-2">{{ $t('prj_projects_guarantees.expiry') }}</th><th class="px-3 py-2">{{ $t('prj_projects_guarantees.status') }}</th><th></th></tr></thead>
                <tbody>
                    <tr v-for="g in guarantees.data" :key="g.id" class="border-t border-slate-100">
                        <td class="px-3 py-2 font-mono">{{ g.number }}</td><td class="px-3 py-2 text-center">{{ types[g.type] }}</td><td class="px-3 py-2 text-center font-mono">{{ g.project?.code || '—' }}</td>
                        <td class="px-3 py-2 text-center">{{ g.bank_name }}</td><td class="px-3 py-2 text-center">{{ g.beneficiary }}</td><td class="px-3 py-2 text-end font-mono">{{ money(g.amount) }}</td>
                        <td class="px-3 py-2 text-end font-mono">{{ booked(g) ? money(g.margin_held) : money(g.cash_margin) }}<div v-if="!booked(g) && Number(g.cash_margin) > 0" class="text-slate-400 font-sans">{{ $t('prj_projects_guarantees.not_posted') }}</div></td>
                        <td class="px-3 py-2 text-end font-mono">{{ money(g.commission_total) }}</td>
                        <td class="px-3 py-2 text-center" :class="g.status === 'active' && daysLeft(g.expiry_date) <= 30 ? 'text-rose-600 font-bold' : ''"><HijriDate :value="g.expiry_date" /><div v-if="g.original_expiry_date" class="text-slate-400 font-normal" data-extended>{{ $t('prj_projects_guarantees.extended_from', { d: date(g.original_expiry_date) }) }}</div></td>
                        <td class="px-3 py-2 text-center">{{ statuses[g.status] }}</td>
                        <td class="px-3 py-2 text-end whitespace-nowrap"><template v-if="$can('projects.guarantees.edit')"><template v-if="isOpen(g)"><button @click="act(g, 'extend')" data-extend class="text-slate-600 font-bold me-2">{{ $t('prj_projects_guarantees.extend') }}</button><button @click="act(g, 'release')" data-release class="text-emerald-600 font-bold me-2">{{ $t('prj_projects_guarantees.release') }}</button><button @click="act(g, 'liquidate')" data-liquidate class="text-rose-600 font-bold me-2">{{ $t('prj_projects_guarantees.liquidate') }}</button></template><button @click="edit(g)" class="text-indigo-600 font-bold">{{ $t('prj_projects_guarantees.edit') }}</button></template></td>
                    </tr>
                    <tr v-if="!guarantees.data.length"><td colspan="11" class="py-8 text-center text-slate-400">{{ $t('ui.no_data') }}</td></tr>
                </tbody>
            </table></div>
            <Pagination :paginator="guarantees" />
        </div>
        <Dialog :show="open" :title="editing ? $t('prj_projects_guarantees.edit_the_bank_guarantee') : $t('prj_projects_guarantees.new_bank_guarantee')" @close="open = false">
            <div class="grid grid-cols-2 gap-3">
                <Field :label="$t('prj_projects_guarantees.type')"><select v-model="form.type" class="w-full rounded-xl border-slate-200 text-xs"><option v-for="(l, k) in types" :key="k" :value="k">{{ l }}</option></select></Field>
                <Field :label="$t('prj_projects_guarantees.project')"><SelectCreate v-model="form.project_id" :options="projects" :label="(p) => `${p.code} ${p.name}`" /></Field>
                <Field :label="$t('prj_projects_guarantees.letter_number')" :error="form.errors.number"><input v-model="form.number" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
                <Field :label="$t('prj_projects_guarantees.bank')" :error="form.errors.bank_name"><input v-model="form.bank_name" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
                <Field :label="$t('prj_projects_guarantees.beneficiary')" :error="form.errors.beneficiary" class="col-span-2"><input v-model="form.beneficiary" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
                <Field :label="$t('prj_projects_guarantees.amount')" :error="form.errors.amount"><input v-model.number="form.amount" type="text" inputmode="decimal" data-num step="0.01" class="w-full rounded-xl border-slate-200 text-xs font-mono" /></Field>
                <Field :label="$t('prj_projects_guarantees.cash_margin')" :error="form.errors.cash_margin"><input v-model.number="form.cash_margin" type="text" inputmode="decimal" data-num step="0.01" :disabled="booked(editing)" class="w-full rounded-xl border-slate-200 text-xs font-mono" /></Field>
                <Field :label="$t('prj_projects_guarantees.bank_account')" :error="form.errors.bank_account_id"><SelectCreate v-model="form.bank_account_id" :options="bankAccounts" entity="bank" label="name" :disabled="booked(editing)" :placeholder="$t('prj_projects_guarantees.register_only')" /></Field>
                <Field v-if="!editing" :label="$t('prj_projects_guarantees.issue_commission')" :error="form.errors.commission"><input v-model.number="form.commission" type="text" inputmode="decimal" data-num class="w-full rounded-xl border-slate-200 text-xs font-mono" /></Field>
                <Field :label="$t('prj_projects_guarantees.issue_date')" :error="form.errors.issue_date"><DatePicker v-model="form.issue_date" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
                <Field :label="$t('prj_projects_guarantees.expiry_date')" :error="form.errors.expiry_date"><DatePicker v-model="form.expiry_date" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
                <Field v-if="editing && !booked(editing)" :label="$t('prj_projects_guarantees.status')" :error="form.errors.status"><select v-model="form.status" class="w-full rounded-xl border-slate-200 text-xs"><option v-for="(l, k) in statuses" :key="k" :value="k">{{ l }}</option></select></Field>
            </div>
            <p v-if="!editing" class="text-xs text-slate-400 mt-2">{{ $t('prj_projects_guarantees.posting_hint') }}</p>
            <template #footer><button @click="save" :disabled="form.processing" class="px-4 py-2 rounded-xl bg-indigo-600 text-white text-xs font-bold">{{ $t('ui.save') }}</button></template>
        </Dialog>
        <Dialog :show="!!action" :title="`${actTitle} — ${target?.number || ''}`" @close="action = null">
            <div class="grid grid-cols-2 gap-3 text-xs">
                <Field :label="$t('prj_projects_guarantees.action_date')" :error="actForm.errors.date"><DatePicker v-model="actForm.date" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
                <template v-if="action === 'extend'">
                    <Field :label="$t('prj_projects_guarantees.new_expiry')" :error="actForm.errors.expiry_date"><DatePicker v-model="actForm.expiry_date" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
                    <Field :label="$t('prj_projects_guarantees.extension_commission')" :error="actForm.errors.commission"><input v-model.number="actForm.commission" type="text" inputmode="decimal" data-num class="w-full rounded-xl border-slate-200 text-xs font-mono" /></Field>
                    <Field :label="$t('prj_projects_guarantees.bank_account')" :error="actForm.errors.bank_account_id"><SelectCreate v-model="actForm.bank_account_id" :options="bankAccounts" entity="bank" label="name" /></Field>
                </template>
                <Field v-if="action === 'liquidate'" :label="$t('prj_projects_guarantees.liquidated_amount')" :error="actForm.errors.amount"><input v-model.number="actForm.amount" type="text" inputmode="decimal" data-num class="w-full rounded-xl border-slate-200 text-xs font-mono" /></Field>
                <Field :label="$t('prj_projects_guarantees.notes')" class="col-span-2"><input v-model="actForm.notes" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
            </div>
            <p v-if="target && booked(target) && action !== 'extend'" class="text-xs text-slate-500 mt-2">{{ action === 'release' ? $t('prj_projects_guarantees.release_hint', { m: money(target.margin_held) }) : $t('prj_projects_guarantees.liquidate_hint', { m: money(target.margin_held) }) }}</p>
            <p v-if="actForm.errors.status" class="text-xs text-rose-600 mt-2">{{ actForm.errors.status }}</p>
            <template #footer><button @click="submitAct" :disabled="actForm.processing" data-confirm-action class="px-4 py-2 rounded-xl bg-indigo-600 text-white text-xs font-bold">{{ $t('ui.save') }}</button></template>
        </Dialog>
    </AppLayout>
</template>
