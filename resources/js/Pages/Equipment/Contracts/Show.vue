<script setup>
import { useI18n } from 'vue-i18n';
import DatePicker from '@/Components/UI/DatePicker.vue';
import { computed, ref } from 'vue';
import axios from 'axios';
import { Head, Link, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import Dialog from '@/Components/UI/Dialog.vue';
import Field from '@/Components/UI/Field.vue';
import SelectCreate from '@/Components/UI/SelectCreate.vue';
import { taxRate } from '@/utils/tax';
import { money, date, today } from '@/utils/format';
const { t } = useI18n();

const props = defineProps({ contract: Object, summary: Object, suggest: Object, bases: Object, equipment: Array, projects: Array });
const c = computed(() => props.contract);
const isCustomer = computed(() => c.value.type === 'customer');
const isActive = computed(() => c.value.status === 'active');
const basisLabel = computed(() => ({ hourly: t('eq2_equipment_rentals_index.hour'), daily: t('eq2_equipment_rentals_index.day'), monthly: t('eq2_equipment_rentals_index.month') }));
const input = 'w-full rounded-xl border-slate-200 text-xs';

// --- bill a period for every line
const billOpen = ref(false);
const billForm = useForm({ period_from: props.suggest.from, period_to: props.suggest.to, date: '', quantities: {} });
const preview = ref(null);
const loadPreview = async () => {
    preview.value = null;
    if (!billForm.period_from || !billForm.period_to) return;
    try {
        const { data } = await axios.get(route('equipment.contracts.preview', c.value.id), { params: { period_from: billForm.period_from, period_to: billForm.period_to } });
        preview.value = data;
        // Each line starts at what its daily readings give; the biller can raise or lower it (or enter one where there are no readings).
        billForm.quantities = Object.fromEntries(data.lines.filter(editable).map((l) => [l.rental_id, l.quantity || '']));
    } catch (e) { preview.value = { error: e.response?.data?.message || t('eq2_equipment_rentals_show.could_not_calculate') }; }
};
const openBill = () => { billForm.clearErrors(); billOpen.value = true; loadPreview(); };
const editable = (l) => !['outside', 'billed'].includes(l.skipped);
const rowQty = (l) => Number(billForm.quantities[l.rental_id]) || 0;
const rowAmount = (l) => Math.round(rowQty(l) * Number(l.rate) * 100) / 100;
const rowTax = (l) => Math.round(rowAmount(l) * Number(l.tax_rate || 0)) / 100;
const lines = computed(() => preview.value?.lines || []);
const totals = computed(() => {
    const amount = lines.value.filter(editable).reduce((s, l) => s + rowAmount(l), 0);
    const tax = lines.value.filter(editable).reduce((s, l) => s + rowTax(l), 0);
    return { amount, tax, total: amount + tax };
});
const changed = (l) => editable(l) && rowQty(l) !== Number(l.calculated || 0);
const billable = computed(() => lines.value.some((l) => editable(l) && rowQty(l) > 0));
const bill = () => billForm.post(route('equipment.contracts.bill', c.value.id), { preserveScroll: true, onSuccess: () => { billOpen.value = false; } });
const reason = (l) => t(`eq_contract.skip_${l.skipped}`);

// --- add equipment
const addOpen = ref(false);
const blank = () => ({ equipment_id: '', billing_basis: 'daily', rate: '', min_hours_per_day: '', with_operator: false, tax_rate: isCustomer.value ? taxRate() : 0, start_date: '', end_date: '' });
const addForm = useForm(blank());
const free = computed(() => props.equipment.filter((e) => !c.value.lines.some((l) => l.status === 'active' && l.equipment_id === e.id)));
const suggestRate = () => {
    const e = props.equipment.find((x) => String(x.id) === String(addForm.equipment_id));
    if (!e) return;
    const price = isCustomer.value ? { hourly: e.hourly_rate, daily: e.daily_rate, monthly: e.monthly_rate }[addForm.billing_basis] : (addForm.billing_basis === 'hourly' ? e.internal_hourly_cost : '');
    if (price) addForm.rate = price;
};
const openAdd = () => { addForm.defaults(blank()).reset(); addForm.clearErrors(); addOpen.value = true; };
const add = () => addForm.post(route('equipment.contracts.lines.store', c.value.id), { preserveScroll: true, onSuccess: () => { addOpen.value = false; } });

// --- edit the contract (dates, site, notes)
const editOpen = ref(false);
const editForm = useForm({ start_date: c.value.start_date?.substring(0, 10) || '', end_date: c.value.end_date?.substring(0, 10) || '', site: c.value.site || '', notes: c.value.notes || '' });
const openEdit = () => { editForm.start_date = c.value.start_date?.substring(0, 10) || ''; editForm.end_date = c.value.end_date?.substring(0, 10) || ''; editForm.site = c.value.site || ''; editForm.notes = c.value.notes || ''; editForm.clearErrors(); editOpen.value = true; };
const saveEdit = () => editForm.put(route('equipment.contracts.update', c.value.id), { preserveScroll: true, onSuccess: () => { editOpen.value = false; } });

// --- end the contract
const closeOpen = ref(false);
const closeForm = useForm({ end_date: c.value.end_date?.substring(0, 10) || today() });
const close = () => closeForm.post(route('equipment.contracts.close', c.value.id), { preserveScroll: true, onSuccess: () => { closeOpen.value = false; } });
</script>

<template>
    <AppLayout>
        <Head :title="$t('eq_contract.title_n', { n: c.number })" />
        <PageHeader :title="$t('eq_contract.title_n', { n: c.number })" :subtitle="isCustomer ? $t('eq2_equipment_rentals_show.rental_to_n', { n0: c.customer?.name }) : $t('eq2_equipment_rentals_show.operation_on_project_n_n', { n0: c.project?.code, n1: c.project?.name })" :crumbs="[{ label: $t('eq2_equipment_rentals_show.rental_contracts'), href: route('equipment.rentals.index') }, { label: c.number }]">
            <template #actions>
                <button v-if="$can('equipment.rentals.bill') && isActive" @click="openBill" class="px-4 py-2 rounded-xl bg-indigo-600 text-white text-xs font-bold">{{ isCustomer ? $t('eq_contract.bill_contract') : $t('eq_contract.charge_contract') }}</button>
                <button v-if="$can('equipment.rentals.create') && isActive" @click="openAdd" class="px-4 py-2 rounded-xl border border-slate-200 text-xs font-bold">{{ $t('eq_contract.add_equipment') }}</button>
                <button v-if="$can('equipment.rentals.edit')" @click="openEdit" class="px-4 py-2 rounded-xl border border-slate-200 text-xs font-bold">{{ $t('eq2_equipment_rentals_show.edit') }}</button>
                <button v-if="$can('equipment.rentals.edit') && isActive" @click="closeOpen = true" class="px-4 py-2 rounded-xl border border-rose-200 text-rose-600 text-xs font-bold">{{ $t('eq2_equipment_rentals_show.end_the_contract') }}</button>
            </template>
        </PageHeader>

        <div class="grid grid-cols-2 md:grid-cols-4 gap-3 mb-4 text-xs">
            <div class="bg-white border border-slate-200 rounded-2xl p-3"><div class="text-slate-400">{{ $t('eq2_equipment_rentals_show.period') }}</div><div class="font-bold">{{ date(c.start_date) }} — {{ c.end_date ? date(c.end_date) : $t('eq2_equipment_rentals_show.open') }}</div><div :class="isActive ? 'text-emerald-600' : 'text-slate-400'">{{ isActive ? $t('eq2_equipment_rentals_show.active') : $t('eq2_equipment_rentals_show.ended') }}</div></div>
            <div class="bg-white border border-slate-200 rounded-2xl p-3"><div class="text-slate-400">{{ $t('eq2_equipment_rentals_index.work_site') }}</div><div class="font-bold">{{ c.site || '—' }}</div></div>
            <div class="bg-white border border-slate-200 rounded-2xl p-3"><div class="text-slate-400">{{ $t('eq_contract.equipment_count') }}</div><div class="font-mono font-black text-lg">{{ c.lines.length }}</div></div>
            <div class="bg-white border border-slate-200 rounded-2xl p-3"><div class="text-slate-400">{{ isCustomer ? $t('eq2_equipment_rentals_show.total_billed') : $t('eq2_equipment_rentals_show.total_charged') }}</div><div class="font-mono font-black text-lg">{{ money(summary.billed) }}</div></div>
        </div>
        <p v-if="c.notes" class="mb-4 text-xs text-slate-500">{{ c.notes }}</p>

        <div class="bg-white border border-slate-200 rounded-2xl overflow-x-auto text-xs mb-4">
            <table class="w-full">
                <thead class="bg-slate-50 text-slate-500"><tr><th class="px-3 py-2 text-start">{{ $t('eq2_equipment_rentals_index.equipment') }}</th><th class="px-3 py-2 text-start">{{ $t('eq_contract.line') }}</th><th class="px-3 py-2 text-start">{{ $t('eq2_equipment_rentals_index.price') }}</th><th class="px-3 py-2 text-start">{{ $t('eq2_equipment_rentals_index.period') }}</th><th class="px-3 py-2 text-start">{{ $t('eq2_equipment_rentals_index.billed_until') }}</th><th class="px-3 py-2 text-start">{{ $t('eq2_equipment_rentals_index.status') }}</th></tr></thead>
                <tbody>
                    <tr v-for="l in c.lines" :key="l.id" class="border-t border-slate-100">
                        <td class="px-3 py-2"><Link :href="route('equipment.show', l.equipment.id)" class="text-indigo-700 font-bold">{{ l.equipment.code }} — {{ l.equipment.name }}</Link></td>
                        <td class="px-3 py-2"><Link :href="route('equipment.rentals.show', l.id)" class="text-indigo-700 font-mono">{{ l.number }}</Link></td>
                        <td class="px-3 py-2 whitespace-nowrap">{{ money(l.rate) }} / {{ basisLabel[l.billing_basis] }}<span v-if="l.min_hours_per_day" class="text-slate-400"> {{ $t('eq2_equipment_rentals_index.minimum_n_h_day', { n0: Number(l.min_hours_per_day) }) }}</span></td>
                        <td class="px-3 py-2 whitespace-nowrap">{{ date(l.start_date) }} — {{ l.end_date ? date(l.end_date) : $t('eq2_equipment_rentals_index.open') }}</td>
                        <td class="px-3 py-2">{{ l.billed_until ? date(l.billed_until) : '—' }}</td>
                        <td class="px-3 py-2"><span :class="['px-2 py-0.5 rounded-full font-bold', l.status === 'active' ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-500']">{{ l.status === 'active' ? $t('eq2_equipment_rentals_index.active') : $t('eq2_equipment_rentals_index.ended') }}</span></td>
                    </tr>
                </tbody>
            </table>
        </div>

        <section v-if="summary.invoices.length" class="text-xs">
            <h3 class="font-black text-slate-700 mb-2">{{ $t('eq_contract.invoices') }}</h3>
            <div class="bg-white border border-slate-200 rounded-2xl overflow-x-auto">
                <table class="w-full">
                    <tbody>
                        <tr v-for="inv in summary.invoices" :key="inv.id" class="border-t border-slate-100 first:border-0">
                            <td class="px-3 py-2"><Link :href="route('sales.invoices.show', inv.id)" class="text-indigo-600 font-mono">{{ inv.invoice_number }}</Link></td>
                            <td class="px-3 py-2 font-mono">{{ money(inv.total) }}</td>
                            <td class="px-3 py-2 text-slate-500">{{ inv.payment_status }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <Dialog :show="billOpen" :title="isCustomer ? $t('eq_contract.bill_contract') : $t('eq_contract.charge_contract')" size="lg" @close="billOpen = false">
            <div class="space-y-3 text-xs">
                <div class="grid grid-cols-3 gap-3">
                    <Field :label="$t('eq2_equipment_rentals_show.from')" :error="billForm.errors.period_from"><DatePicker v-model="billForm.period_from" @change="loadPreview" :class="input" /></Field>
                    <Field :label="$t('eq2_equipment_rentals_show.to')" :error="billForm.errors.period_to"><DatePicker v-model="billForm.period_to" @change="loadPreview" :class="input" /></Field>
                    <Field :label="$t('eq2_equipment_rentals_show.document_date')" :hint="$t('eq2_equipment_rentals_show.empty_end_of_the_period')"><DatePicker v-model="billForm.date" :class="input" /></Field>
                </div>
                <div v-if="preview" class="rounded-xl bg-slate-50 border border-slate-200 p-3 space-y-2">
                    <p v-if="preview.error" class="text-rose-600">{{ preview.error }}</p>
                    <template v-else>
                        <table class="w-full">
                            <thead class="text-slate-400"><tr><th class="py-1 text-start">{{ $t('eq2_equipment_rentals_index.equipment') }}</th><th class="py-1 text-start">{{ $t('eq2_equipment_rentals_show.quantity') }}</th><th class="py-1 text-start">{{ $t('eq2_equipment_rentals_index.price') }}</th><th class="py-1 text-start">{{ $t('eq2_equipment_rentals_show.amount') }}</th></tr></thead>
                            <tbody>
                                <tr v-for="l in preview.lines" :key="l.rental_id" :class="['border-t border-slate-200', editable(l) ? '' : 'text-slate-400']">
                                    <td class="py-1.5">{{ l.equipment.code }} — {{ l.equipment.name }}</td>
                                    <td class="py-1.5">
                                        <div v-if="editable(l)" class="flex items-center gap-1">
                                            <input v-model.number="billForm.quantities[l.rental_id]" type="text" inputmode="decimal" data-num data-bill-qty :aria-label="$t('eq2_equipment_rentals_show.quantity')" :class="['w-24 rounded-lg text-xs font-mono', changed(l) ? 'border-amber-400 bg-amber-50' : 'border-slate-200']" />
                                            <span class="text-slate-500">{{ basisLabel[l.basis] }}</span>
                                        </div>
                                        <span v-else>—</span>
                                        <div v-if="editable(l) && l.basis === 'hourly'" class="text-[10px] text-slate-400">{{ $t('eq_contract.recorded_hours', { n: l.worked_hours ?? 0 }) }}</div>
                                        <div v-if="changed(l)" class="text-[10px] text-amber-600">{{ $t('eq_contract.calculated_n', { n: l.calculated ?? 0 }) }}</div>
                                    </td>
                                    <td class="py-1.5 font-mono">{{ money(l.rate) }}</td>
                                    <td class="py-1.5 font-mono">{{ editable(l) ? money(rowAmount(l)) : reason(l) }}</td>
                                </tr>
                            </tbody>
                        </table>
                        <p class="font-bold">{{ $t('eq_contract.total') }}: {{ money(totals.amount) }}<template v-if="totals.tax"> + {{ $t('eq_contract.tax') }} {{ money(totals.tax) }} = {{ money(totals.total) }}</template></p>
                        <p class="text-slate-400">{{ $t('eq_contract.quantity_hint') }}</p>
                    </template>
                </div>
            </div>
            <template #footer>
                <button type="button" @click="billOpen = false" class="px-4 py-2 rounded-xl border border-slate-200 text-xs font-bold">{{ $t('eq2_equipment_rentals_show.cancel') }}</button>
                <button type="button" @click="bill" :disabled="billForm.processing || !billable" class="px-5 py-2 rounded-xl bg-indigo-600 text-white text-xs font-bold disabled:opacity-50">{{ isCustomer ? $t('eq2_equipment_rentals_show.issue_the_invoice') : $t('eq2_equipment_rentals_show.charge') }}</button>
            </template>
        </Dialog>

        <Dialog :show="addOpen" :title="$t('eq_contract.add_equipment')" size="md" @close="addOpen = false">
            <div class="grid grid-cols-2 gap-3 text-xs">
                <Field :label="$t('eq2_equipment_rentals_index.equipment')" :error="addForm.errors.equipment_id" class="col-span-2"><SelectCreate v-model="addForm.equipment_id" :options="free" :label="(e) => `${e.code} — ${e.name}`" :allow-empty="false" required :placeholder="$t('eq2_equipment_rentals_index.choose')" @update:modelValue="$nextTick(suggestRate)" /></Field>
                <Field :label="$t('eq2_equipment_rentals_index.billing_basis')"><select v-model="addForm.billing_basis" :class="input" @change="suggestRate"><option value="hourly">{{ $t('eq2_equipment_rentals_index.hourly_from_daily_readings') }}</option><option value="daily">{{ $t('eq2_equipment_rentals_index.daily') }}</option><option value="monthly">{{ $t('eq2_equipment_rentals_index.monthly') }}</option></select></Field>
                <Field :label="$t('eq_contract.price')" :error="addForm.errors.rate"><input v-model.number="addForm.rate" type="text" inputmode="decimal" data-num :class="input" class="font-mono" /></Field>
                <Field v-if="addForm.billing_basis === 'hourly'" :label="$t('eq2_equipment_rentals_index.minimum_hours_per_day')" :error="addForm.errors.min_hours_per_day"><input v-model.number="addForm.min_hours_per_day" type="text" inputmode="decimal" data-num :class="input" class="font-mono" /></Field>
                <Field v-if="isCustomer" :label="$t('eq2_equipment_rentals_index.tax_rate')" :error="addForm.errors.tax_rate"><input v-model.number="addForm.tax_rate" type="text" inputmode="decimal" data-num :class="input" class="font-mono" /></Field>
                <Field :label="$t('eq2_equipment_rentals_index.start_date')" :error="addForm.errors.start_date" :hint="$t('eq_contract.default_contract_date')"><DatePicker v-model="addForm.start_date" :class="input" /></Field>
                <Field :label="$t('eq2_equipment_rentals_index.end_date_optional')" :error="addForm.errors.end_date"><DatePicker v-model="addForm.end_date" :class="input" /></Field>
                <label class="col-span-2 flex items-center gap-2 font-bold"><input v-model="addForm.with_operator" type="checkbox" class="rounded border-slate-300" /> {{ $t('eq2_equipment_rentals_index.with_operator') }}</label>
            </div>
            <template #footer>
                <button type="button" @click="addOpen = false" class="px-4 py-2 rounded-xl border border-slate-200 text-xs font-bold">{{ $t('eq2_equipment_rentals_show.cancel') }}</button>
                <button type="button" @click="add" :disabled="addForm.processing" class="px-5 py-2 rounded-xl bg-indigo-600 text-white text-xs font-bold disabled:opacity-50">{{ $t('eq2_equipment_rentals_show.save') }}</button>
            </template>
        </Dialog>

        <Dialog :show="editOpen" :title="$t('eq2_equipment_rentals_show.edit_the_contract')" size="md" @close="editOpen = false">
            <div class="grid grid-cols-2 gap-3 text-xs">
                <Field :label="$t('eq2_equipment_rentals_index.start_date')" :error="editForm.errors.start_date"><DatePicker v-model="editForm.start_date" :class="input" /></Field>
                <Field :label="$t('eq2_equipment_rentals_index.end_date_optional')" :error="editForm.errors.end_date"><DatePicker v-model="editForm.end_date" :class="input" /></Field>
                <Field :label="$t('eq2_equipment_rentals_index.work_site')" class="col-span-2"><input v-model="editForm.site" :class="input" /></Field>
                <Field :label="$t('eq2_equipment_rentals_index.notes')" class="col-span-2"><textarea v-model="editForm.notes" rows="2" :class="input"></textarea></Field>
                <p class="col-span-2 text-slate-500">{{ $t('eq_contract.edit_hint') }}</p>
            </div>
            <template #footer>
                <button type="button" @click="editOpen = false" class="px-4 py-2 rounded-xl border border-slate-200 text-xs font-bold">{{ $t('eq2_equipment_rentals_show.cancel') }}</button>
                <button type="button" @click="saveEdit" :disabled="editForm.processing" class="px-5 py-2 rounded-xl bg-indigo-600 text-white text-xs font-bold disabled:opacity-50">{{ $t('eq2_equipment_rentals_show.save') }}</button>
            </template>
        </Dialog>

        <Dialog :show="closeOpen" :title="$t('eq2_equipment_rentals_show.end_the_contract')" size="sm" @close="closeOpen = false">
            <div class="text-xs space-y-3">
                <p class="text-slate-600">{{ $t('eq_contract.close_hint') }}</p>
                <Field :label="$t('eq2_equipment_rentals_show.last_day_of_the_contract')" :error="closeForm.errors.end_date"><DatePicker v-model="closeForm.end_date" :class="input" /></Field>
            </div>
            <template #footer>
                <button type="button" @click="closeOpen = false" class="px-4 py-2 rounded-xl border border-slate-200 text-xs font-bold">{{ $t('eq2_equipment_rentals_show.cancel') }}</button>
                <button type="button" @click="close" :disabled="closeForm.processing" class="px-5 py-2 rounded-xl bg-rose-600 text-white text-xs font-bold disabled:opacity-50">{{ $t('eq2_equipment_rentals_show.end') }}</button>
            </template>
        </Dialog>
    </AppLayout>
</template>
