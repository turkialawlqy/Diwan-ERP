<script setup>
import DatePicker from '@/Components/UI/DatePicker.vue';
import SelectCreate from '@/Components/UI/SelectCreate.vue';
import { computed, onMounted, ref, watch } from 'vue';
import axios from 'axios';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import Dialog from '@/Components/UI/Dialog.vue';
import Field from '@/Components/UI/Field.vue';
import ProductPicker from '@/Components/Documents/ProductPicker.vue';
import Pagination from '@/Components/UI/Pagination.vue';
import { money, date, today } from '@/utils/format';

const props = defineProps({ orders: Object, filters: Object, equipment: Array, warehouses: Array, costCenters: Array, expenseAccounts: Array, prefill: Number });
const blank = () => ({ equipment_id: props.prefill || '', type: 'preventive', date: today(), hours_reading: '', km_reading: '', technician: '', warehouse_id: props.warehouses[0]?.id || '', notes: '', cost_center_id: '', account_id: '', lines: [] });
const form = useForm(blank());
const open = ref(false);
const create = () => { form.defaults(blank()).reset(); form.clearErrors(); open.value = true; };
const save = () => form.post(route('equipment.maintenance.store'));
const selected = computed(() => props.equipment.find((e) => e.id === Number(form.equipment_id)));
// Parts issued with the order: only what the chosen warehouse holds; charged to the equipment's cost centre unless another is picked.
const addLine = () => form.lines.push({ product_id: null, quantity: 1 });
const stockOf = ref({});
const pickProduct = async (l, p) => {
    if (!p) return;
    try {
        const { data } = await axios.get(route('equipment.maintenance.stock'), { params: { product_id: p.id } });
        stockOf.value = { ...stockOf.value, [p.id]: data.stock };
    } catch { /* unknown */ }
};
const onHand = (id) => (id ? Number(stockOf.value[id]?.[form.warehouse_id] ?? 0) : null);
const warehouseChanged = () => { form.lines = form.lines.filter((l) => !l.product_id || onHand(l.product_id) > 0); };
watch(selected, (e) => { if (e && !form.cost_center_id) form.cost_center_id = e.cost_center_id || ''; });


const q = ref(props.filters.q || '');
const filter = (extra = {}) => router.get(route('equipment.maintenance.index'), { ...props.filters, q: q.value || undefined, ...extra }, { preserveState: true, replace: true });
onMounted(() => { if (props.prefill) create(); });
</script>

