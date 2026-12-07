<script setup>
import { useI18n } from 'vue-i18n';
import PageHeader from '@/Components/UI/PageHeader.vue';
import { ref, computed } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import AppLayout from '../../Layouts/AppLayout.vue';
import {
    PrinterIcon,
    HomeIcon,
    ChevronRightIcon,
    DocumentTextIcon,
    PlusIcon,
    PaintBrushIcon,
    DocumentDuplicateIcon,
    TrashIcon,
    CheckIcon,
    XMarkIcon,
    StarIcon,
    EyeIcon,
    ArrowPathIcon,
} from '@heroicons/vue/24/outline';
import { StarIcon as StarSolidIcon } from '@heroicons/vue/24/solid';
const { t } = useI18n();

const props = defineProps({
    templates: Array,
    reports: { type: Array, default: () => [] },
    // Every document kind a template can be made for (kind => name), from the server.
    documentKinds: { type: Object, default: () => ({}) },
});
const resetReport = (r) => { if (confirm(t('rtpl.confirm_reset', { n: r.title }))) router.delete(route('templates.reports.reset', r.template_id)); };

// Free-form templates exist for every printable document kind.
const kinds = computed(() => ({ ...props.documentKinds, invoice: t('z_templates_index.sales_invoice'), quotation: t('z_templates_index.quotation'), sales_order: t('z_templates_index.sales_order'), credit_note: t('z_templates_index.credit_note_return'), debit_note: t('z_templates_index.debit_note'), receipt: t('z_templates_index.receipt_voucher'), payment: t('z_templates_index.supplier_payment_voucher'), expense: t('z_templates_index.payment_voucher_expense'), revenue: t('z_templates_index.receipt_voucher_revenue'), journal: t('z_templates_index.journal_entry'), purchase_invoice: t('z_templates_index.purchase_invoice'), purchase_order: t('z_templates_index.purchase_order') }));
const isFreeform = (t) => t.layout_data?.mode === 'freeform';

const duplicateTemplate = (template) => {
    router.post(route('templates.duplicate', template.id));
};

const setDefaultTemplate = (template) => {
    router.post(route('templates.default', template.id));
};

const deleteTemplate = (template) => {
    if (confirm(t('z_templates_index.are_you_sure_you_want_to_delete', { n0: template.name }))) {
        router.delete(route('templates.destroy', template.id));
    }
};

// Templates left by the retired quick designer keep their old type until they are opened (they become a free design then).
const legacyKinds = { invoice_a4: 'invoice', invoice_thermal_80mm: 'invoice', voucher: 'receipt' };
const getTypeName = (type) => kinds.value[legacyKinds[type] || type] || type;
const countOf = (...types) => (props.templates || []).filter((x) => types.includes(legacyKinds[x.template_type] || x.template_type)).length;

// One tab per module: its document templates, then its reports. A module with neither has no tab.
const kindModules = {
    sales: ['invoice', 'quotation', 'sales_order', 'credit_note', 'debit_note', 'delivery_note', 'receipt'],
    purchases: ['purchase_invoice', 'purchase_order', 'goods_receipt', 'purchase_return', 'payment'],
    accounting: ['journal', 'expense', 'revenue'],
    hr: ['payslip'],
    projects: ['billing', 'sub_certificate'],
    manufacturing: ['production_order'],
    pos: ['pos_receipt'],
};
const reportModules = {
    sales: ['sales-analysis', 'customer-statement', 'customer-balances', 'aging', 'tx-sales-invoices', 'tx-customer-payments'],
    purchases: ['purchases-analysis', 'supplier-statement', 'supplier-balances', 'tx-purchase-invoices', 'tx-supplier-payments'],
    inventory: ['summary-inventory', 'inventory-reconciliation'],
    projects: ['project-allocation'],
};
const reportPrefixes = { 'inv-': 'inventory', 'hr-': 'hr', 'projects-': 'projects', 'equipment-': 'equipment' };
const moduleOfKind = (type) => Object.keys(kindModules).find((m) => kindModules[m].includes(legacyKinds[type] || type)) || 'other';
const moduleOfReport = (key) => Object.keys(reportModules).find((m) => reportModules[m].includes(key))
    || reportPrefixes[Object.keys(reportPrefixes).find((p) => key.startsWith(p))] || 'accounting';
