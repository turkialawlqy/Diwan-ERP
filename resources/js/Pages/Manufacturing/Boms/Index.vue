<script setup>
import { useI18n } from 'vue-i18n';
import { ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import Pagination from '@/Components/UI/Pagination.vue';
import { PlusIcon, PencilSquareIcon, TrashIcon } from '@heroicons/vue/24/outline';
const { t } = useI18n();

const props = defineProps({ boms: Object, filters: Object });
const search = ref(props.filters?.search || '');
const go = () => router.get(route('manufacturing.boms.index'), { search: search.value || undefined }, { preserveState: true, replace: true });
const money = (v) => Number(v || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 4 });
const rollUp = () => confirm(t('mfg_manufacturing_boms_index.update_standard_costs_confirm')) && router.post(route('manufacturing.boms.standard-costs'), {}, { preserveScroll: true });
const remove = (b) => confirm(t('mfg_manufacturing_boms_index.delete_the_bill_of_materials_n', { n0: b.name })) && router.delete(route('manufacturing.boms.destroy', b.id), { preserveScroll: true });
</script>

<template>
    <AppLayout>
        <Head :title="$t('mfg_manufacturing_boms_index.bills_of_materials')" />
        <PageHeader :title="$t('mfg_manufacturing_boms_index.bills_of_materials_bom')" :subtitle="$t('mfg_manufacturing_boms_index.each_product_s_components_and_ve')" :crumbs="[{ label: $t('mfg_manufacturing_boms_index.manufacturing') }, { label: $t('mfg_manufacturing_boms_index.bills_of_materials') }]">
            <template #actions>
                <button v-if="$can('manufacturing.boms.edit')" type="button" @click="rollUp" class="px-4 py-2.5 rounded-xl bg-white border border-slate-200 hover:bg-slate-50 text-slate-700 text-xs font-bold">{{ $t('mfg_manufacturing_boms_index.update_standard_costs') }}</button>
                <Link v-if="$can('manufacturing.boms.create')" :href="route('manufacturing.boms.create')" class="px-4 py-2.5 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white text-xs font-bold inline-flex items-center gap-2"><PlusIcon class="w-4 h-4" /> {{ $t('mfg_manufacturing_boms_index.new_list') }}</Link>
            </template>
        </PageHeader>
        <div class="flex mb-4"><input v-model="search" @keyup.enter="go()" :placeholder="$t('mfg_manufacturing_boms_index.search_by_list_or_product')" class="ms-auto text-xs rounded-xl border-slate-200 w-64" /></div>
        <div class="bg-white border border-slate-200/80 rounded-2xl overflow-x-auto">
            <table class="w-full text-xs">
                <thead class="bg-slate-50 text-slate-500"><tr><th class="text-start px-4 py-3">{{ $t('mfg_manufacturing_boms_index.product') }}</th><th class="text-start px-4 py-3">{{ $t('mfg_manufacturing_boms_index.list') }}</th><th class="text-start px-4 py-3">{{ $t('mfg_manufacturing_boms_index.issue') }}</th><th class="text-start px-4 py-3">{{ $t('mfg_manufacturing_boms_index.components') }}</th><th class="text-start px-4 py-3">{{ $t('mfg_manufacturing_boms_index.output_quantity') }}</th><th class="text-start px-4 py-3">{{ $t('mfg_manufacturing_boms_index.unit_material_cost') }}</th><th class="px-4 py-3"></th></tr></thead>
                <tbody class="divide-y divide-slate-100">
                    <tr v-for="b in boms.data" :key="b.id" class="hover:bg-slate-50/60" :class="{ 'opacity-50': !b.is_active }">
                        <td class="px-4 py-3 font-bold text-slate-800">{{ b.product }}</td><td class="px-4 py-3">{{ b.name }}<span v-if="b.is_default" class="ms-2 text-3xs bg-emerald-50 text-emerald-700 rounded-full px-2 py-0.5 font-bold">{{ $t('mfg_manufacturing_boms_index.default') }}</span></td>
                        <td class="px-4 py-3 font-mono">{{ b.version }}</td><td class="px-4 py-3">{{ b.items_count }}</td><td class="px-4 py-3 font-mono">{{ b.output_quantity }}</td><td class="px-4 py-3 font-mono">{{ money(b.unit_cost) }}</td>
                        <td class="px-4 py-3 text-end whitespace-nowrap">
                            <Link v-if="$can('manufacturing.boms.edit')" :href="route('manufacturing.boms.edit', b.id)" class="inline-flex p-1.5 rounded-lg text-slate-500 hover:text-indigo-600 hover:bg-indigo-50"><PencilSquareIcon class="w-4 h-4" /></Link>
                            <button v-if="$can('manufacturing.boms.delete')" type="button" @click="remove(b)" class="inline-flex p-1.5 rounded-lg text-slate-500 hover:text-rose-600 hover:bg-rose-50"><TrashIcon class="w-4 h-4" /></button>
                        </td>
                    </tr>
                    <tr v-if="!boms.data.length"><td colspan="7" class="px-4 py-10 text-center text-slate-400">{{ $t('mfg_manufacturing_boms_index.no_bills_of_materials_yet') }}</td></tr>
                </tbody>
            </table>
            <Pagination :paginator="boms" />
        </div>
    </AppLayout>
</template>
