<script setup>
import AttachmentsPanel from '@/Components/Documents/AttachmentsPanel.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import ShareDocument from '@/Components/Documents/ShareDocument.vue';
import { ref, computed } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import AppLayout from '../../../Layouts/AppLayout.vue';
import {
    PrinterIcon,
    ArrowRightIcon,
    ArrowDownTrayIcon,
    CheckCircleIcon,
    ShareIcon,
    ShieldCheckIcon,
    BuildingOffice2Icon,
    DocumentTextIcon,
    ArrowUturnLeftIcon,
    PaintBrushIcon,
    ChevronDownIcon,
    XMarkIcon,
    CheckIcon,
} from '@heroicons/vue/24/outline';
import { timeZone } from '@/utils/format';

const props = defineProps({
    invoice: Object,
    company: Object,
    template: Object,
    templates: Array,
    zatcaPhase: String,
    changeBlocker: { type: String, default: null },
});

const removeInvoice = () => {
    if (confirm(`حذف الفاتورة ${props.invoice.invoice_number}؟ يُعكس قيدها ويعود المخزون.`)) router.delete(route('sales.invoices.destroy', props.invoice.id));
};

const currentTemplateId = ref(props.template?.id || null);

const currentTemplate = computed(() => {
    return props.templates?.find(t => t.id === currentTemplateId.value) || props.template || {};
});

// The invoice always prints from the server PDF: the company's chosen design, or the built-in one when it has none.
const invoiceTemplates = computed(() => props.templates || []);
const freeformPdf = computed(() => route('documents.pdf', { type: 'invoice', id: props.invoice.id, ...(currentTemplate.value?.id ? { template: currentTemplate.value.id } : {}) }));

const showPrintModal = ref(false);

const switchTemplate = (id) => {
    currentTemplateId.value = Number(id);
};

const triggerPrint = () => window.open(freeformPdf.value, '_blank');

const printWithTemplate = (id) => {
    currentTemplateId.value = Number(id);
    showPrintModal.value = false;
    window.open(freeformPdf.value, '_blank');
};

