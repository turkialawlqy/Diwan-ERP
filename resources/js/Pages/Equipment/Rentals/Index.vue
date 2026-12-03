<script setup>
import { useI18n } from 'vue-i18n';
import { ref, computed } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import Pagination from '@/Components/UI/Pagination.vue';
import { money, date } from '@/utils/format';
const { t } = useI18n();

const props = defineProps({ rentals: Object, filters: Object });
const bases = computed(() => ({ hourly: t('eq2_equipment_rentals_index.hour'), daily: t('eq2_equipment_rentals_index.day'), monthly: t('eq2_equipment_rentals_index.month') }));
const q = ref(props.filters.q || '');
const filter = (extra = {}) => router.get(route('equipment.rentals.index'), { ...props.filters, q: q.value || undefined, ...extra }, { preserveState: true, replace: true });
</script>

<template>
    <AppLayout>
        <Head :title="$t('eq2_equipment_rentals_index.equipment_rental_contracts')" />
        <PageHeader :title="$t('eq2_equipment_rentals_index.equipment_rental_contracts')" :subtitle="$t('eq2_equipment_rentals_index.rental_to_customers_with_a_tax_i')" :crumbs="[{ label: $t('eq2_equipment_rentals_index.equipment_2'), href: route('equipment.index') }, { label: $t('eq2_equipment_rentals_index.rental_contracts') }]">
            <template #actions>
                <Link v-if="$can('equipment.rentals.create')" :href="route('equipment.contracts.create')" class="px-4 py-2 rounded-xl bg-indigo-600 text-white text-xs font-bold">{{ $t('eq2_equipment_rentals_index.new_contract') }}</Link>
            </template>
        </PageHeader>

        <div class="flex flex-wrap gap-2 mb-3 text-xs">
            <select :value="filters.status || ''" @change="filter({ status: $event.target.value || undefined })" class="rounded-xl border-slate-200 text-xs" aria-label="الحالة"><option value="">{{ $t('eq2_equipment_rentals_index.all_statuses') }}</option><option value="active">{{ $t('eq2_equipment_rentals_index.active') }}</option><option value="closed">{{ $t('eq2_equipment_rentals_index.ended') }}</option></select>
            <select :value="filters.type || ''" @change="filter({ type: $event.target.value || undefined })" class="rounded-xl border-slate-200 text-xs" aria-label="النوع"><option value="">{{ $t('eq2_equipment_rentals_index.customers_and_projects') }}</option><option value="customer">{{ $t('eq2_equipment_rentals_index.rental_to_customers') }}</option><option value="project">{{ $t('eq2_equipment_rentals_index.internal_projects') }}</option></select>
            <form @submit.prevent="filter()"><input v-model="q" type="search" :placeholder="$t('eq2_equipment_rentals_index.contract_number_equipment_custom')" class="rounded-xl border-slate-200 text-xs w-56" /></form>
        </div>

        <div class="bg-white border border-slate-200 rounded-2xl overflow-x-auto text-xs">
            <table class="w-full">
                <thead class="bg-slate-50 text-slate-500"><tr><th class="px-3 py-2 text-start">{{ $t('eq2_equipment_rentals_index.contract') }}</th><th class="px-3 py-2 text-start">{{ $t('eq2_equipment_rentals_index.equipment') }}</th><th class="px-3 py-2 text-start">{{ $t('eq2_equipment_rentals_index.party') }}</th><th class="px-3 py-2 text-start">{{ $t('eq2_equipment_rentals_index.price') }}</th><th class="px-3 py-2 text-start">{{ $t('eq2_equipment_rentals_index.period') }}</th><th class="px-3 py-2 text-start">{{ $t('eq2_equipment_rentals_index.billed_until') }}</th><th class="px-3 py-2 text-start">{{ $t('eq2_equipment_rentals_index.status') }}</th></tr></thead>
                <tbody>
                    <tr v-for="r in rentals.data" :key="r.id" class="border-t border-slate-100 hover:bg-slate-50">
                        <td class="px-3 py-2"><Link :href="route('equipment.rentals.show', r.id)" class="text-indigo-700 font-mono font-bold">{{ r.number }}</Link><Link v-if="r.contract" :href="route('equipment.contracts.show', r.contract.id)" class="block text-[10px] text-slate-400 hover:text-indigo-600">{{ $t('eq_contract.part_of', { n: r.contract.number }) }}</Link></td>
                        <td class="px-3 py-2">{{ r.equipment?.code }} — {{ r.equipment?.name }}</td>
                        <td class="px-3 py-2"><span v-if="r.type === 'customer'">{{ r.customer?.name }}</span><span v-else class="text-sky-700">{{ $t('eq2_equipment_rentals_index.project_n_n', { n0: r.project?.code, n1: r.project?.name }) }}</span></td>
                        <td class="px-3 py-2 whitespace-nowrap">{{ money(r.rate) }} / {{ bases[r.billing_basis] }}<span v-if="r.min_hours_per_day" class="text-slate-400"> {{ $t('eq2_equipment_rentals_index.minimum_n_h_day', { n0: Number(r.min_hours_per_day) }) }}</span></td>
                        <td class="px-3 py-2 whitespace-nowrap">{{ date(r.start_date) }} — {{ r.end_date ? date(r.end_date) : $t('eq2_equipment_rentals_index.open') }}</td>
                        <td class="px-3 py-2">{{ r.billed_until ? date(r.billed_until) : '—' }}</td>
                        <td class="px-3 py-2"><span :class="['px-2 py-0.5 rounded-full font-bold', r.status === 'active' ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-500']">{{ r.status === 'active' ? $t('eq2_equipment_rentals_index.active') : $t('eq2_equipment_rentals_index.ended') }}</span></td>
                    </tr>
                    <tr v-if="!rentals.data.length"><td colspan="7" class="px-3 py-10 text-center text-slate-400">{{ $t('eq2_equipment_rentals_index.no_contracts') }}</td></tr>
                </tbody>
            </table>
        </div>
        <Pagination :paginator="rentals" />

    </AppLayout>
</template>
