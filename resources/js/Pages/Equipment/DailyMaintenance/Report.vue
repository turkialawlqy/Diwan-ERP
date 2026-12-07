<script setup>
import DatePicker from '@/Components/UI/DatePicker.vue';
import { reactive } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import ExportButtons from '@/Components/UI/ExportButtons.vue';
import SelectCreate from '@/Components/UI/SelectCreate.vue';
import { qty } from '@/utils/format';

/** «تقرير الصيانة اليومي للمعدات»: each equipment with its maintenance table — a row per day, a column per item. */
const props = defineProps({ filters: Object, equipment: Array, items: Array, groups: Array });

const f = reactive({ ...props.filters });
const go = () => router.get(route('equipment.daily-maintenance.report'), { ...f }, { preserveState: false });
const meter = (row) => [row.hours_reading, row.km_reading].filter((v) => v !== null && v !== undefined).map((v) => qty(v)).join(' / ');
</script>

<template>
    <AppLayout>
        <Head :title="$t('eq_dm.report_title')" />
        <PageHeader :title="$t('eq_dm.report_title')" :subtitle="$t('eq_dm.report_subtitle')" :crumbs="[{ label: $t('eq_dm.equipment_module'), href: route('equipment.index') }, { label: $t('eq_dm.title'), href: route('equipment.daily-maintenance.index') }, { label: $t('eq_dm.report_title') }]">
            <template #actions>
                <Link :href="route('equipment.daily-maintenance.items.index')" class="px-4 py-2 rounded-xl border border-slate-200 bg-white text-xs font-bold text-slate-700 hover:bg-slate-50 print:hidden" data-dm-items>{{ $t('eq_dm.items_title') }}</Link>
                <ExportButtons report="equipment-daily-maintenance" :params="{ from: filters.from, to: filters.to, equipment_id: filters.equipment_id }" permission="equipment.daily_maintenance.view" :printable="true" />
                <Link v-if="$can('equipment.daily_maintenance.create')" :href="route('equipment.daily-maintenance.create')" class="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-indigo-600 text-white text-xs font-bold hover:bg-indigo-700 print:hidden">+ {{ $t('eq_dm.new') }}</Link>
            </template>
        </PageHeader>

        <form @submit.prevent="go" class="bg-white border border-slate-200 rounded-2xl p-4 mb-4 text-xs flex flex-wrap items-end gap-3 print:hidden" data-dm-filters>
            <label class="block w-72"><span class="block font-bold text-slate-600 mb-1">{{ $t('eq_dm.equipment') }}</span>
                <SelectCreate v-model="f.equipment_id" :options="equipment" :label="(e) => `${e.code} — ${e.name}`" :empty-label="$t('eq_dm.all_equipment')" />
            </label>
            <label class="block"><span class="block font-bold text-slate-600 mb-1">{{ $t('ui.from') }}</span><DatePicker v-model="f.from" class="rounded-xl border-slate-200 text-xs" /></label>
            <label class="block"><span class="block font-bold text-slate-600 mb-1">{{ $t('ui.to') }}</span><DatePicker v-model="f.to" class="rounded-xl border-slate-200 text-xs" /></label>
            <button type="submit" class="px-5 py-2 rounded-xl bg-slate-800 text-white font-bold" data-dm-show>{{ $t('eq_dm.show') }}</button>
        </form>

        <p class="hidden print:block text-xs text-slate-600 mb-3">{{ $t('eq_dm.period', { from: filters.from, to: filters.to }) }}</p>

        <div v-if="!groups.length" class="bg-white border border-slate-200 rounded-2xl px-4 py-10 text-center text-xs text-slate-400">{{ $t('eq_dm.report_empty') }}</div>

        <section v-for="g in groups" :key="g.equipment.id" class="bg-white border border-slate-200 rounded-2xl mb-4 text-xs overflow-hidden break-inside-avoid" data-dm-group>
            <header class="px-4 py-3 border-b border-slate-100 flex flex-wrap items-center gap-x-4 gap-y-1">
                <h3 class="font-black text-slate-800 text-sm"><Link :href="route('equipment.show', g.equipment.id)" class="hover:text-indigo-700">{{ g.equipment.code }} — {{ g.equipment.name }}</Link></h3>
                <span v-if="g.equipment.category" class="text-slate-500">{{ g.equipment.category }}</span>
                <span v-if="g.equipment.plate_number" class="text-slate-500 font-mono">{{ g.equipment.plate_number }}</span>
                <span class="ms-auto text-slate-400">{{ $t('eq_dm.days_n', { n: g.rows.length }) }}</span>
            </header>
            <div class="overflow-x-auto">
                <table class="w-full">
                    <thead class="bg-slate-50 text-slate-500">
                        <tr>
                            <th class="px-3 py-2 text-start whitespace-nowrap">{{ $t('ui.date') }}</th>
                            <th v-for="item in items" :key="item.id" class="px-2 py-2 text-center font-bold min-w-16">{{ item.name }}</th>
                            <th class="px-3 py-2 text-start whitespace-nowrap">{{ $t('eq_dm.meter') }}</th>
                            <th class="px-3 py-2 text-start">{{ $t('eq_dm.technician') }}</th>
                            <th class="px-3 py-2 text-start">{{ $t('eq_dm.notes') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="row in g.rows" :key="row.id" class="border-t border-slate-100" data-dm-report-row>
                            <td class="px-3 py-2 font-mono whitespace-nowrap">
                                <Link v-if="$can('equipment.daily_maintenance.edit')" :href="route('equipment.daily-maintenance.edit', row.id)" class="text-indigo-700 hover:underline">{{ row.date }}</Link>
                                <span v-else>{{ row.date }}</span>
                            </td>
                            <td v-for="item in items" :key="item.id" class="px-2 py-2 text-center" :title="row.lines[item.id]?.notes || undefined">
                                <template v-if="row.lines[item.id]">
                                    <span class="text-emerald-600 font-black">✓</span>
                                    <span v-if="row.lines[item.id].quantity !== null" class="block font-mono text-slate-600">{{ qty(row.lines[item.id].quantity) }}</span>
                                    <span v-if="row.lines[item.id].notes" class="block text-slate-400">{{ row.lines[item.id].notes }}</span>
                                </template>
                                <span v-else class="text-slate-300">—</span>
                            </td>
                            <td class="px-3 py-2 font-mono text-slate-600 whitespace-nowrap">{{ meter(row) }}</td>
                            <td class="px-3 py-2 text-slate-600">{{ row.technician || '' }}</td>
                            <td class="px-3 py-2 text-slate-500">{{ row.notes || '' }}</td>
                        </tr>
                    </tbody>
                    <tfoot class="bg-slate-50 font-bold text-slate-700">
                        <tr class="border-t border-slate-200">
                            <td class="px-3 py-2">{{ $t('eq_dm.times') }}</td>
                            <td v-for="item in items" :key="item.id" class="px-2 py-2 text-center font-mono">{{ g.totals[item.id] || 0 }}</td>
                            <td colspan="3"></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </section>
    </AppLayout>
</template>
