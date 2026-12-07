<script setup>
import { reactive } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import Pagination from '@/Components/UI/Pagination.vue';
import DatePicker from '@/Components/UI/DatePicker.vue';
import { confirmAction } from '@/composables/useDialog';
import { date } from '@/utils/format';
import { useI18n } from 'vue-i18n';

const { t } = useI18n();
const props = defineProps({ month: String, status: String, requiresApproval: Boolean, records: Object, totals: Object });

// Minutes to pay for each day on this page: what was worked unless already decided otherwise.
const minutes = reactive(Object.fromEntries(props.records.data.map((r) => [r.id, r.overtime_approved_minutes ?? r.overtime_minutes])));
const hours = (m) => (Number(m || 0) / 60).toFixed(2);
const go = (params) => router.get(route('hr.overtime.index'), { month: props.month, status: props.status, ...params });
const decide = (rows) => router.post(route('hr.overtime.decide'), { rows }, { preserveScroll: true });
const savePage = () => decide(props.records.data.map((r) => ({ id: r.id, minutes: Math.max(0, Math.round(Number(minutes[r.id]) || 0)) })));
const approveMonth = async () => {
    if (await confirmAction(t('hr_overtime.approve_month_q'), { title: t('hr_overtime.approve_month'), confirmText: t('hr_overtime.approve_month') })) {
        router.post(route('hr.overtime.decide'), { all: true, month: props.month }, { preserveScroll: true });
    }
};
</script>

<template>
    <AppLayout>
        <Head :title="$t('hr_overtime.title')" />
        <PageHeader :title="$t('hr_overtime.title')" :subtitle="$t('hr_overtime.subtitle')" :crumbs="[{ label: $t('hr_overtime.human_resources') }, { label: $t('hr_overtime.attendance'), href: route('hr.attendance.index') }, { label: $t('hr_overtime.title') }]">
            <template #actions>
                <DatePicker :model-value="month" type="month" @update:model-value="(v) => v && go({ month: v.substring(0, 7) })" class="rounded-xl border-slate-200 text-xs" />
                <button v-if="$can('hr.payroll.approve') && totals.waiting" @click="approveMonth" class="px-3 py-2 rounded-xl bg-emerald-600 text-white text-xs font-bold">{{ $t('hr_overtime.approve_month') }}</button>
            </template>
        </PageHeader>

        <div v-if="!requiresApproval" class="mb-3 p-3 rounded-xl bg-amber-50 border border-amber-200 text-xs text-amber-800">{{ $t('hr_overtime.not_required_note') }}</div>
        <div class="flex flex-wrap items-center gap-3 mb-3 text-xs">
            <span class="px-3 py-1 rounded-lg bg-white border border-slate-200">{{ $t('hr_overtime.worked') }} <b class="font-mono">{{ hours(totals.worked) }}</b></span>
            <span class="px-3 py-1 rounded-lg bg-white border border-slate-200">{{ $t('hr_overtime.approved') }} <b class="font-mono text-emerald-700">{{ hours(totals.approved) }}</b></span>
            <span class="px-3 py-1 rounded-lg bg-white border border-slate-200">{{ $t('hr_overtime.waiting') }} <b class="font-mono text-amber-700">{{ hours(totals.waiting) }}</b></span>
            <span class="flex gap-1 ms-auto">
                <button v-for="s in ['waiting', 'decided', 'all']" :key="s" @click="go({ status: s })" class="px-3 py-1.5 rounded-xl font-bold" :class="status === s ? 'bg-indigo-600 text-white' : 'bg-white border border-slate-200 text-slate-600'">{{ { waiting: $t('hr_overtime.tab_waiting'), decided: $t('hr_overtime.tab_decided'), all: $t('hr_overtime.tab_all') }[s] }}</button>
            </span>
        </div>
        <p v-for="(m, k) in $page.props.errors" :key="k" class="text-xs text-rose-600 font-bold mb-2">{{ m }}</p>

        <div class="bg-white border border-slate-200 rounded-2xl overflow-hidden text-xs">
            <table class="w-full">
                <thead class="bg-slate-50 text-slate-500"><tr>
                    <th class="text-start px-3 py-2">{{ $t('hr_overtime.employee') }}</th><th class="px-3 py-2">{{ $t('hr_overtime.day') }}</th><th class="px-3 py-2">{{ $t('hr_overtime.in_out') }}</th>
                    <th class="px-3 py-2 text-end">{{ $t('hr_overtime.overtime_minutes') }}</th><th class="px-3 py-2 w-36">{{ $t('hr_overtime.minutes_to_pay') }}</th><th class="px-3 py-2">{{ $t('hr_overtime.state') }}</th>
                </tr></thead>
                <tbody>
                    <tr v-for="r in records.data" :key="r.id" class="border-t border-slate-100">
                        <td class="px-3 py-1.5">{{ r.employee?.name }} <span class="text-slate-400 font-mono">{{ r.employee?.employee_number }}</span></td>
                        <td class="px-3 py-1.5 text-center font-mono">{{ date(r.date) }}</td>
                        <td class="px-3 py-1.5 text-center font-mono">{{ (r.check_in || '').substring(0, 5) }} – {{ (r.check_out || '').substring(0, 5) }}</td>
                        <td class="px-3 py-1.5 text-end font-mono">{{ r.overtime_minutes }} <span class="text-slate-400">({{ hours(r.overtime_minutes) }})</span></td>
                        <td class="px-3 py-1.5"><input v-model.number="minutes[r.id]" type="text" inputmode="decimal" data-num :disabled="!$can('hr.payroll.approve')" class="w-full rounded-lg border-slate-200 text-xs font-mono" /></td>
                        <td class="px-3 py-1.5 text-center">
                            <span v-if="r.overtime_approved_minutes === null" class="text-amber-700 font-bold">{{ $t('hr_overtime.state_waiting') }}</span>
                            <span v-else-if="Number(r.overtime_approved_minutes) === 0" class="text-rose-600 font-bold">{{ $t('hr_overtime.state_refused') }}</span>
                            <span v-else class="text-emerald-700 font-bold">{{ $t('hr_overtime.state_approved') }}</span>
                        </td>
                    </tr>
                    <tr v-if="!records.data.length"><td colspan="6" class="py-8 text-center text-slate-400">{{ $t('ui.no_data') }}</td></tr>
                </tbody>
            </table>
            <Pagination :paginator="records" />
            <div v-if="$can('hr.payroll.approve') && records.data.length" class="p-3 flex items-center justify-between">
                <span class="text-slate-500">{{ $t('hr_overtime.save_hint') }}</span>
                <button @click="savePage" class="px-4 py-2 rounded-xl bg-indigo-600 text-white font-bold">{{ $t('hr_overtime.save_page') }}</button>
            </div>
        </div>
    </AppLayout>
</template>