const tabLabels = computed(() => ({ sales: t('rtpl.tab_sales'), purchases: t('rtpl.tab_purchases'), accounting: t('rtpl.tab_accounting'), inventory: t('rtpl.tab_inventory'), hr: t('rtpl.tab_hr'),
    projects: t('rtpl.tab_projects'), equipment: t('rtpl.tab_equipment'), manufacturing: t('rtpl.tab_manufacturing'), pos: t('rtpl.tab_pos'), other: t('rtpl.tab_other') }));
const canReports = computed(() => props.reports.length > 0);
const tabs = computed(() => ['sales', 'purchases', 'accounting', 'inventory', 'hr', 'projects', 'equipment', 'manufacturing', 'pos', 'other']
    .map((m) => ({
        key: m,
        templates: (props.templates || []).filter((x) => moduleOfKind(x.template_type) === m),
        reports: props.reports.filter((r) => moduleOfReport(r.key) === m),
        // Documents still printing with the built-in design: listed so their design can be opened and edited.
        ready: Object.keys(props.documentKinds).filter((k) => moduleOfKind(k) === m && !countOf(k)),
    }))
    .filter((x) => x.templates.length || x.reports.length || x.ready.length));
const saved = typeof sessionStorage !== 'undefined' ? sessionStorage.getItem('templates.tab') : null;
const tab = ref(saved || null);
const current = computed(() => tabs.value.find((x) => x.key === tab.value) || tabs.value[0] || { key: null, templates: [], reports: [], ready: [] });
// Opening the design of a document that has none yet makes its template from the built-in design, then opens the designer.
const designKind = (kind) => router.post(route('templates.store'), { name: kinds.value[kind], template_type: kind });
const openTab = (key) => { tab.value = key; try { sessionStorage.setItem('templates.tab', key); } catch (e) { /* private mode */ } };
</script>

<template>
    <AppLayout>
        <Head :title="$t('z_templates_index.invoice_and_print_template_desig')" />

        <div class="space-y-5">
            <!-- Header Ribbon -->
            <PageHeader :title="$t('z_templates_index.print_templates')" :crumbs="[{ label: $t('z_templates_index.print_templates') }]">
<template #actions>
<button 
                        @click="router.reload()" 
                        :title="$t('z_templates_index.refresh_data')"
                        class="p-2.5 rounded-xl bg-white border border-slate-200/80 text-slate-500 hover:text-indigo-600 hover:border-indigo-200 hover:shadow-xs transition-all"
                    >
                        <ArrowPathIcon class="w-4 h-4" />
                    </button>
<Link v-if="$can('admin.templates.create')" :href="route('templates.create')" class="inline-flex items-center gap-2 px-5 py-2.5 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white font-semibold text-xs sm:text-sm shadow-xs hover:shadow-indigo-500/20 transition-all duration-150">
                        <PlusIcon class="w-4 h-4 stroke-2" />
                        <span>{{ $t('z_templates_index.create_a_new_template') }}</span>
                    </Link>
