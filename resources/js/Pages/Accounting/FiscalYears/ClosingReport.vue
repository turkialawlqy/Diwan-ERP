<script setup>
import { computed } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import ExportButtons from '@/Components/UI/ExportButtons.vue';
import { amount, date } from '@/utils/format';

const props = defineProps({ year: Object, closings: Array, snapshot: Object });
const tied = computed(() => props.closings.every((c) => Math.abs(c.residual) < 0.01));
</script>

<template>
    <AppLayout>
        <Head :title="$t('a_years.report_title')" />
        <PageHeader :title="`${$t('a_years.report_title')} ${year.name}`" :subtitle="`${date(year.start_date)} → ${date(year.end_date)}`" :crumbs="[{ label: 'المحاسبة' }, { label: 'السنوات المالية', href: route('accounting.fiscal-years.index') }, { label: $t('a_years.closing_report') }]">
            <template #actions>
                <Link v-if="$can('accounting.controls.view')" :href="route('accounting.controls.show', { report: 'year-reconciliation', fiscal_year_id: year.id })" class="px-3 py-2 rounded-xl border border-slate-200 bg-white text-xs font-bold text-slate-600 hover:text-indigo-600 print:hidden">{{ $t('a_years.report_details') }}</Link>
                <ExportButtons report="year-closing" :params="{ fiscal_year_id: year.id }" permission="accounting.fiscal_years.view" :printable="true" />
            </template>
        </PageHeader>

        <p v-if="!closings.length" class="bg-white border border-slate-200 rounded-2xl p-8 text-center text-sm text-slate-400">{{ $t('a_years.report_none') }}</p>

        <template v-else>
            <div class="bg-white border border-slate-200 rounded-2xl overflow-hidden mb-4">
                <div class="overflow-x-auto">
                    <table class="w-full text-xs" data-closing-report-table>
                        <thead class="bg-slate-50 text-slate-500">
                            <tr>
                                <th class="text-start px-4 py-2">{{ $t('a_years.report_branch') }}</th>
                                <th class="text-start px-4 py-2">{{ $t('a_years.report_entry') }}</th>
                                <th class="text-end px-4 py-2">{{ $t('a_years.report_net') }}</th>
                                <th class="text-end px-4 py-2">{{ $t('a_years.report_residual') }}</th>
                                <th class="text-start px-4 py-2">{{ $t('a_years.report_closed_at') }}</th>
                                <th class="text-start px-4 py-2">{{ $t('a_years.report_closed_by') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="(c, i) in closings" :key="i" class="border-t border-slate-100">
                                <td class="px-4 py-2 font-bold">{{ c.branch }}</td>
                                <td class="px-4 py-2 font-mono">
                                    <Link v-if="c.entry_id && $can('accounting.journals.view')" :href="route('accounting.journals.show', c.entry_id)" class="text-indigo-600 hover:underline">{{ c.entry_number }}</Link>
                                    <span v-else>{{ c.entry_number ?? '—' }}</span>
                                </td>
                                <td class="px-4 py-2 text-end font-mono" :class="(c.net_result ?? 0) >= 0 ? 'text-emerald-700' : 'text-rose-700'">{{ c.net_result === null ? '—' : amount(c.net_result) }}</td>
                                <td class="px-4 py-2 text-end font-mono" :class="Math.abs(c.residual) < 0.01 ? 'text-slate-500' : 'text-rose-700 font-bold'">{{ amount(c.residual) }}</td>
                                <td class="px-4 py-2 font-mono" dir="ltr">{{ c.closed_at ?? '—' }}</td>
                                <td class="px-4 py-2">{{ c.closed_by ?? '—' }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="bg-white border border-slate-200 rounded-2xl p-4 text-xs space-y-2 font-bold" data-closing-report-checks>
                <p :class="tied ? 'text-emerald-700' : 'text-rose-700'">{{ tied ? $t('a_years.report_tied') : $t('a_years.report_not_tied') }}</p>
                <template v-if="snapshot.balances">
                    <p :class="snapshot.balance_differences ? 'text-rose-700' : 'text-emerald-700'">{{ snapshot.balance_differences ? $t('a_years.report_balances_diff', { n: snapshot.balance_differences }) : $t('a_years.report_balances_ok') }}</p>
                </template>
                <template v-if="snapshot.stock">
                    <p :class="snapshot.stock_differences ? 'text-rose-700' : 'text-emerald-700'">{{ snapshot.stock_differences ? $t('a_years.report_stock_diff', { n: snapshot.stock_differences }) : $t('a_years.report_stock_ok') }}</p>
                </template>
                <p v-if="!snapshot.balances" class="text-slate-500 font-normal">{{ $t('a_years.report_no_snapshot') }}</p>
            </div>
        </template>
    </AppLayout>
</template>