<template>
    <AppLayout>
        <Head :title="$t('eq2_equipment_maintenance_index.maintenance_orders')" />
        <PageHeader :title="$t('eq2_equipment_maintenance_index.maintenance_orders')" :subtitle="$t('eq2_equipment_maintenance_index.open_the_order_issue_spare_parts')" :crumbs="[{ label: $t('eq2_equipment_maintenance_index.equipment_2'), href: route('equipment.index') }, { label: $t('eq2_equipment_maintenance_index.maintenance_orders') }]">
            <template #actions>
                <Link :href="route('equipment.maintenance.dashboard')" class="px-4 py-2 rounded-xl border border-slate-200 text-xs font-bold">{{ $t('eq2_equipment_maintenance_index.maintenance_dashboard') }}</Link>
                <button v-if="$can('equipment.maintenance.create')" @click="create" class="px-4 py-2 rounded-xl bg-amber-500 text-white text-xs font-bold">{{ $t('eq2_equipment_maintenance_index.maintenance_order') }}</button>
            </template>
        </PageHeader>

        <div class="flex flex-wrap gap-2 mb-3 text-xs">
            <select :value="filters.status || ''" @change="filter({ status: $event.target.value || undefined })" class="rounded-xl border-slate-200 text-xs" aria-label="الحالة"><option value="">{{ $t('eq2_equipment_maintenance_index.all_statuses') }}</option><option value="open">{{ $t('eq2_equipment_maintenance_index.open') }}</option><option value="completed">{{ $t('eq2_equipment_maintenance_index.completed') }}</option></select>
            <form @submit.prevent="filter()"><input v-model="q" type="search" :placeholder="$t('eq2_equipment_maintenance_index.order_number_or_equipment')" class="rounded-xl border-slate-200 text-xs w-56" /></form>
        </div>

        <div class="bg-white border border-slate-200 rounded-2xl overflow-x-auto text-xs">
            <table class="w-full">
                <thead class="bg-slate-50 text-slate-500"><tr><th class="px-3 py-2 text-start">{{ $t('eq2_equipment_maintenance_index.order') }}</th><th class="px-3 py-2 text-start">{{ $t('eq2_equipment_maintenance_index.equipment') }}</th><th class="px-3 py-2 text-start">{{ $t('eq2_equipment_maintenance_index.type') }}</th><th class="px-3 py-2 text-start">{{ $t('eq2_equipment_maintenance_index.date') }}</th><th class="px-3 py-2 text-start">{{ $t('eq2_equipment_maintenance_index.technician') }}</th><th class="px-3 py-2 text-start">{{ $t('eq2_equipment_maintenance_index.items_issued') }}</th><th class="px-3 py-2 text-start">{{ $t('eq2_equipment_maintenance_index.parts_cost') }}</th><th class="px-3 py-2 text-start">{{ $t('eq2_equipment_maintenance_index.status') }}</th></tr></thead>
                <tbody>
                    <tr v-for="o in orders.data" :key="o.id" class="border-t border-slate-100 hover:bg-slate-50">
                        <td class="px-3 py-2"><Link :href="route('equipment.maintenance.show', o.id)" class="text-indigo-700 font-mono font-bold">{{ o.number }}</Link></td>
                        <td class="px-3 py-2">{{ o.equipment?.code }} — {{ o.equipment?.name }}</td>
                        <td class="px-3 py-2">{{ o.type === 'preventive' ? $t('eq2_equipment_maintenance_index.preventive') : $t('eq2_equipment_maintenance_index.breakdown_repair') }}</td>
                        <td class="px-3 py-2">{{ date(o.date) }}</td>
                        <td class="px-3 py-2">{{ o.technician || '—' }}</td>
                        <td class="px-3 py-2">{{ o.items_count }}</td>
                        <td class="px-3 py-2 font-mono">{{ money(o.parts_cost) }}</td>
                        <td class="px-3 py-2"><span :class="['px-2 py-0.5 rounded-full font-bold', o.status === 'open' ? 'bg-amber-50 text-amber-700' : 'bg-emerald-50 text-emerald-700']">{{ o.status === 'open' ? $t('eq2_equipment_maintenance_index.open') : $t('eq2_equipment_maintenance_index.completed') }}</span></td>
                    </tr>
                    <tr v-if="!orders.data.length"><td colspan="8" class="px-3 py-10 text-center text-slate-400">{{ $t('eq2_equipment_maintenance_index.no_maintenance_orders') }}</td></tr>
                </tbody>
            </table>
        </div>
        <Pagination :paginator="orders" />

        <Dialog :show="open" :title="$t('eq2_equipment_maintenance_index.new_maintenance_order')" size="md" @close="open = false">
            <div class="grid grid-cols-2 gap-3 text-xs">
                <Field :label="$t('eq2_equipment_maintenance_index.equipment')" :error="form.errors.equipment_id" class="col-span-2">
                    <select v-model="form.equipment_id" class="w-full rounded-xl border-slate-200 text-xs"><option value="">{{ $t('eq2_equipment_maintenance_index.choose') }}</option><option v-for="e in equipment" :key="e.id" :value="e.id">{{ e.code }} — {{ e.name }}</option></select>
                </Field>
                <Field :label="$t('eq2_equipment_maintenance_index.type')">
                    <select v-model="form.type" class="w-full rounded-xl border-slate-200 text-xs"><option value="preventive">{{ $t('eq2_equipment_maintenance_index.periodic_preventive_maintenance') }}</option><option value="corrective">{{ $t('eq2_equipment_maintenance_index.breakdown_repair') }}</option></select>
                </Field>
                <Field :label="$t('eq2_equipment_maintenance_index.date')" :error="form.errors.date"><DatePicker v-model="form.date" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
                <Field v-if="selected && ['hours','both'].includes(selected.meter_type)" :label="$t('eq2_equipment_maintenance_index.hour_meter')" :hint="$t('eq2_equipment_maintenance_index.current_n', { n0: selected.current_hours })"><input v-model.number="form.hours_reading" type="text" inputmode="decimal" data-num min="0" step="0.1" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
                <Field v-if="selected && ['km','both'].includes(selected.meter_type)" :label="$t('eq2_equipment_maintenance_index.kilometers')" :hint="$t('eq2_equipment_maintenance_index.current_n', { n0: Number(selected.current_km).toLocaleString('en-US') })"><input v-model.number="form.km_reading" type="text" inputmode="decimal" data-num min="0" step="0.1" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
                <Field :label="$t('eq2_equipment_maintenance_index.technician_workshop')"><input v-model="form.technician" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
                <Field :label="$t('eq2_equipment_maintenance_index.issue_warehouse')"><SelectCreate v-model="form.warehouse_id" :options="warehouses" entity="warehouse" label="name_ar" :allow-empty="false" @update:modelValue="$nextTick(warehouseChanged)" /></Field>
                <Field :label="$t('eq2_equipment_maintenance_index.work_fault_description')" class="col-span-2"><textarea v-model="form.notes" rows="2" class="w-full rounded-xl border-slate-200 text-xs"></textarea></Field>
                <div v-if="$can('equipment.maintenance.issue')" class="col-span-2 border-t border-dashed border-slate-200 pt-3 space-y-2">
                    <h4 class="font-black text-slate-700">{{ $t('eq2_equipment_maintenance_index.parts_to_issue') }}</h4>
                    <div class="grid grid-cols-2 gap-3">
                        <Field :label="$t('eq2_equipment_maintenance_show.cost_center')" :error="form.errors.cost_center_id"><SelectCreate v-model="form.cost_center_id" :options="costCenters" entity="cost_center" :label="(cc) => `${cc.code} - ${cc.name_ar}`" /></Field>
                        <Field :label="$t('eq2_equipment_maintenance_show.expense_account')" :error="form.errors.account_id"><SelectCreate v-model="form.account_id" :options="expenseAccounts" entity="account" :defaults="{ type: 'expense' }" :label="(acc) => `${acc.code} - ${acc.name_ar}`" :empty-label="$t('eq2_equipment_maintenance_show.default_maintenance_account')" /></Field>
                    </div>
                    <div v-for="(l, i) in form.lines" :key="i" class="grid grid-cols-12 gap-2 items-start">
                        <div class="col-span-7"><ProductPicker v-model="l.product_id" :warehouse-id="form.warehouse_id" @select="pickProduct(l, $event)" /><p v-if="form.errors[`lines.${i}.product_id`]" class="text-rose-600">{{ form.errors[`lines.${i}.product_id`] }}</p></div>
                        <div class="col-span-3"><input v-model.number="l.quantity" type="text" inputmode="decimal" data-num class="w-full rounded-xl border-slate-200 text-xs font-mono" />
                            <div v-if="l.product_id" :class="['text-[10px] mt-0.5', onHand(l.product_id) < Number(l.quantity) ? 'text-rose-600 font-bold' : 'text-slate-400']">{{ $t('eq2_equipment_maintenance_show.available_n', { n0: onHand(l.product_id) }) }}</div></div>
                        <button type="button" @click="form.lines.splice(i, 1)" class="col-span-2 py-2 text-rose-600 font-bold">{{ $t('eq2_equipment_maintenance_show.delete') }}</button>
                    </div>
                    <p v-if="form.errors.items || form.errors.lines" class="text-rose-600 font-bold">{{ form.errors.items || form.errors.lines }}</p>
                    <button type="button" @click="addLine" class="px-3 py-1.5 rounded-xl border border-slate-200 font-bold">{{ $t('eq2_equipment_maintenance_show.item_2') }}</button>
                </div>
                <p v-if="form.type === 'preventive'" class="col-span-2 text-slate-500">{{ $t('eq2_equipment_maintenance_index.due_or_upcoming_items_are_added') }}</p>
            </div>
            <template #footer>
                <button type="button" @click="open = false" class="px-4 py-2 rounded-xl border border-slate-200 text-xs font-bold">{{ $t('eq2_equipment_maintenance_index.cancel') }}</button>
                <button type="button" @click="save" :disabled="form.processing" class="px-5 py-2 rounded-xl bg-amber-500 text-white text-xs font-bold disabled:opacity-50">{{ $t('eq2_equipment_maintenance_index.open_the_order') }}</button>
            </template>
        </Dialog>
    </AppLayout>
</template>