const formatDateArabic = (dateStr) => {
    if (!dateStr) return '-';
    try {
        const d = new Date(dateStr);
        return d.toLocaleDateString('ar-SA-u-nu-latn', {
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
        <Head :title="`فاتورة رقم ${invoice.invoice_number}`" />

        <PageHeader :title="`فاتورة رقم ${invoice.invoice_number}`" :crumbs="[{ label: 'المبيعات' }, { label: 'الفواتير', href: route('sales.invoices.index') }, { label: invoice.invoice_number }]" />

        <div class="space-y-5 print:space-y-0 print:max-w-none print:w-full print:m-0 print:p-0">
            
            <!-- Top Action Ribbon (Hidden on Print) -->
            <div class="print:hidden flex flex-col md:flex-row md:items-center md:justify-between gap-4 bg-white p-4 rounded-2xl border border-slate-200/80 shadow-2xs">
                
                <!-- Invoice Info & Back button -->
                <div class="flex items-center gap-3 shrink-0">
                    <Link 
                        :href="route('sales.invoices.index')"
                        class="p-2 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-600 transition-colors"
                        title="العودة للفواتير"
                    >
                        <ArrowRightIcon class="w-4 h-4 rtl:rotate-180" />
                    </Link>
                    <div>
                        <h1 class="text-sm font-black text-slate-900 flex items-center gap-2 whitespace-nowrap">
                            <span>فاتورة ضريبية:</span>
                            <span class="font-mono text-indigo-600">{{ invoice.invoice_number }}</span>
                        </h1>
                        <p class="text-xs text-slate-400 whitespace-nowrap mt-0.5">
                            تاريخ الإصدار: {{ formatDateArabic(invoice.invoice_date) }}
                        </p>
                    </div>
                </div>

                <!-- Template Selector & Action Controls -->
                <div class="flex flex-wrap items-center md:justify-end gap-2.5 min-w-0">
                    
                    <!-- Template Selector Dropdown -->
                    <div class="flex items-center gap-1.5 bg-slate-50 border border-slate-200 px-3 py-1.5 rounded-xl">
                        <label class="text-xs font-bold text-slate-500 whitespace-nowrap">قالب الطباعة:</label>
                        <select 
                            :value="currentTemplate.id"
                            @change="switchTemplate($event.target.value)"
                            class="bg-transparent text-xs font-semibold text-slate-800 border-none py-0 ps-0 pe-7 focus:ring-0 cursor-pointer"
                        >
                            <option v-for="t in invoiceTemplates" :key="t.id" :value="t.id">
                                {{ t.name }} {{ t.is_default ? '★ (الافتراضي)' : '' }}
                            </option>
                        </select>
                    </div>

                    <!-- Customize in Designer Button -->
                    <Link 
                        v-if="currentTemplate?.id"
                        :href="route('templates.designer', currentTemplate.id)"
                        class="inline-flex items-center gap-1.5 px-3 py-2 rounded-xl bg-indigo-50 hover:bg-indigo-100 text-indigo-700 text-xs font-bold transition"
                        title="تخصيص هذا القالب في المصمم المرئي"
                    >
                        <PaintBrushIcon class="w-4 h-4 text-indigo-600 stroke-2" />
                        <span class="hidden sm:inline">تعديل القالب</span>
                    </Link>

                    <!-- Issue Credit Note / Return Button -->
                    <Link 
                        v-if="$canRoute('sales.returns.create')"
                        :href="route('sales.returns.create', { invoice_id: invoice.id })"
                        class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl border border-rose-200 bg-rose-50 text-rose-700 hover:bg-rose-100 font-bold text-xs transition"
                    >
                        <ArrowUturnLeftIcon class="w-4 h-4 stroke-2" />
                        <span class="hidden sm:inline">مرتجع</span>
                    </Link>

                    <Link
                        v-if="$canRoute('sales.recurring.store')"
                        :href="route('sales.recurring.index', { from_invoice: invoice.id })"
                        class="inline-flex items-center gap-1.5 px-3 py-2 rounded-xl border border-slate-200 bg-white text-xs font-bold text-slate-700 hover:bg-slate-50"
                        title="فوترة نفس البنود تلقائياً كل شهر / ربع / سنة"
                    >فاتورة دورية</Link>

                    <ShareDocument v-if="$can('sales.invoices.print')" type="invoice" :id="invoice.id" />
                    <Link v-if="!changeBlocker && $can('sales.invoices.edit')" :href="route('sales.invoices.edit', invoice.id)" class="px-3 py-2 rounded-xl border border-slate-200 bg-white text-xs font-bold text-slate-700" data-edit-invoice>تعديل</Link>
                    <button v-if="!changeBlocker && $can('sales.invoices.delete')" type="button" @click="removeInvoice" class="px-3 py-2 rounded-xl border border-rose-200 bg-white text-xs font-bold text-rose-600" data-delete-invoice>حذف</button>

                    <!-- Split / Quick Print Button with Dropdown Trigger -->
                    <div class="inline-flex rounded-xl shadow-xs">
                        <button 
                            @click="triggerPrint"
                            class="inline-flex items-center gap-2 px-4 py-2 rounded-s-xl bg-indigo-600 hover:bg-indigo-700 text-white font-bold text-xs transition"
                            title="طباعة بالقالب المحدد"
                        >
                            <PrinterIcon class="w-4 h-4 stroke-2" />
                            <span>طباعة الفاتورة</span>
                        </button>
                        <button 
                            @click="showPrintModal = true"
                            type="button"
                            class="inline-flex items-center px-2.5 py-2 rounded-e-xl bg-indigo-700 hover:bg-indigo-800 text-white border-s border-indigo-500/50 text-xs transition"
                            title="خيارات وتغيير القالب أثناء الطباعة"
                        >
                            <ChevronDownIcon class="w-4 h-4" />
                        </button>
                    </div>
                </div>
            </div>

            <div class="bg-white rounded-2xl border border-slate-200 shadow-sm overflow-hidden print:hidden">
                <iframe :src="freeformPdf" title="معاينة الفاتورة بالتصميم الحر" class="w-full" style="height: 1150px"></iframe>
            </div>



        </div>

        <!-- Print & Template Selection Modal (Hidden on Print) -->
        <div 
            v-if="showPrintModal"
            class="print:hidden fixed inset-0 z-50 bg-slate-900/40 backdrop-blur-xs flex items-center justify-center p-4 animate-in fade-in duration-150"
            @click.self="showPrintModal = false"
        >
            <div class="bg-white rounded-2xl border border-slate-200 p-6 max-w-lg w-full shadow-2xl space-y-5 animate-in zoom-in-95 duration-150">
                <!-- Modal Header -->
                <div class="flex items-center justify-between border-b border-slate-100 pb-3">
                    <div class="flex items-center gap-2.5">
                        <div class="w-9 h-9 rounded-xl bg-indigo-50 text-indigo-600 flex items-center justify-center">
                            <PrinterIcon class="w-5 h-5" />
                        </div>
                        <div>
                            <h3 class="font-bold text-slate-900 text-sm">خيارات وقوالب الطباعة</h3>
                            <p class="text-3xs text-slate-500">اختر القالب المطلوب لطباعة الفاتورة فورياً</p>
                        </div>
                    </div>
                    <button 
                        @click="showPrintModal = false" 
                        class="text-slate-400 hover:text-slate-600 p-1 rounded-lg hover:bg-slate-100 transition"
                    >
                        <XMarkIcon class="w-5 h-5" />
                    </button>
                </div>

                <!-- Template Choices Grid -->
                <div class="space-y-2.5 max-h-80 overflow-y-auto pr-1">
                    <div 
                        v-for="tmpl in invoiceTemplates" 
                        :key="tmpl.id"
                        @click="switchTemplate(tmpl.id)"
                        :class="[
                            Number(currentTemplateId) === Number(tmpl.id)
                                ? 'bg-indigo-50/80 border-indigo-400 ring-2 ring-indigo-200/80' 
                                : 'bg-slate-50/70 border-slate-200/80 hover:bg-slate-100/70',
                            'p-3 rounded-xl border flex items-center justify-between gap-3 cursor-pointer transition'
                        ]"
                    >
                        <div class="flex items-center gap-3">
                            <div 
                                class="w-3.5 h-10 rounded-full flex-shrink-0"
                                :style="{ backgroundColor: tmpl.primary_color || '#4F46E5' }"
                            ></div>
                            <div>
                                <div class="flex items-center gap-2">
                                    <span class="font-bold text-slate-900 text-xs">{{ tmpl.name }}</span>
                                    <span v-if="tmpl.is_default" class="text-3xs bg-emerald-100 text-emerald-800 font-bold px-2 py-0.5 rounded-full">
                                        افتراضي
                                    </span>
                                </div>
                                <span class="text-3xs text-slate-500 font-medium">
                                    {{ $t('rtpl.free_design') }}
                                </span>
                            </div>
                        </div>

                        <div class="flex items-center gap-2">
                            <button 
                                @click.stop="printWithTemplate(tmpl.id)"
                                type="button"
                                class="px-3 py-1.5 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg text-3xs font-bold shadow-2xs flex items-center gap-1 transition"
                                title="طباعة فورية بهذا القالب"
                            >
                                <PrinterIcon class="w-3.5 h-3.5" />
                                <span>طباعة الآن</span>
                            </button>
                        </div>
                    </div>
                </div>

                <!-- Modal Footer -->
                <div class="flex items-center justify-between pt-3 border-t border-slate-100 text-xs">
                    <Link 
                        :href="currentTemplateId ? route('templates.designer', currentTemplateId) : route('templates.create')"
                        class="text-indigo-600 hover:text-indigo-800 font-bold flex items-center gap-1 hover:underline"
                    >
                        <PaintBrushIcon class="w-4 h-4" />
                        <span>فتح القالب في المصمم المرئي</span>
                    </Link>

                    <div class="flex items-center gap-2">
                        <button 
                            @click="showPrintModal = false"
                            type="button" 
                            class="px-4 py-2 bg-slate-100 hover:bg-slate-200 text-slate-700 rounded-xl font-bold transition"
                        >
                            إلغاء
                        </button>
                        <button 
                            @click="printWithTemplate(currentTemplateId)"
                            type="button" 
                            class="px-5 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-xl font-bold shadow-xs flex items-center gap-1.5 transition"
                        >
                            <PrinterIcon class="w-4 h-4 stroke-2" />
                            <span>طباعة الفاتورة</span>
                        </button>
                    </div>
                </div>
            </div>
        </div>
        <AttachmentsPanel kind="invoice" :id="invoice.id" class="mt-4" />
    </AppLayout>
</template>

<style>
@media print {
    header, nav, aside, .print\:hidden {
        display: none !important;
    }
}
</style>
