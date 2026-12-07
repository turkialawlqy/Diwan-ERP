<script setup>
import { ref } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { CheckIcon, PencilSquareIcon, TrashIcon, XMarkIcon } from '@heroicons/vue/24/outline';
import AppLayout from '@/Layouts/AppLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import { useI18n } from 'vue-i18n';

/** «بنود الصيانة»: the company's daily maintenance list — the default items plus whatever it adds. */
defineProps({ items: Array });
const { t } = useI18n();

const adder = useForm({ name: '' });
const add = () => adder.post(route('equipment.daily-maintenance.items.store'), { preserveScroll: true, onSuccess: () => adder.reset() });

// Renaming happens in the row itself.
const renaming = ref(null);
const rename = useForm({ name: '', is_active: true });
const startRename = (item) => { renaming.value = item.id; rename.clearErrors(); rename.name = item.name; rename.is_active = item.is_active; };
const saveRename = (item) => rename.put(route('equipment.daily-maintenance.items.update', item.id), { preserveScroll: true, onSuccess: () => { renaming.value = null; } });
const toggle = (item) => router.put(route('equipment.daily-maintenance.items.update', item.id), { name: item.name, is_active: !item.is_active }, { preserveScroll: true });
const remove = (item) => { if (window.confirm(t('eq_dm.confirm_delete_item', { name: item.name }))) router.delete(route('equipment.daily-maintenance.items.destroy', item.id), { preserveScroll: true }); };
</script>

<template>
    <AppLayout>
        <Head :title="$t('eq_dm.items_title')" />
        <PageHeader :title="$t('eq_dm.items_title')" :subtitle="$t('eq_dm.items_subtitle')" :crumbs="[{ label: $t('eq_dm.equipment_module'), href: route('equipment.index') }, { label: $t('eq_dm.title'), href: route('equipment.daily-maintenance.index') }, { label: $t('eq_dm.items_title') }]">
            <template #actions>
                <Link :href="route('equipment.daily-maintenance.report')" class="px-4 py-2 rounded-xl border border-slate-200 bg-white text-xs font-bold text-slate-700 hover:bg-slate-50">{{ $t('eq_dm.report_title') }}</Link>
            </template>
        </PageHeader>

        <form v-if="$can('equipment.daily_maintenance.create')" @submit.prevent="add" class="bg-white border border-slate-200 rounded-2xl p-4 mb-4 text-xs" data-dm-item-add>
            <label for="dm-item-name" class="block font-bold text-slate-700 mb-1">{{ $t('eq_dm.add_item') }}</label>
            <div class="flex flex-wrap gap-2">
                <input id="dm-item-name" v-model="adder.name" type="text" maxlength="120" required :placeholder="$t('eq_dm.item_placeholder')" class="flex-1 min-w-48 rounded-xl border-slate-200 text-xs" data-dm-item-name />
                <button type="submit" :disabled="adder.processing" class="px-5 py-2 rounded-xl bg-indigo-600 text-white font-bold disabled:opacity-50" data-dm-item-save>+ {{ $t('ui.add') }}</button>
            </div>
            <p v-if="adder.errors.name" class="text-rose-600 font-bold mt-1">{{ adder.errors.name }}</p>
        </form>

        <p v-if="$page.props.errors?.item" class="mb-3 px-4 py-2 rounded-xl bg-rose-50 border border-rose-100 text-rose-700 text-xs font-bold">{{ $page.props.errors.item }}</p>

        <div class="bg-white border border-slate-200 rounded-2xl overflow-x-auto text-xs" data-dm-item-list>
            <table class="w-full">
                <thead class="bg-slate-50 text-slate-500">
                    <tr>
                        <th class="px-3 py-2 text-start w-10">#</th>
                        <th class="px-3 py-2 text-start">{{ $t('eq_dm.item') }}</th>
                        <th class="px-3 py-2 text-start">{{ $t('ui.status') }}</th>
                        <th class="px-3 py-2 text-start">{{ $t('eq_dm.times_recorded') }}</th>
                        <th class="px-3 py-2"></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="(item, i) in items" :key="item.id" class="border-t border-slate-100" data-dm-item-row>
                        <td class="px-3 py-2 text-slate-400 font-mono">{{ i + 1 }}</td>
                        <td class="px-3 py-2">
                            <template v-if="renaming === item.id">
                                <input v-model="rename.name" type="text" maxlength="120" :aria-label="$t('eq_dm.item')" class="w-full rounded-lg border-slate-200 text-xs" @keydown.enter.prevent="saveRename(item)" />
                                <p v-if="rename.errors.name" class="text-rose-600 font-bold mt-1">{{ rename.errors.name }}</p>
                            </template>
                            <span v-else class="font-bold" :class="item.is_active ? 'text-slate-800' : 'text-slate-400 line-through'">{{ item.name }}</span>
                        </td>
                        <td class="px-3 py-2">
                            <span v-if="item.is_active" class="px-2 py-0.5 rounded-full bg-emerald-50 text-emerald-700 font-bold border border-emerald-100">{{ $t('eq_dm.active') }}</span>
                            <span v-else class="px-2 py-0.5 rounded-full bg-slate-100 text-slate-500 font-bold border border-slate-200">{{ $t('eq_dm.stopped') }}</span>
                        </td>
                        <td class="px-3 py-2 font-mono text-slate-600">{{ item.used }}</td>
                        <td class="px-3 py-2 text-end whitespace-nowrap">
                            <span class="inline-flex items-center gap-1">
                                <template v-if="renaming === item.id">
                                    <button type="button" @click="saveRename(item)" :disabled="rename.processing" class="p-1.5 rounded-lg text-emerald-600 hover:bg-emerald-50" :title="$t('ui.save')"><CheckIcon class="w-4 h-4" /></button>
                                    <button type="button" @click="renaming = null" class="p-1.5 rounded-lg text-slate-400 hover:bg-slate-100" :title="$t('ui.cancel')"><XMarkIcon class="w-4 h-4" /></button>
                                </template>
                                <template v-else>
                                    <button v-if="$can('equipment.daily_maintenance.edit')" type="button" @click="toggle(item)" class="px-2.5 py-1 rounded-lg bg-slate-100 text-slate-700 font-bold hover:bg-slate-200" data-dm-item-toggle>{{ item.is_active ? $t('eq_dm.stop') : $t('eq_dm.activate') }}</button>
                                    <button v-if="$can('equipment.daily_maintenance.edit')" type="button" @click="startRename(item)" class="p-1.5 rounded-lg text-slate-400 hover:text-indigo-600 hover:bg-indigo-50" :title="$t('ui.edit')"><PencilSquareIcon class="w-4 h-4" /></button>
                                    <button v-if="$can('equipment.daily_maintenance.delete') && !item.used" type="button" @click="remove(item)" class="p-1.5 rounded-lg text-slate-400 hover:text-rose-600 hover:bg-rose-50" :title="$t('ui.delete')"><TrashIcon class="w-4 h-4" /></button>
                                </template>
                            </span>
                        </td>
                    </tr>
                    <tr v-if="!items.length"><td colspan="5" class="px-4 py-8 text-center text-slate-400">{{ $t('eq_dm.no_items') }}</td></tr>
                </tbody>
            </table>
        </div>
        <p class="mt-3 text-xs text-slate-400">{{ $t('eq_dm.items_note') }}</p>
    </AppLayout>
</template>
