<script setup>
import { vFloatMenu } from '@/directives/floatMenu';
import { useI18n } from 'vue-i18n';
import ImportButton from '@/Components/UI/ImportButton.vue';
import DatePicker from '@/Components/UI/DatePicker.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import { ref, watch } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import AppLayout from '../../../Layouts/AppLayout.vue';
import {
    PlusIcon,
    MagnifyingGlassIcon,
    ArrowPathIcon,
    HomeIcon,
    ChevronRightIcon,
    EllipsisVerticalIcon,
    EyeIcon,
    PrinterIcon,
    TrashIcon,
    PencilSquareIcon,
    CheckCircleIcon,
    ClockIcon,
    ExclamationCircleIcon,
    XMarkIcon,
    ChevronLeftIcon,
    FunnelIcon,
    DocumentTextIcon,
} from '@heroicons/vue/24/outline';
import { timeZone } from '@/utils/format';
const { t } = useI18n();

// Invoices of branches without government e-invoicing can be edited / deleted (the server checks the rest).
const changeable = (inv) => props.editableBranches.includes(inv.branch_id);
const removeInvoice = (inv) => {
    if (confirm(t('s_invoices.confirm_delete', { number: inv.invoice_number }))) router.delete(route('sales.invoices.destroy', inv.id), { preserveScroll: true });
};

const props = defineProps({
    editableBranches: { type: Array, default: () => [] },
    invoices: Object,
    filters: Object,
    stats: Object,
});

const isFilterOpen = ref(false);
const search = ref(props.filters?.search || '');
const status = ref(props.filters?.status || '');
const dateFrom = ref(props.filters?.date_from || '');
const dateTo = ref(props.filters?.date_to || '');
const activeMenu = ref(null);

const toggleMenu = (id) => {
    activeMenu.value = activeMenu.value === id ? null : id;
};

// Close dropdown when clicking outside
const closeMenu = () => {
    activeMenu.value = null;
};

const applyFilters = () => {
    router.get(route('sales.invoices.index'), {
        search: search.value || undefined,
        status: status.value || undefined,
        date_from: dateFrom.value || undefined,
        date_to: dateTo.value || undefined,
    }, { preserveState: true, replace: true });
};

const resetFilters = () => {
    search.value = '';
    status.value = '';
    dateFrom.value = '';
    dateTo.value = '';
    router.get(route('sales.invoices.index'), {}, { preserveState: true, replace: true });
};

const formatCurrency = (val) => {
    return Number(val || 0).toLocaleString('en-US', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    });
};

const formatDateArabic = (dateStr) => {
    if (!dateStr) return '-';
    try {
        const d = new Date(dateStr);
        return d.toLocaleDateString('ar-SA-u-nu-latn', {
            weekday: 'long',
            year: 'numeric',
            month: 'long',
            day: 'numeric',
            timeZone: timeZone()
        });
    } catch {
        return dateStr;
    }
};
</script>

<template>
    <AppLayout>
        <Head :title="$t('s_invoices.sales_invoices')" />

        <div class="space-y-5" @click="closeMenu">
            <!-- Top Breadcrumbs & Action Bar -->
            <PageHeader year-scoped :title="$t('s_invoices.invoices')" :crumbs="[{ label: 'المبيعات' }, { label: 'الفواتير' }]">
<template #actions>
<button 
                        @click="router.reload()" 
                        :title="$t('s_invoices.refresh_data')"
                        class="p-2.5 rounded-xl bg-white border border-slate-200/80 text-slate-500 hover:text-indigo-600 hover:border-indigo-200 hover:shadow-xs transition-all"
                    >
                        <ArrowPathIcon class="w-4 h-4" />
                    </button>
