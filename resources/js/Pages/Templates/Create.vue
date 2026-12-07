<script setup>
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { useUnsavedGuard } from '@/composables/useUnsavedGuard';
import { Head, Link, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
const { t } = useI18n();

const props = defineProps({ reports: { type: Array, default: () => [] }, documentKinds: { type: Object, default: () => ({}) } });
const createForm = useForm({
    name: '',
    template_type: 'invoice',
});
useUnsavedGuard(createForm);
// Free-form templates exist for every printable document kind.
// The server lists every kind (new ones included); the ones named here keep their translated name.
const kinds = computed(() => ({ ...props.documentKinds, invoice: t('z_templates_create.sales_invoice'), quotation: t('z_templates_create.quotation'), sales_order: t('z_templates_create.sales_order'), credit_note: t('z_templates_create.credit_note_return'), debit_note: t('z_templates_create.debit_note'), receipt: t('z_templates_create.receipt_voucher'), payment: t('z_templates_create.supplier_payment_voucher'), expense: t('z_templates_create.payment_voucher_expense'), revenue: t('z_templates_create.receipt_voucher_revenue'), journal: t('z_templates_create.journal_entry'), purchase_invoice: t('z_templates_create.purchase_invoice'), purchase_order: t('z_templates_create.purchase_order') }));
const submitCreate = () => createForm.post(route('templates.store'));
</script>

<template>
    <AppLayout>
        <Head :title="$t('z_templates_create.new_print_template')" />
        <PageHeader :title="$t('z_templates_create.new_print_template')" :crumbs="[{ label: $t('z_templates_create.department') }, { label: $t('z_templates_create.print_templates'), href: route('templates.index') }, { label: $t('z_templates_create.new') }]" />

        <div class="bg-white border border-slate-200/80 rounded-2xl p-6">
            <form @submit.prevent="submitCreate" class="form-grid text-xs">
                            <div>
                                <label class="block font-medium text-slate-700 mb-1">{{ $t('z_templates_create.template_name') }}</label>
                                <input 
                                    v-model="createForm.name" 
                                    type="text" 
                                    required 
                                    :placeholder="$t('z_templates_create.example_the_modern_engineering_i')" 
                                    class="w-full px-3 py-2 bg-slate-50 border border-slate-200 rounded-xl"
                                />
                            </div>
            
                            <div>
                                <label class="block font-medium text-slate-700 mb-1" for="ff-kind">{{ $t('z_templates_create.document') }}</label>
                                <select id="ff-kind" v-model="createForm.template_type" class="w-full py-2 bg-slate-50 border border-slate-200 rounded-xl text-xs font-medium text-slate-800">
                                    <option v-for="(l, k) in kinds" :key="k" :value="k">{{ l }}</option>
                                    <optgroup v-if="reports.length" :label="$t('rtpl.reports')">
                                        <option v-for="r in reports" :key="r.key" :value="`report:${r.key}`">{{ r.title }}</option>
                                    </optgroup>
                                </select>
                                <p v-if="createForm.errors.template_type" class="text-rose-600 mt-1">{{ createForm.errors.template_type }}</p>
                                <p class="text-slate-400 mt-1">{{ $t('z_templates_create.starts_from_a_ready_design_where') }}</p>
                            </div>
            
                            <div class="flex items-center justify-end gap-2 pt-3 border-t border-slate-100">
                                <Link :href="route('templates.index')" class="px-4 py-2 border border-slate-200 rounded-xl text-slate-600 hover:bg-slate-50 font-medium">{{ $t('z_templates_create.cancel') }}</Link>
                                <button 
                                    type="submit" 
                                    :disabled="createForm.processing"
                                    class="px-5 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-xl font-bold flex items-center gap-1.5 disabled:opacity-50"
                                >
                                    <CheckIcon class="w-4 h-4 stroke-2" />
                                    <span>{{ $t('z_templates_create.create_and_open_the_designer') }}</span>
                                </button>
                            </div>
                        </form>
        </div>
    </AppLayout>
</template>