</template>
</PageHeader>

            <!-- KPI Mini Summary Bar -->
            <div class="grid grid-cols-2 lg:grid-cols-4 gap-3 sm:gap-4">
                <div class="bg-white rounded-2xl p-4 border border-slate-200/80 shadow-2xs">
                    <p class="text-xs text-slate-400 font-medium mb-1">{{ $t('z_templates_index.total_invoice_templates') }}</p>
                    <p class="text-xl sm:text-2xl font-black text-slate-800">{{ templates?.length || 0 }}</p>
                </div>
                <div class="bg-white rounded-2xl p-4 border border-slate-200/80 shadow-2xs">
                    <p class="text-xs text-slate-400 font-medium mb-1">{{ $t('z_templates_index.default_template') }}</p>
                    <p class="text-base sm:text-lg font-black text-emerald-600 truncate">{{ templates?.find(t => t.is_default)?.name || $t('z_templates_index.unassigned') }}</p>
                </div>
                <div class="bg-white rounded-2xl p-4 border border-slate-200/80 shadow-2xs">
                    <p class="text-xs text-slate-400 font-medium mb-1">{{ $t('rtpl.invoice_templates') }}</p>
                    <p class="text-xl sm:text-2xl font-black text-indigo-600">{{ countOf('invoice') }}</p>
                </div>
                <div class="bg-white rounded-2xl p-4 border border-slate-200/80 shadow-2xs">
                    <p class="text-xs text-slate-400 font-medium mb-1">{{ $t('rtpl.voucher_templates') }}</p>
                    <p class="text-xl sm:text-2xl font-black text-amber-600">{{ countOf('receipt', 'payment', 'expense', 'revenue') }}</p>
                </div>
            </div>

            <!-- Module tabs -->
            <div v-if="tabs.length > 1" class="flex flex-wrap gap-1.5 bg-white rounded-2xl border border-slate-200/80 p-1.5" data-template-tabs>
                <button v-for="x in tabs" :key="x.key" type="button" @click="openTab(x.key)" :data-template-tab="x.key"
                    :class="['inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl text-xs font-bold transition', current.key === x.key ? 'bg-indigo-600 text-white' : 'text-slate-600 hover:bg-slate-100']">
                    <span>{{ tabLabels[x.key] }}</span>
                    <span :class="['px-1.5 rounded-full text-xs', current.key === x.key ? 'bg-white/20' : 'bg-slate-100 text-slate-500']">{{ x.templates.length + (canReports && $can('admin.templates.edit') ? x.reports.length : 0) }}</span>
                </button>
            </div>

            <!-- Templates Grid -->
            <div v-if="current.templates.length" class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-5">
                <div 
                    v-for="tmpl in current.templates" 
                    :key="tmpl.id"
                    class="bg-white rounded-2xl border border-slate-200/80 shadow-2xs hover:shadow-md transition flex flex-col justify-between overflow-hidden group"
                >
                    <!-- Card Header Bar -->
                    <div 
                        class="h-2.5 w-full"
                        :style="{ backgroundColor: tmpl.primary_color || '#4F46E5' }"
                    ></div>

                    <div class="p-5 flex-1 flex flex-col justify-between space-y-4">
                        <div class="space-y-3">
                            <div class="flex items-start justify-between gap-2">
                                <div class="flex items-center gap-2.5">
                                    <div 
                                        class="w-10 h-10 rounded-xl flex items-center justify-center text-white font-bold"
                                        :style="{ backgroundColor: tmpl.primary_color || '#4F46E5' }"
                                    >
                                        <PrinterIcon class="w-5 h-5" />
                                    </div>
                                    <div>
                                        <h3 class="font-bold text-slate-900 text-sm group-hover:text-indigo-600 transition">
                                            {{ tmpl.name }}
                                        </h3>
                                        <span class="text-3xs text-slate-400 font-mono">{{ getTypeName(tmpl.template_type) }}</span>
                                    </div>
                                </div>

                                <span v-if="tmpl.is_default" class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-3xs font-bold bg-emerald-50 text-emerald-700 border border-emerald-200">
                                    <StarSolidIcon class="w-3 h-3 text-emerald-600" />
                                    {{ $t('z_templates_index.default') }}
                                </span>
                            </div>

                            <div v-if="isFreeform(tmpl)" class="bg-indigo-50/60 p-3 rounded-xl border border-indigo-100 text-3xs text-indigo-800 leading-5">
                                {{ $t('z_templates_index.free_design_n_elements_on_page_n', { n0: tmpl.layout_data?.freeform?.elements?.length || 0, n1: tmpl.layout_data?.freeform?.page?.size === 'custom' ? 'بمقاس مخصص' : tmpl.layout_data?.freeform?.page?.size }) }}
                                <template v-if="tmpl.is_default"> {{ $t('z_templates_index.used_when_printing_n', { n0: kinds[tmpl.template_type] }) }}</template>
                            </div>
                            <div v-else class="bg-amber-50 p-3 rounded-xl border border-amber-100 text-3xs text-amber-800 leading-5" data-legacy-template>{{ $t('rtpl.legacy_template') }}</div>
                        </div>

                        <!-- Card Actions -->
                        <div class="pt-4 border-t border-slate-100 flex items-center justify-between gap-2">
                            <Link 
                                :href="route('templates.designer', tmpl.id)"
                                class="flex-1 py-2 px-3 bg-indigo-50 hover:bg-indigo-600 hover:text-white text-indigo-700 rounded-xl text-xs font-bold transition flex items-center justify-center gap-1.5 text-center shadow-2xs"
                            >
                                <PaintBrushIcon class="w-4 h-4" />
                                <span>{{ $t('z_templates_index.visual_designer') }}</span>
                            </Link>

                            <button 
                                @click="duplicateTemplate(tmpl)"
                                type="button"
                                class="p-2 rounded-xl bg-slate-50 hover:bg-slate-100 text-slate-600 transition"
                                :title="$t('z_templates_index.duplicate_the_template')"
                            >
                                <DocumentDuplicateIcon class="w-4 h-4" />
                            </button>

                            <button 
                                v-if="!tmpl.is_default"
                                @click="setDefaultTemplate(tmpl)"
                                type="button"
                                class="p-2 rounded-xl bg-amber-50 hover:bg-amber-100 text-amber-700 transition"
                                :title="$t('z_templates_index.set_as_default')"
                            >
                                <StarIcon class="w-4 h-4" />
                            </button>

                            <button 
                                v-if="!tmpl.is_default"
                                @click="deleteTemplate(tmpl)"
                                type="button"
                                class="p-2 rounded-xl bg-rose-50 hover:bg-rose-100 text-rose-600 transition"
                                :title="$t('z_templates_index.delete_the_template')"
                            >
                                <TrashIcon class="w-4 h-4" />
                            </button>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Documents that print with the built-in design until the company edits it -->
            <section v-if="current.ready.length && $can('admin.templates.create')" data-ready-documents>
                <h2 class="text-sm font-black text-slate-800 mb-1">{{ $t('rtpl.ready_documents') }}</h2>
                <p class="text-xs text-slate-500 mb-3">{{ $t('rtpl.ready_documents_hint') }}</p>
                <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-3">
                    <div v-for="k in current.ready" :key="k" class="bg-white rounded-2xl border border-slate-200/80 p-4 flex items-center justify-between gap-3 text-xs" data-ready-document-card>
                        <div class="min-w-0">
                            <div class="font-bold text-slate-800 truncate">{{ kinds[k] }}</div>
                            <span class="inline-block mt-1 px-2 py-0.5 rounded-full font-bold bg-indigo-50 text-indigo-700 border border-indigo-100">{{ $t('rtpl.ready_design') }}</span>
                        </div>
                        <button type="button" @click="designKind(k)" class="px-3 py-1.5 rounded-xl bg-indigo-50 hover:bg-indigo-100 text-indigo-700 font-bold shrink-0" :data-design-document="k">{{ $t('rtpl.edit_design') }}</button>
                    </div>
                </div>
            </section>

            <!-- Reports: each report of the catalog, with its own print design (the standard print when it has none) -->
            <section v-if="current.reports.length && $can('admin.templates.edit')" data-report-templates>
                <h2 class="text-sm font-black text-slate-800 mb-1">{{ $t('rtpl.reports') }}</h2>
                <p class="text-xs text-slate-500 mb-3">{{ $t('rtpl.reports_hint') }}</p>
                <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-3">
                    <div v-for="r in current.reports" :key="r.key" class="bg-white rounded-2xl border border-slate-200/80 p-4 flex items-center justify-between gap-3 text-xs" data-report-template-card>
                        <div class="min-w-0">
                            <div class="font-bold text-slate-800 truncate">{{ r.title }}</div>
                            <span :class="['inline-block mt-1 px-2 py-0.5 rounded-full font-bold', r.edited ? 'bg-emerald-50 text-emerald-700 border border-emerald-100' : 'bg-indigo-50 text-indigo-700 border border-indigo-100']" :data-report-designed="r.edited ? 1 : 0">{{ r.edited ? $t('rtpl.custom') : $t('rtpl.built_in') }}</span>
                        </div>
                        <div class="flex items-center gap-1.5 shrink-0">
                            <Link :href="route('templates.reports.open', r.key)" class="px-3 py-1.5 rounded-xl bg-indigo-50 hover:bg-indigo-100 text-indigo-700 font-bold" :data-design-report="r.key">{{ $t('rtpl.edit_design') }}</Link>
                            <button v-if="r.edited && $can('admin.templates.delete')" type="button" @click="resetReport(r)" class="p-1.5 rounded-xl bg-rose-50 hover:bg-rose-100 text-rose-600" :title="$t('rtpl.reset')"><TrashIcon class="w-4 h-4" /></button>
                        </div>
                    </div>
                </div>
            </section>
        </div>
    </AppLayout>
</template>