<button 
                        @click.stop="isFilterOpen = !isFilterOpen"
                        :class="[
                            'inline-flex items-center gap-2 px-4 py-2.5 rounded-xl font-medium text-xs sm:text-sm transition-all duration-150 shadow-xs border',
                            isFilterOpen 
                                ? 'bg-indigo-50 border-indigo-200 text-indigo-700' 
                                : 'bg-slate-100/90 border-slate-200 text-slate-700 hover:bg-slate-200/80'
                        ]"
                    >
                        <MagnifyingGlassIcon class="w-4 h-4 text-indigo-600" />
                        <span>{{ $t('s_invoices.search_and_filter') }}</span>
                    </button>

                    
                    <Link 
                        v-if="$canRoute('sales.invoices.create')"
                        :href="route('sales.invoices.create')"
                        class="inline-flex items-center gap-2 px-5 py-2.5 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white font-semibold text-xs sm:text-sm shadow-xs hover:shadow-indigo-500/20 transition-all duration-150"
                    >
                        <PlusIcon class="w-4 h-4 stroke-2" />
                        <span>{{ $t('s_invoices.add') }}</span>
                    </Link>
<ImportButton v-if="$can('sales.invoices.create')" type="sales_invoices" :title="$t('s_invoices.import_historical_invoices_from')" :hint="$t('s_invoices.posted_on_their_own_dates_with_n')" />
</template>
</PageHeader>

            <!-- Collapsible Search & Filter Panel -->
            <transition
                enter-active-class="transition duration-200 ease-out"
                enter-from-class="transform -translate-y-2 opacity-0"
                enter-to-class="transform translate-y-0 opacity-100"
                leave-active-class="transition duration-150 ease-in"
                leave-from-class="transform translate-y-0 opacity-100"
                leave-to-class="transform -translate-y-2 opacity-0"
            >
                <div v-if="isFilterOpen" class="bg-white rounded-2xl border border-indigo-100/80 p-5 shadow-sm space-y-4">
                    <div class="flex items-center justify-between pb-3 border-b border-slate-100">
                        <div class="flex items-center gap-2 text-slate-800 font-bold text-sm">
                            <FunnelIcon class="w-4 h-4 text-indigo-600" />
                            <span>{{ $t('s_invoices.advanced_invoice_filter') }}</span>
                        </div>
                        <button @click="isFilterOpen = false" class="text-slate-400 hover:text-slate-600">
                            <XMarkIcon class="w-4 h-4" />
                        </button>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                        <!-- Search Keyword -->
                        <div>
                            <label class="block text-xs font-semibold text-slate-600 mb-1.5">{{ $t('s_invoices.invoice_number_or_customer_name') }}</label>
                            <input 
                                v-model="search"
                                @keyup.enter="applyFilters"
                                type="text" 
                                :placeholder="$t('s_invoices.example_inv_26_1_or_a_company_na')"
                                class="w-full text-xs rounded-xl border border-slate-200 px-3 py-2.5 focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500"
                            />
                        </div>

                        <!-- Payment Status -->
                        <div>
                            <label class="block text-xs font-semibold text-slate-600 mb-1.5">{{ $t('s_invoices.payment_status') }}</label>
                            <select 
                                v-model="status"
                                class="w-full text-xs rounded-xl border border-slate-200 py-2.5 focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500"
                            >
                                <option value="">{{ $t('s_invoices.all_statuses') }}</option>
                                <option value="paid">{{ $t('s_invoices.paid') }}</option>
                                <option value="unpaid">{{ $t('s_invoices.unpaid') }}</option>
                                <option value="partially_paid">{{ $t('s_invoices.partially_paid') }}</option>
                            </select>
                        </div>

                        <!-- Date From -->
                        <div>
                            <label class="block text-xs font-semibold text-slate-600 mb-1.5">{{ $t('s_invoices.from_date') }}</label>
                            <DatePicker 
                                v-model="dateFrom" 
                                class="w-full text-xs rounded-xl border border-slate-200 px-3 py-2.5 focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500" />
                        </div>

                        <!-- Date To -->
                        <div>
                            <label class="block text-xs font-semibold text-slate-600 mb-1.5">{{ $t('s_invoices.to_date') }}</label>
                            <DatePicker 
                                v-model="dateTo" 
                                class="w-full text-xs rounded-xl border border-slate-200 px-3 py-2.5 focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500" />
                        </div>
                    </div>

                    <div class="flex items-center justify-end gap-2 pt-2">
                        <button 
                            @click="resetFilters" 
                            class="px-4 py-2 text-xs font-medium text-slate-600 hover:text-slate-800 rounded-xl hover:bg-slate-100 transition-colors"
                        >
                            {{ $t('s_invoices.reset') }}
                        </button>
                        <button 
                            @click="applyFilters" 
                            class="px-5 py-2 text-xs font-bold text-white bg-indigo-600 hover:bg-indigo-700 rounded-xl shadow-xs transition-colors"
                        >
                            {{ $t('s_invoices.apply_filter') }}
                        </button>
                    </div>
                </div>
            </transition>

            <!-- KPI Mini Summary Bar -->
            <div class="grid grid-cols-2 lg:grid-cols-4 gap-3 sm:gap-4">
                <div class="bg-white rounded-2xl p-4 border border-slate-200/80 shadow-2xs">
                    <p class="text-xs text-slate-400 font-medium mb-1">{{ $t('s_invoices.total_invoices') }}</p>
                    <p class="text-xl sm:text-2xl font-black text-slate-800">{{ stats?.total_count || 0 }}</p>
                </div>
                <div class="bg-white rounded-2xl p-4 border border-slate-200/80 shadow-2xs">
                    <p class="text-xs text-slate-400 font-medium mb-1">{{ $t('s_invoices.total_sales') }}</p>
                    <p class="text-xl sm:text-2xl font-black text-indigo-600">{{ formatCurrency(stats?.total_amount) }} <span class="text-xs font-normal text-slate-500">{{ $cur() }}</span></p>
                </div>
                <div class="bg-white rounded-2xl p-4 border border-slate-200/80 shadow-2xs">
                    <p class="text-xs text-slate-400 font-medium mb-1">{{ $t('s_invoices.amounts_collected') }}</p>
                    <p class="text-xl sm:text-2xl font-black text-emerald-600">{{ formatCurrency(stats?.paid_amount) }} <span class="text-xs font-normal text-slate-500">{{ $cur() }}</span></p>
                </div>
                <div class="bg-white rounded-2xl p-4 border border-slate-200/80 shadow-2xs">
                    <p class="text-xs text-slate-400 font-medium mb-1">{{ $t('s_invoices.remaining_receivables') }}</p>
                    <p class="text-xl sm:text-2xl font-black text-rose-500">{{ formatCurrency(stats?.unpaid_amount) }} <span class="text-xs font-normal text-slate-500">{{ $cur() }}</span></p>
                </div>
            </div>

            <!-- Invoices Table Container (Matching live design) -->
            <div class="bg-white rounded-2xl border border-slate-200/80 shadow-2xs overflow-hidden">
                <!-- relative: the sr-only header label is positioned against this box, so on phones the
                     table scrolls here instead of widening the page -->
                <div class="relative overflow-x-auto">
                    <table class="w-full text-right border-collapse">
                        <thead>
                            <tr class="border-b border-slate-100 bg-slate-50/50 text-slate-600 text-xs font-bold uppercase tracking-wider">
                                <th class="py-4 px-6 text-start">{{ $t('s_invoices.invoice') }}</th>
                                <th class="py-4 px-6 text-start">{{ $t('s_invoices.total') }}</th>
                                <th class="py-4 px-6 text-start">{{ $t('s_invoices.issue_date') }}</th>
                                <th class="py-4 px-6 text-center">{{ $t('s_invoices.status') }}</th>
                                <th class="py-4 px-6 text-center w-12">
                                    <span class="sr-only">{{ $t('s_invoices.actions') }}</span>
                                </th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 text-xs sm:text-sm">
                            <tr 
                                v-for="inv in invoices.data" 
                                :key="inv.id"
                                class="hover:bg-slate-50/70 transition-colors group"
                            >
                                <!-- Invoice Info (Number & Customer) -->
                                <td class="py-4 px-6">
                                    <div class="flex flex-col">
                                        <Link 
                                            :href="route('sales.invoices.show', inv.id)"
                                            class="font-black text-slate-800 hover:text-indigo-600 transition-colors inline-block"
                                        >
                                            {{ inv.invoice_number }}
                                        </Link>
                                        <span class="text-xs text-slate-400 font-medium mt-0.5">
                                            {{ inv.customer?.name || inv.customer?.company_name || $t('s_invoices.cash_customer') }}
                                        </span>
                                    </div>
                                </td>

                                <!-- Total Amount with SAR Symbol -->
                                <td class="py-4 px-6 whitespace-nowrap">
                                    <div class="flex items-center gap-1.5 font-bold text-slate-800">
                                        <span class="text-slate-400 font-semibold text-xs">﷼</span>
                                        <span>{{ formatCurrency(inv.total) }}</span>
                                    </div>
                                </td>

                                <!-- Issue Date -->
                                <td class="py-4 px-6 whitespace-nowrap text-slate-500 font-medium">
                                    {{ formatDateArabic(inv.invoice_date) }}
                                </td>

                                <!-- Status Badge -->
                                <td class="py-4 px-6 text-center whitespace-nowrap">
                                    <span 
                                        v-if="inv.payment_status === 'paid'"
                                        class="inline-flex items-center px-3 py-1 rounded-full text-xs font-bold bg-emerald-50 text-emerald-700 border border-emerald-200/80"
                                    >
                                        {{ $t('s_invoices.paid') }}
                                    </span>
                                    <span 
                                        v-else-if="inv.payment_status === 'partially_paid'"
                                        class="inline-flex items-center px-3 py-1 rounded-full text-xs font-bold bg-amber-50 text-amber-700 border border-amber-200/80"
                                    >
                                        {{ $t('s_invoices.partially_paid') }}
                                    </span>
                                    <span 
                                        v-else
                                        class="inline-flex items-center px-3 py-1 rounded-full text-xs font-bold bg-rose-50 text-rose-700 border border-rose-200/80"
                                    >
                                        {{ $t('s_invoices.unpaid') }}
                                    </span>
                                </td>

                                <!-- Actions Dropdown -->
                                <td class="py-4 px-6 text-center relative" @click.stop>
                                    <button 
                                        @click="toggleMenu(inv.id)"
                                        class="p-1.5 rounded-lg text-slate-400 hover:text-slate-700 hover:bg-slate-100 transition-colors"
                                        :title="$t('s_invoices.options')"
                                    >
                                        <EllipsisVerticalIcon class="w-5 h-5" />
                                    </button>

                                    <!-- Popover Menu -->
                                    <div 
                                        v-if="activeMenu === inv.id"
                                        v-float-menu class="fixed start-0 sm:start-auto end-6 top-12 w-44 bg-white rounded-xl shadow-lg border border-slate-100 py-1.5 z-30 animate-in fade-in zoom-in-95 duration-100 text-xs font-medium text-slate-700"
                                    >
                                        <Link 
                                            :href="route('sales.invoices.show', inv.id)"
                                            class="flex items-center gap-2 px-4 py-2 hover:bg-slate-50 hover:text-indigo-600 transition-colors"
                                        >
                                            <EyeIcon class="w-4 h-4 text-slate-400" />
                                            <span>{{ $t('s_invoices.view_invoice') }}</span>
                                        </Link>
                                        <a 
                                            :href="route('sales.invoices.print', inv.id)" target="_blank" rel="noopener"
                                            class="flex items-center gap-2 px-4 py-2 hover:bg-slate-50 hover:text-indigo-600 transition-colors"
                                        >
                                            <PrinterIcon class="w-4 h-4 text-slate-400" />
                                            <span>{{ $t('s_invoices.print_invoice') }}</span>
                                        </a>
                                        <Link v-if="changeable(inv) && $can('sales.invoices.edit')" :href="route('sales.invoices.edit', inv.id)" class="flex items-center gap-2 px-4 py-2 hover:bg-slate-50 hover:text-indigo-600 transition-colors" data-edit-invoice>
                                            <PencilSquareIcon class="w-4 h-4 text-slate-400" />
                                            <span>{{ $t('s_invoices.edit_invoice') }}</span>
                                        </Link>
                                        <button v-if="changeable(inv) && $can('sales.invoices.delete')" type="button" @click="removeInvoice(inv)" class="w-full flex items-center gap-2 px-4 py-2 hover:bg-rose-50 text-rose-600 transition-colors" data-delete-invoice>
                                            <TrashIcon class="w-4 h-4" />
                                            <span>{{ $t('s_invoices.delete_invoice') }}</span>
                                        </button>
                                    </div>
                                </td>
                            </tr>

                            <!-- Empty State -->
                            <tr v-if="!invoices.data || invoices.data.length === 0">
                                <td colspan="5" class="py-12 text-center text-slate-400">
                                    <div class="flex flex-col items-center justify-center gap-2">
                                        <DocumentTextIcon class="w-10 h-10 text-slate-300 stroke-1" />
                                        <p class="font-semibold text-slate-500">{{ $t('s_invoices.no_invoices_match_the_search') }}</p>
                                        <Link 
                                            v-if="$canRoute('sales.invoices.create')"
                                            :href="route('sales.invoices.create')"
                                            class="mt-2 text-xs font-bold text-indigo-600 hover:text-indigo-800"
                                        >
                                            {{ $t('s_invoices.create_the_first_invoice_now') }}
                                        </Link>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <!-- Live-Style Pagination Footer -->
                <div class="p-4 border-t border-slate-100 flex flex-col sm:flex-row items-center justify-between gap-4 text-xs text-slate-500 font-medium">
                    <div class="flex items-center gap-2">
                        <span>{{ $t('s_invoices.total_n', { n: invoices.total || 0 }) }}</span>
                        <span>{{ $t('s_invoices.per_page') }}</span>
                        <select 
                            :value="invoices.per_page"
                            @change="router.get(route('sales.invoices.index'), { per_page: $event.target.value }, { preserveState: true })"
                            class="text-xs rounded-lg border-slate-200 py-1 pe-6 ps-2 focus:ring-indigo-500 focus:border-indigo-500 bg-white"
                        >
                            <option value="10">10</option>
                            <option value="20">20</option>
                            <option value="50">50</option>
                        </select>
                    </div>

                    <!-- Page Navigation -->
                    <div class="flex items-center gap-2">
                        <span>{{ $t('s_invoices.page_of', { a: invoices.current_page, b: invoices.last_page || 1 }) }}</span>
                        <div class="flex items-center gap-1">
                            <Link 
                                v-if="invoices.prev_page_url" 
                                :href="invoices.prev_page_url"
                                class="p-1.5 rounded-lg border border-slate-200 hover:bg-slate-50 text-slate-600 transition-colors"
                            >
                                <ChevronRightIcon class="w-3.5 h-3.5 rtl:rotate-180" />
                            </Link>
                            <button 
                                v-else 
                                disabled 
                                class="p-1.5 rounded-lg border border-slate-100 text-slate-300 cursor-not-allowed"
                            >
                                <ChevronRightIcon class="w-3.5 h-3.5 rtl:rotate-180" />
                            </button>

                            <span class="w-7 h-7 rounded-lg bg-indigo-50 border border-indigo-200 text-indigo-700 font-bold flex items-center justify-center">
                                {{ invoices.current_page }}
                            </span>

                            <Link 
                                v-if="invoices.next_page_url" 
                                :href="invoices.next_page_url"
                                class="p-1.5 rounded-lg border border-slate-200 hover:bg-slate-50 text-slate-600 transition-colors"
                            >
                                <ChevronLeftIcon class="w-3.5 h-3.5 rtl:rotate-180" />
                            </Link>
                            <button 
                                v-else 
                                disabled 
                                class="p-1.5 rounded-lg border border-slate-100 text-slate-300 cursor-not-allowed"
                            >
                                <ChevronLeftIcon class="w-3.5 h-3.5 rtl:rotate-180" />
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
