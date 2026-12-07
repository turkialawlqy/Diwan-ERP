<script setup>
import DatePicker from '@/Components/UI/DatePicker.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import StatCard from '@/Components/UI/StatCard.vue';
import RowActions from '@/Components/UI/RowActions.vue';
import { today } from '@/utils/format';

/** «الصيانة اليومية للمعدات»: the day's sheet — every working equipment and the maintenance items done to it that day. */
defineProps({ date: String, rows: Array, counts: Object });

const changeDate = (value) => router.get(route('equipment.daily-maintenance.index'), { date: value }, { preserveState: false });
</script>

<template>
    <AppLayout>
        <Head :title="$t('eq_dm.title')" />
        <PageHeader :title="$t('eq_dm.title')" :subtitle="$t('eq_dm.subtitle')" :crumbs="[{ label: $t('eq_dm.equipment_module'), href: route('equipment.index') }, { label: $t('eq_dm.title') }]">
            <template #actions>
                <label class="text-xs font-bold text-slate-600 flex items-center gap-2">{{ $t('ui.date') }} <DatePicker :model-value="date" :max="today()" @change="changeDate($event.target.value)" class="rounded-xl border-slate-200 text-xs" /></label>
                <Link :href="route('equipment.daily-maintenance.report')" class="px-4 py-2 rounded-xl border border-slate-200 bg-white text-xs font-bold text-slate-700 hover:bg-slate-50" data-dm-report>{{ $t('eq_dm.report_title') }}</Link>
                <Link :href="route('equipment.daily-maintenance.items.index')" class="px-4 py-2 rounded-xl border border-slate-200 bg-white text-xs font-bold text-slate-700 hover:bg-slate-50" data-dm-items>{{ $t('eq_dm.items_title') }}</Link>
                <Link v-if="$can('equipment.daily_maintenance.create')" :href="route('equipment.daily-maintenance.create', { date })" class="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-indigo-600 text-white text-xs font-bold hover:bg-indigo-700" data-dm-new>+ {{ $t('eq_dm.new') }}</Link>
            </template>
        </PageHeader>

        <div class="grid grid-cols-3 gap-3 mb-4">
            <StatCard :label="$t('eq_dm.total')" :value="counts.total" />
            <StatCard :label="$t('eq_dm.done')" :value="counts.done" tone="emerald" />
            <StatCard :label="$t('eq_dm.missing')" :value="counts.missing" :tone="counts.missing ? 'amber' : 'emerald'" />
        </div>

        <div class="bg-white border border-slate-200 rounded-2xl overflow-x-auto text-xs" data-dm-sheet>
            <table class="w-full">
                <thead class="bg-slate-50 text-slate-500">
                    <tr>
                        <th class="px-3 py-2 text-start">{{ $t('eq_dm.equipment') }}</th>
                        <th class="px-3 py-2 text-start">{{ $t('eq_dm.items_done') }}</th>
                        <th class="px-3 py-2 text-start">{{ $t('eq_dm.technician') }}</th>
                        <th class="px-3 py-2 text-start">{{ $t('eq_dm.notes') }}</th>
                        <th class="px-3 py-2"></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="r in rows" :key="r.equipment.id" class="border-t border-slate-100 align-top" data-dm-row>
                        <td class="px-3 py-2 whitespace-nowrap"><Link :href="route('equipment.show', r.equipment.id)" class="font-bold text-slate-800 hover:text-indigo-700">{{ r.equipment.code }} — {{ r.equipment.name }}</Link></td>
                        <td class="px-3 py-2">
                            <span v-if="!r.record" class="px-2 py-0.5 rounded-full bg-amber-50 text-amber-700 font-bold border border-amber-100">{{ $t('eq_dm.not_recorded') }}</span>
                            <span v-else class="flex flex-wrap gap-1">
                                <span v-for="name in r.record.items" :key="name" class="px-2 py-0.5 rounded-full bg-emerald-50 text-emerald-700 font-bold border border-emerald-100">{{ name }}</span>
                            </span>
                        </td>
                        <td class="px-3 py-2 text-slate-600">{{ r.record?.technician || '' }}</td>
                        <td class="px-3 py-2 text-slate-500 max-w-xs truncate">{{ r.record?.notes || '' }}</td>
                        <td class="px-3 py-2 text-end whitespace-nowrap">
                            <Link v-if="!r.record && $can('equipment.daily_maintenance.create')" :href="route('equipment.daily-maintenance.create', { equipment_id: r.equipment.id, date })" class="px-3 py-1 rounded-lg bg-indigo-50 text-indigo-700 font-bold hover:bg-indigo-100" data-dm-do>{{ $t('eq_dm.record') }}</Link>
                            <RowActions v-else-if="r.record" :edit="$can('equipment.daily_maintenance.edit') ? route('equipment.daily-maintenance.edit', r.record.id) : null" :remove="$can('equipment.daily_maintenance.delete') ? route('equipment.daily-maintenance.destroy', r.record.id) : null" :confirm="$t('eq_dm.confirm_delete')" />
                        </td>
                    </tr>
                    <tr v-if="!rows.length"><td colspan="5" class="px-4 py-8 text-center text-slate-400">{{ $t('eq_dm.no_equipment') }}</td></tr>
                </tbody>
            </table>
        </div>
    </AppLayout>
</template>
