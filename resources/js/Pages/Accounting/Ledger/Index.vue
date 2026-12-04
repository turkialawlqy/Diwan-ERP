<script setup>
import DatePicker from '@/Components/UI/DatePicker.vue';
import { reactive } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import SelectCreate from '@/Components/UI/SelectCreate.vue';
import Pagination from '@/Components/UI/Pagination.vue';
import StatCard from '@/Components/UI/StatCard.vue';
import ExportButtons from '@/Components/UI/ExportButtons.vue';
import { money, amount } from '@/utils/format';

const props = defineProps({
    accounts: Array,
    selectedAccount: Object,
    ledger: Object,
    costStatement: { type: Object, default: null },
    costCenters: Array,
    filters: Object,
});

const form = reactive({
    account_id: props.filters.account_id ?? '',
    start_date: props.filters.start_date,
    end_date: props.filters.end_date,
    cost_center_id: props.filters.cost_center_id ?? '',
    children: props.filters.children === false ? 0 : 1,
});

const apply = () => {
    const query = Object.fromEntries(Object.entries(form).filter(([, v]) => v !== '' && v !== null));
    router.get(route('accounting.ledger.index'), query, { preserveState: true });
};
</script>

<template>
    <AppLayout>
        <Head :title="$t('a_ledger.general_ledger')" />
        <PageHeader :title="$t('a_ledger.general_ledger_account_statement')" :subtitle="selectedAccount ? `${selectedAccount.code} - ${selectedAccount.name_ar}` : (costStatement ? `${$t('a_ledger.cost_statement')}: ${costStatement.center.code} - ${costStatement.center.name_ar}` : '')" :crumbs="[{ label: $t('a_ledger.accounting') }, { label: $t('a_ledger.general_ledger') }]">
            <template #actions><ExportButtons :printable="true" v-if="selectedAccount" report="ledger" :params="{ account_id: filters.account_id, start_date: filters.start_date, end_date: filters.end_date, cost_center_id: filters.cost_center_id }" permission="accounting.ledger.export" /><ExportButtons :printable="true" v-else-if="costStatement" report="cost-center-statement" :params="{ cost_center_id: filters.cost_center_id, start_date: filters.start_date, end_date: filters.end_date, children: form.children }" permission="accounting.ledger.export" /></template>
        </PageHeader>

        <form @submit.prevent="apply" class="print:hidden bg-white border border-slate-200 rounded-2xl p-4 grid grid-cols-1 md:grid-cols-6 gap-3 text-xs mb-4">
            <label class="md:col-span-2"><span class="block font-bold text-slate-600 mb-1">{{ $t('ui.account') }}</span>
                <SelectCreate v-model="form.account_id" :options="accounts" :label="(a) => `${a.code} - ${a.name_ar}`" :allow-empty="!!form.cost_center_id" :empty-label="$t('a_ledger.all_accounts')" :placeholder="$t('a_ledger.search_account')" data-ledger-account />
            </label>
            <label v-if="costCenters?.length"><span class="block font-bold text-slate-600 mb-1">{{ $t('a_ledger.cost_center') }}</span>
                <SelectCreate v-model="form.cost_center_id" :options="costCenters" :label="(c) => `${c.code} - ${c.name_ar}`" :empty-label="$t('a_ledger.all_centers')" />
            </label>
            <label><span class="block font-bold text-slate-600 mb-1">{{ $t('ui.from') }}</span><DatePicker v-model="form.start_date" class="w-full rounded-xl border-slate-200 text-xs" /></label>
            <label><span class="block font-bold text-slate-600 mb-1">{{ $t('ui.to') }}</span><DatePicker v-model="form.end_date" class="w-full rounded-xl border-slate-200 text-xs" /></label>
            <label v-if="form.cost_center_id && !form.account_id" class="flex items-end gap-2 pb-2 font-bold text-slate-600"><input v-model="form.children" type="checkbox" :true-value="1" :false-value="0" class="rounded border-slate-300" /> {{ $t('a_ledger.with_children') }}</label>
            <div class="flex items-end"><button type="submit" class="w-full rounded-xl bg-indigo-600 text-white font-bold py-2 hover:bg-indigo-700">{{ $t('ui.apply') }}</button></div>
        </form>

        <!-- A cost centre with no account: every account booked on it, debit and credit -->
        <template v-if="costStatement" >
            <div class="grid grid-cols-2 md:grid-cols-4 gap-3 mb-4" data-cost-statement>
                <StatCard :label="$t('a_ledger.opening_balance_2')" :value="amount(costStatement.opening)" />
                <StatCard :label="$t('a_ledger.total_debit')" :value="money(costStatement.period_debit)" tone="indigo" />
                <StatCard :label="$t('a_ledger.total_credit')" :value="money(costStatement.period_credit)" tone="amber" />
                <StatCard :label="$t('a_ledger.net_debit_credit')" :value="amount(costStatement.closing)" :tone="costStatement.closing < 0 ? 'rose' : 'emerald'" />
            </div>
            <p v-if="costStatement.center.with_children && costStatement.center.centers > 1" class="text-xs text-slate-500 mb-2">{{ $t('a_ledger.centers_n', { n: costStatement.center.centers }) }}</p>

            <h3 class="font-black text-slate-700 text-sm mb-2">{{ $t('a_ledger.by_account') }}</h3>
            <div class="bg-white border border-slate-200 rounded-2xl overflow-x-auto mb-4">
                <table class="w-full text-xs">
                    <thead class="bg-slate-50 text-slate-500"><tr><th class="text-start px-3 py-2">{{ $t('ui.account') }}</th><th class="text-end px-3 py-2">{{ $t('ui.debit') }}</th><th class="text-end px-3 py-2">{{ $t('ui.credit') }}</th><th class="text-end px-3 py-2">{{ $t('a_ledger.net_debit_credit') }}</th></tr></thead>
                    <tbody>
                        <tr v-for="a in costStatement.accounts" :key="a.id" class="border-t border-slate-100 hover:bg-slate-50/60">
                            <td class="px-3 py-2"><Link :href="route('accounting.ledger.index', { account_id: a.id, cost_center_id: filters.cost_center_id, start_date: filters.start_date, end_date: filters.end_date })" class="text-indigo-600 hover:underline"><span class="font-mono">{{ a.code }}</span> - {{ a.name_ar }}</Link></td>
                            <td class="px-3 py-2 text-end font-mono">{{ a.debit ? money(a.debit) : '' }}</td>
                            <td class="px-3 py-2 text-end font-mono">{{ a.credit ? money(a.credit) : '' }}</td>
                            <td class="px-3 py-2 text-end font-mono font-bold">{{ amount(a.net) }}</td>
                        </tr>
                        <tr v-if="!costStatement.accounts.length"><td colspan="4" class="py-8 text-center text-slate-400">{{ $t('a_ledger.no_transactions_in_this_period') }}</td></tr>
                        <tr v-else class="border-t-2 border-slate-200 bg-slate-50 font-black"><td class="px-3 py-2">{{ $t('a_ledger.total') }}</td><td class="px-3 py-2 text-end font-mono">{{ money(costStatement.period_debit) }}</td><td class="px-3 py-2 text-end font-mono">{{ money(costStatement.period_credit) }}</td><td class="px-3 py-2 text-end font-mono">{{ amount(costStatement.period_debit - costStatement.period_credit) }}</td></tr>
                    </tbody>
                </table>
            </div>

            <div class="bg-white border border-slate-200 rounded-2xl overflow-hidden">
                <div class="overflow-x-auto">
                    <table class="w-full text-xs">
                        <thead class="bg-slate-50 text-slate-500">
                            <tr>
                                <th class="text-start px-3 py-2">{{ $t('ui.date') }}</th>
                                <th class="text-start px-3 py-2">{{ $t('ui.account') }}</th>
                                <th class="text-start px-3 py-2">{{ $t('a_ledger.entry_number') }}</th>
                                <th class="text-start px-3 py-2">{{ $t('ui.description') }}</th>
                                <th class="text-end px-3 py-2">{{ $t('ui.debit') }}</th>
                                <th class="text-end px-3 py-2">{{ $t('ui.credit') }}</th>
                                <th class="text-end px-3 py-2">{{ $t('ui.balance') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="line in costStatement.lines.data" :key="line.id" class="border-t border-slate-100 hover:bg-slate-50/60">
                                <td class="px-3 py-2 font-mono text-slate-500">{{ line.date }}</td>
                                <td class="px-3 py-2 whitespace-nowrap"><span class="font-mono text-slate-500">{{ line.account_code }}</span> {{ line.account_name }}</td>
                                <td class="px-3 py-2"><Link :href="route('accounting.journals.show', line.journal_entry_id)" class="font-mono text-indigo-600 hover:underline">{{ line.entry_number }}</Link></td>
                                <td class="px-3 py-2 text-slate-700">{{ line.description || line.entry_description }}<span v-if="line.reference" class="text-slate-400"> · {{ line.reference }}</span>
                                    <span v-if="line.source" class="block text-[11px]">
                                        <a v-if="line.source.url" :href="line.source.url" class="text-emerald-700 hover:underline">{{ line.source.label }} ←</a>
                                        <span v-else class="text-slate-400">{{ line.source.label }}</span>
                                    </span></td>
                                <td class="px-3 py-2 text-end font-mono">{{ line.debit ? money(line.debit) : '' }}</td>
                                <td class="px-3 py-2 text-end font-mono">{{ line.credit ? money(line.credit) : '' }}</td>
                                <td class="px-3 py-2 text-end font-mono font-bold">{{ amount(line.balance) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <Pagination :paginator="costStatement.lines" />
            </div>
        </template>

        <template v-else-if="ledger">
            <div class="grid grid-cols-2 md:grid-cols-4 gap-3 mb-4">
                <StatCard :label="$t('a_ledger.opening_balance_2')" :value="amount(ledger.opening_balance)" />
                <StatCard :label="$t('a_ledger.total_debit')" :value="money(ledger.period_debit)" tone="indigo" />
                <StatCard :label="$t('a_ledger.total_credit')" :value="money(ledger.period_credit)" tone="amber" />
                <StatCard :label="$t('a_ledger.closing_balance')" :value="amount(ledger.closing_balance)" :tone="ledger.closing_balance < 0 ? 'rose' : 'emerald'" />
            </div>

            <div class="bg-white border border-slate-200 rounded-2xl overflow-hidden">
                <div class="overflow-x-auto">
                    <table class="w-full text-xs">
                        <thead class="bg-slate-50 text-slate-500">
                            <tr>
                                <th class="text-start px-3 py-2">{{ $t('ui.date') }}</th>
                                <th class="text-start px-3 py-2">{{ $t('a_ledger.entry_number') }}</th>
                                <th class="text-start px-3 py-2">{{ $t('ui.description') }}</th>
                                <th class="text-end px-3 py-2">{{ $t('ui.debit') }}</th>
                                <th class="text-end px-3 py-2">{{ $t('ui.credit') }}</th>
                                <th class="text-end px-3 py-2">{{ $t('ui.balance') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr class="bg-amber-50/50 text-slate-700 font-bold" v-if="ledger.lines.current_page === 1">
                                <td class="px-3 py-2" colspan="5">{{ $t('a_ledger.opening_balance') }}</td>
                                <td class="px-3 py-2 text-end font-mono">{{ amount(ledger.opening_balance) }}</td>
                            </tr>
                            <tr v-for="line in ledger.lines.data" :key="line.id" class="border-t border-slate-100 hover:bg-slate-50/60">
                                <td class="px-3 py-2 font-mono text-slate-500">{{ line.date }}</td>
                                <td class="px-3 py-2"><Link :href="route('accounting.journals.show', line.journal_entry_id)" class="font-mono text-indigo-600 hover:underline">{{ line.entry_number }}</Link></td>
                                <td class="px-3 py-2 text-slate-700">{{ line.description || line.entry_description }}<span v-if="line.reference" class="text-slate-400"> · {{ line.reference }}</span>
                                    <span v-if="line.source" class="block text-[11px]">
                                        <a v-if="line.source.url" :href="line.source.url" class="text-emerald-700 hover:underline" data-source-link>{{ line.source.label }} ←</a>
                                        <span v-else class="text-slate-400">{{ line.source.label }}</span>
                                    </span></td>
                                <td class="px-3 py-2 text-end font-mono">{{ line.debit ? money(line.debit) : '' }}</td>
                                <td class="px-3 py-2 text-end font-mono">{{ line.credit ? money(line.credit) : '' }}</td>
                                <td class="px-3 py-2 text-end font-mono font-bold">{{ amount(line.balance) }}</td>
                            </tr>
                            <tr v-if="!ledger.lines.data.length"><td colspan="6" class="py-10 text-center text-slate-400">{{ $t('a_ledger.no_transactions_in_this_period') }}</td></tr>
                        </tbody>
                    </table>
                </div>
                <Pagination :paginator="ledger.lines" />
            </div>
        </template>
    </AppLayout>
</template>
