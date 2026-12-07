<script setup>
import { computed, reactive } from 'vue';
import { useI18n } from 'vue-i18n';
import { Head, router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import DatePicker from '@/Components/UI/DatePicker.vue';
import { money, date } from '@/utils/format';
const { t } = useI18n();

// One page for the plain HR tables: the server sends the report's key, its columns and its rows.
const props = defineProps({ report: String, columns: Array, rows: Array, filters: Object });
const filters = reactive({ ...props.filters });
const name = computed(() => `hr.reports.${props.report}`);
const reload = () => router.get(route(name.value), filters, { preserveState: true, preserveScroll: true });
const titles = computed(() => ({
    documents: [t('hr_reports_table.documents'), t('hr_reports_table.documents_h')],
    'payroll-summary': [t('hr_reports_table.payroll_summary'), t('hr_reports_table.payroll_summary_h')],
    'leave-balances': [t('hr_reports_table.leave_balances'), t('hr_reports_table.leave_balances_h')],
    loans: [t('hr_reports_table.loans'), t('hr_reports_table.loans_h')],
    attendance: [t('hr_reports_table.attendance'), t('hr_reports_table.attendance_h')],
}));
const labels = computed(() => ({
    employee_number: t('hr_reports_table.c_employee_number'), employee: t('hr_reports_table.c_employee'), type: t('hr_reports_table.c_type'), number: t('hr_reports_table.c_number'),
    expiry_date: t('hr_reports_table.c_expiry_date'), days_left: t('hr_reports_table.c_days_left'), month: t('hr_reports_table.c_month'), department: t('hr_reports_table.c_department'),
    employees: t('hr_reports_table.c_employees'), gross: t('hr_reports_table.c_gross'), overtime: t('hr_reports_table.c_overtime'), deductions: t('hr_reports_table.c_deductions'),
    gosi_employer: t('hr_reports_table.c_gosi_employer'), net: t('hr_reports_table.c_net'), hire_date: t('hr_reports_table.c_hire_date'), accrued: t('hr_reports_table.c_accrued'),
    used: t('hr_reports_table.c_used'), forfeited: t('hr_reports_table.c_forfeited'), balance: t('hr_reports_table.c_balance'), kind: t('hr_reports_table.c_kind'), date: t('hr_reports_table.c_date'),
    amount: t('hr_reports_table.c_amount'), repaid: t('hr_reports_table.c_repaid'), remaining: t('hr_reports_table.c_remaining'), installment: t('hr_reports_table.c_installment'),
    present: t('hr_reports_table.c_present'), absent: t('hr_reports_table.c_absent'), worked_hours: t('hr_reports_table.c_worked_hours'), late_minutes: t('hr_reports_table.c_late_minutes'),
    overtime_hours: t('hr_reports_table.c_overtime_hours'),
}));
const values = computed(() => ({
    iqama: t('hr2_hr_employees_show.residence_permit_iqama'), passport: t('hr2_hr_employees_show.passport'), visa: t('hr2_hr_employees_show.visa'), exit_reentry_visa: t('hr2_hr_employees_show.exit_reentry_visa'),
    work_permit: t('hr2_hr_employees_show.work_permit'), contract: t('hr2_hr_employees_show.employment_contract'), medical_insurance: t('hr2_hr_employees_show.medical_insurance'),
    driving_license: t('hr2_hr_employees_show.driving_license'), certificate: t('hr2_hr_employees_show.certificate'), other: t('hr2_hr_employees_show.other'),
    id_expiry: t('hr_reports_table.v_id_expiry'), passport_expiry: t('hr_reports_table.v_passport_expiry'), loan: t('hr2_hr_loans.kind_loan'), salary_advance: t('hr2_hr_loans.kind_salary_advance'),
}));
const types = ['iqama', 'id_expiry', 'passport', 'passport_expiry', 'visa', 'exit_reentry_visa', 'work_permit', 'medical_insurance', 'contract', 'driving_license', 'certificate', 'other'];
const moneyCols = ['gross', 'overtime', 'deductions', 'gosi_employer', 'net', 'amount', 'repaid', 'remaining', 'installment'];
const dateCols = ['expiry_date', 'hire_date', 'date'];
const cell = (r, c) => {
    const v = r[c];
    if (v === null || v === undefined || v === '') return '—';
    if (moneyCols.includes(c)) return money(v);
    if (dateCols.includes(c)) return date(v);
    if (c === 'type' || c === 'kind') return values.value[v] || v;
    return v;
};
const totals = computed(() => Object.fromEntries(props.columns.filter((c) => moneyCols.includes(c)).map((c) => [c, props.rows.reduce((s, r) => s + Number(r[c] || 0), 0)])));
</script>

<template>
    <AppLayout>
        <Head :title="titles[report][0]" />
        <PageHeader :title="titles[report][0]" :subtitle="titles[report][1]" :crumbs="[{ label: $t('hr_reports_table.human_resources') }, { label: titles[report][0] }]">
            <template #actions>
                <DatePicker v-if="'month' in filters" v-model="filters.month" type="month" @change="reload" class="rounded-xl border-slate-200 text-xs" />
                <label v-if="'year' in filters" class="flex items-center gap-1 text-xs">{{ $t('hr_reports_table.year') }}<input v-model.number="filters.year" @change="reload" type="text" inputmode="decimal" data-num class="w-20 rounded-xl border-slate-200 text-xs font-mono" /></label>
                <label v-if="'days' in filters" class="flex items-center gap-1 text-xs">{{ $t('hr_reports_table.within_days') }}<input v-model.number="filters.days" @change="reload" type="text" inputmode="decimal" data-num class="w-20 rounded-xl border-slate-200 text-xs font-mono" /></label>
                <select v-if="'type' in filters" v-model="filters.type" @change="reload" class="rounded-xl border-slate-200 text-xs"><option value="">{{ $t('hr_reports_table.all_types') }}</option><option v-for="k in types" :key="k" :value="k">{{ values[k] }}</option></select>
                <input v-if="'search' in filters" v-model="filters.search" @keyup.enter="reload" :placeholder="$t('hr_reports_table.search')" class="rounded-xl border-slate-200 text-xs" />
                <a v-if="$can('hr.reports.export')" :href="route(name, { ...filters, export: 'csv' })" class="px-3 py-2 rounded-xl border border-slate-200 text-xs font-bold">{{ $t('hr_reports_table.export_csv') }}</a>
            </template>
        </PageHeader>

        <div class="bg-white border border-slate-200 rounded-2xl overflow-x-auto">
            <table class="w-full text-xs min-w-[640px]">
                <thead class="bg-slate-50 text-slate-500"><tr><th v-for="c in columns" :key="c" class="p-2 text-start">{{ labels[c] }}</th></tr></thead>
                <tbody class="divide-y divide-slate-100">
                    <tr v-for="(r, i) in rows" :key="i">
                        <td v-for="c in columns" :key="c" class="p-2" :class="[c === 'employee' || c === 'department' ? '' : 'font-mono', c === 'days_left' && Number(r[c]) < 0 ? 'text-rose-600 font-bold' : '']">{{ cell(r, c) }}</td>
                    </tr>
                    <tr v-if="!rows.length"><td :colspan="columns.length" class="p-6 text-center text-slate-400">{{ $t('ui.no_data') }}</td></tr>
                </tbody>
                <tfoot v-if="rows.length && Object.keys(totals).length" class="bg-slate-50 font-bold">
                    <tr><td v-for="(c, i) in columns" :key="c" class="p-2 font-mono">{{ c in totals ? money(totals[c]) : (i === 0 ? $t('hr_reports_table.total') : '') }}</td></tr>
                </tfoot>
            </table>
        </div>
    </AppLayout>
</template>
