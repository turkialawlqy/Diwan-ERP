<script setup>
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import SelectCreate from '@/Components/UI/SelectCreate.vue';
import DatePicker from '@/Components/UI/DatePicker.vue';
import { date } from '@/utils/format';
import { Head, router, useForm } from '@inertiajs/vue3';
import { confirmAction } from '@/composables/useDialog';
import AppLayout from '@/Layouts/AppLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
const { t } = useI18n();

defineProps({ departments: Array, positions: Array, shifts: Array, costCenters: Array, employees: Array, assignments: { type: Array, default: () => [] } });
// Shifts by date: one shift for a period, or two or three taking turns every so many days.
const plan = useForm({ employee_id: '', department_id: '', shift_1: '', shift_2: '', shift_3: '', every_days: 7, start_date: '', end_date: '' });
const savePlan = () => plan.transform((d) => ({ employee_id: d.employee_id || null, department_id: d.employee_id ? null : d.department_id || null, shift_ids: [d.shift_1, d.shift_2, d.shift_3].filter(Boolean), every_days: d.every_days, start_date: d.start_date, end_date: d.end_date }))
    .post(route('hr.shift-assignments.store'), { preserveScroll: true, onSuccess: () => plan.reset() });
const dept = useForm({ name: '', parent_id: '', cost_center_id: '', manager_employee_id: '' });
// The same form adds a department or edits the one picked from the list (its manager handles its staff's requests).
const editingDept = ref(null);
const editDept = (d) => { editingDept.value = d.id; dept.clearErrors(); Object.assign(dept, { name: d.name, parent_id: d.parent_id || '', cost_center_id: d.cost_center_id || '', manager_employee_id: d.manager_employee_id || '' }); };
const cancelDept = () => { editingDept.value = null; dept.reset(); dept.clearErrors(); };
const saveDept = () => (editingDept.value
    ? dept.put(route('hr.departments.update', editingDept.value), { preserveScroll: true, onSuccess: cancelDept })
    : dept.post(route('hr.departments.store'), { preserveScroll: true, onSuccess: () => dept.reset() }));
const pos = useForm({ title: '', grade: '' });
const shift = useForm({ name: '', start_time: '08:00', end_time: '17:00', break_minutes: 60, grace_minutes: 15, work_days: [7, 1, 2, 3, 4], is_default: false });
const days = computed(() => ([[7, t('hr2_hr_organization.sunday')], [1, t('hr2_hr_organization.monday')], [2, t('hr2_hr_organization.tuesday')], [3, t('hr2_hr_organization.wednesday')], [4, t('hr2_hr_organization.thursday')], [5, t('hr2_hr_organization.friday')], [6, t('hr2_hr_organization.saturday')]]));
const opts = { preserveScroll: true };
const editingPos = ref(null);
const editPos = (p) => { editingPos.value = p.id; pos.clearErrors(); Object.assign(pos, { title: p.title, grade: p.grade || '' }); };
const cancelPos = () => { editingPos.value = null; pos.reset(); pos.clearErrors(); };
const savePos = () => (editingPos.value ? pos.put(route('hr.positions.update', editingPos.value), { ...opts, onSuccess: cancelPos }) : pos.post(route('hr.positions.store'), { ...opts, onSuccess: () => pos.reset() }));
const editingShift = ref(null);
const editShift = (s) => { editingShift.value = s.id; shift.clearErrors(); Object.assign(shift, { name: s.name, start_time: s.start_time.substring(0, 5), end_time: s.end_time.substring(0, 5), break_minutes: s.break_minutes, grace_minutes: s.grace_minutes, work_days: [...(s.work_days || [])], is_default: !!s.is_default }); };
const cancelShift = () => { editingShift.value = null; shift.reset(); shift.clearErrors(); };
const saveShift = () => (editingShift.value ? shift.put(route('hr.shifts.update', editingShift.value), { ...opts, onSuccess: cancelShift }) : shift.post(route('hr.shifts.store'), { ...opts, onSuccess: () => shift.reset('name') }));
const remove = async (name, id, label) => { if (await confirmAction(t('hr2_hr_organization.delete_n_q', { n0: label }), { danger: true, confirmText: t('hr2_hr_organization.delete') })) router.delete(route(name, id), opts); };
const inp = 'w-full rounded-xl border-slate-200 text-xs';
</script>

<template>
    <AppLayout>
        <Head :title="$t('hr_organization.organization')" />
        <PageHeader :title="$t('hr_organization.organization_and_shifts')" :crumbs="[{ label: $t('hr2_hr_organization.human_resources') }, { label: $t('hr2_hr_organization.organization') }]" />
        <div class="grid grid-cols-1 lg:grid-cols-3 gap-4 text-xs">
            <div class="bg-white border border-slate-200 rounded-2xl p-4">
                <h3 class="font-black text-slate-700 mb-2">{{ $t('hr_organization.departments_and_sections') }}</h3>
                <div v-for="d in departments" :key="d.id" class="flex justify-between py-1 border-b border-slate-50"><span>{{ d.parent ? d.parent.name + ' / ' : '' }}<b>{{ d.name }}</b> <span class="text-slate-400">{{ d.cost_center?.code }}</span><span v-if="d.manager" class="block text-3xs text-slate-500">{{ $t('hr2_hr_organization.manager_n', { n0: d.manager.name }) }}</span></span><span class="flex items-center gap-2"><span>{{ d.employees_count }}</span><template v-if="$can('hr.organization.manage')"><button type="button" @click="editDept(d)" class="text-indigo-600 font-bold">{{ $t('hr2_hr_organization.edit') }}</button><button v-if="!d.employees_count" type="button" @click="remove('hr.departments.destroy', d.id, d.name)" class="text-rose-600">✕</button></template></span></div>
                <p v-for="k in ['department', 'position', 'shift']" v-show="$page.props.errors[k]" :key="k" class="text-rose-600 font-bold mt-1">{{ $page.props.errors[k] }}</p>
                <div v-if="$can('hr.organization.manage')" class="space-y-2 mt-3">
                    <p v-if="editingDept" class="font-bold text-indigo-700">{{ $t('hr2_hr_organization.editing_department') }}</p>
                    <input v-model="dept.name" :placeholder="$t('hr_organization.department_name')" :class="inp" />
                    <SelectCreate v-model="dept.parent_id" :options="departments.filter((d) => d.id !== editingDept)" entity="department" :label="(d) => $t('hr2_hr_organization.under_n', { n0: d.name })" :placeholder="$t('hr_organization.parent_department')" />
                    <SelectCreate v-model="dept.cost_center_id" :options="costCenters" entity="cost_center" :label="(c) => `${c.code} ${c.name_ar}`" :placeholder="$t('hr_organization.no_cost_center')" />
                    <SelectCreate v-model="dept.manager_employee_id" :options="employees" entity="employee" :label="(e) => e.name" :placeholder="$t('hr2_hr_organization.department_manager')" />
                    <p class="text-3xs text-slate-500">{{ $t('hr2_hr_organization.manager_hint') }}</p>
                    <p v-for="(m, k) in dept.errors" :key="k" class="text-rose-600">{{ m }}</p>
                    <div class="flex gap-2"><button @click="saveDept" :disabled="dept.processing" class="flex-1 px-3 py-2 rounded-xl bg-indigo-600 text-white font-bold">{{ editingDept ? $t('hr2_hr_organization.save_changes') : $t('hr_organization.add') }}</button><button v-if="editingDept" type="button" @click="cancelDept" class="px-3 py-2 rounded-xl border border-slate-200 font-bold">{{ $t('hr2_hr_organization.cancel') }}</button></div>
                </div>
            </div>
            <div class="bg-white border border-slate-200 rounded-2xl p-4">
                <h3 class="font-black text-slate-700 mb-2">{{ $t('hr_organization.titles_and_grades') }}</h3>
                <div v-for="p in positions" :key="p.id" class="flex justify-between py-1 border-b border-slate-50"><b>{{ p.title }}</b><span class="flex items-center gap-2"><span class="text-slate-400">{{ p.grade }}</span><template v-if="$can('hr.organization.manage')"><button type="button" @click="editPos(p)" class="text-indigo-600 font-bold">{{ $t('hr2_hr_organization.edit') }}</button><button type="button" @click="remove('hr.positions.destroy', p.id, p.title)" class="text-rose-600">✕</button></template></span></div>
                <div v-if="$can('hr.organization.manage')" class="grid grid-cols-3 gap-2 mt-3">
                    <input v-model="pos.title" :placeholder="$t('hr_organization.title')" class="col-span-2 rounded-xl border-slate-200 text-xs" />
                    <input v-model="pos.grade" :placeholder="$t('hr_organization.grade')" class="rounded-xl border-slate-200 text-xs" />
                    <p v-for="(m, k) in pos.errors" :key="k" class="col-span-3 text-rose-600">{{ m }}</p>
                    <div class="col-span-3 flex gap-2"><button @click="savePos" class="flex-1 px-3 py-2 rounded-xl bg-indigo-600 text-white font-bold">{{ editingPos ? $t('hr2_hr_organization.save_changes') : $t('hr_organization.add') }}</button><button v-if="editingPos" type="button" @click="cancelPos" class="px-3 py-2 rounded-xl border border-slate-200 font-bold">{{ $t('hr2_hr_organization.cancel') }}</button></div>
                </div>
            </div>
            <div class="bg-white border border-slate-200 rounded-2xl p-4">
                <h3 class="font-black text-slate-700 mb-2">{{ $t('hr_organization.shifts') }}</h3>
                <div v-for="s in shifts" :key="s.id" class="py-1 border-b border-slate-50"><b>{{ s.name }}</b> <span class="font-mono">{{ s.start_time.substring(0, 5) }}–{{ s.end_time.substring(0, 5) }}</span> <span v-if="s.is_default" class="text-indigo-600">{{ $t('hr_organization.default') }}</span><span v-if="$can('hr.organization.manage')" class="float-end flex gap-2"><button type="button" @click="editShift(s)" class="text-indigo-600 font-bold">{{ $t('hr2_hr_organization.edit') }}</button><button type="button" @click="remove('hr.shifts.destroy', s.id, s.name)" class="text-rose-600">✕</button></span></div>
                <div v-if="$can('hr.organization.manage')" class="space-y-2 mt-3">
                    <input v-model="shift.name" :placeholder="$t('hr_organization.shift_name')" :class="inp" />
                    <div class="grid grid-cols-2 gap-2"><input v-model="shift.start_time" type="time" :class="inp" /><input v-model="shift.end_time" type="time" :class="inp" /></div>
                    <div class="grid grid-cols-2 gap-2"><label>{{ $t('hr_organization.break_min') }}<input v-model.number="shift.break_minutes" type="text" inputmode="decimal" data-num :class="inp" /></label><label>{{ $t('hr_organization.lateness_grace_min') }}<input v-model.number="shift.grace_minutes" type="text" inputmode="decimal" data-num :class="inp" /></label></div>
                    <div class="flex flex-wrap gap-2"><label v-for="[n, l] in days" :key="n" class="flex items-center gap-1"><input v-model="shift.work_days" :value="n" type="checkbox" class="rounded" /> {{ l }}</label></div>
                    <label class="flex items-center gap-1"><input v-model="shift.is_default" type="checkbox" class="rounded" /> {{ $t('hr_organization.default_shift') }}</label>
                    <p v-for="(m, k) in shift.errors" :key="k" class="text-rose-600">{{ m }}</p>
                    <p v-if="editingShift" class="text-slate-500">{{ $t('hr2_hr_organization.shift_edit_hint') }}</p>
                    <div class="flex gap-2"><button @click="saveShift" class="flex-1 px-3 py-2 rounded-xl bg-indigo-600 text-white font-bold">{{ editingShift ? $t('hr2_hr_organization.save_changes') : $t('hr_organization.add') }}</button><button v-if="editingShift" type="button" @click="cancelShift" class="px-3 py-2 rounded-xl border border-slate-200 font-bold">{{ $t('hr2_hr_organization.cancel') }}</button></div>
                </div>
            </div>
        </div>
        <div class="bg-white border border-slate-200 rounded-2xl p-4 mt-4 text-xs">
            <h3 class="font-black text-slate-700 mb-1">{{ $t('hr2_hr_organization.shift_schedule') }}</h3>
            <p class="text-slate-400 mb-3">{{ $t('hr2_hr_organization.shift_schedule_h') }}</p>
            <div v-if="$can('hr.organization.manage')" class="grid grid-cols-2 md:grid-cols-4 gap-2 mb-3">
                <label>{{ $t('hr2_hr_organization.one_employee') }}<SelectCreate v-model="plan.employee_id" :options="employees" entity="employee" :label="(e) => e.name" :placeholder="$t('hr2_hr_organization.one_employee')" /></label>
                <label>{{ $t('hr2_hr_organization.or_a_department') }}<SelectCreate v-model="plan.department_id" :options="departments" entity="department" :label="(d) => d.name" :placeholder="$t('hr2_hr_organization.or_a_department')" :disabled="!!plan.employee_id" /></label>
                <label>{{ $t('hr2_hr_organization.from_date') }}<DatePicker v-model="plan.start_date" :class="inp" /></label>
                <label>{{ $t('hr2_hr_organization.to_date') }}<DatePicker v-model="plan.end_date" :class="inp" /></label>
                <label>{{ $t('hr2_hr_organization.shift_first') }}<SelectCreate v-model="plan.shift_1" :options="shifts" entity="shift" :label="(s) => s.name" :placeholder="$t('hr2_hr_organization.shift_first')" /></label>
                <label>{{ $t('hr2_hr_organization.shift_second') }}<SelectCreate v-model="plan.shift_2" :options="shifts" entity="shift" :label="(s) => s.name" :placeholder="$t('hr2_hr_organization.no_rotation')" /></label>
                <label>{{ $t('hr2_hr_organization.shift_third') }}<SelectCreate v-model="plan.shift_3" :options="shifts" entity="shift" :label="(s) => s.name" :placeholder="$t('hr2_hr_organization.no_rotation')" :disabled="!plan.shift_2" /></label>
                <label>{{ $t('hr2_hr_organization.rotate_every_days') }}<input v-model.number="plan.every_days" type="text" inputmode="decimal" data-num :class="inp" :disabled="!plan.shift_2" /></label>
                <p v-for="(m, k) in plan.errors" :key="k" class="col-span-2 md:col-span-4 text-rose-600">{{ m }}</p>
                <button @click="savePlan" :disabled="plan.processing" class="col-span-2 md:col-span-4 px-3 py-2 rounded-xl bg-indigo-600 text-white font-bold">{{ $t('hr2_hr_organization.save_schedule') }}</button>
            </div>
            <div class="overflow-x-auto"><table class="w-full">
                <thead class="bg-slate-50 text-slate-500"><tr><th class="text-start px-3 py-2">{{ $t('hr2_hr_organization.one_employee') }}</th><th class="text-start px-3 py-2">{{ $t('hr_organization.shifts') }}</th><th class="px-3 py-2">{{ $t('hr2_hr_organization.from_date') }}</th><th class="px-3 py-2">{{ $t('hr2_hr_organization.to_date') }}</th><th></th></tr></thead>
                <tbody>
                    <tr v-for="a in assignments" :key="a.id" class="border-t border-slate-100">
                        <td class="px-3 py-2">{{ a.employee?.name }}</td><td class="px-3 py-2">{{ a.shift?.name }}</td><td class="px-3 py-2 text-center font-mono">{{ date(a.start_date) }}</td><td class="px-3 py-2 text-center font-mono">{{ date(a.end_date) }}</td>
                        <td class="px-3 py-2 text-end"><button v-if="$can('hr.organization.manage')" type="button" @click="remove('hr.shift-assignments.destroy', a.id, a.shift?.name)" class="text-rose-600 font-bold">{{ $t('hr2_hr_organization.delete') }}</button></td>
                    </tr>
                    <tr v-if="!assignments.length"><td colspan="5" class="py-6 text-center text-slate-400">{{ $t('hr2_hr_organization.no_schedule') }}</td></tr>
                </tbody>
            </table></div>
        </div>
    </AppLayout>
</template>
