<script setup>
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { useUnsavedGuard } from '@/composables/useUnsavedGuard';
import DatePicker from '@/Components/UI/DatePicker.vue';
import SelectCreate from '@/Components/UI/SelectCreate.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import Field from '@/Components/UI/Field.vue';
const { t } = useI18n();

const props = defineProps({ project: Object, managers: Array, warehouses: Array });
const p = props.project;
const form = useForm({ name: p.name, contract_number: p.contract_number || '', status: p.status, manager_id: p.manager_id || '', warehouse_id: p.warehouse_id || '', start_date: p.start_date?.substring(0, 10) || '', end_date: p.end_date?.substring(0, 10) || '', advance_percent: Number(p.advance_percent), retention_percent: Number(p.retention_percent), revenue_method: p.revenue_method || 'output', overrun_percent: Number(p.overrun_percent || 0), retention_first_percent: p.retention_first_percent ?? '', retention_period_days: p.retention_period_days ?? '', collection_days: p.collection_days ?? '', handover_date: p.handover_date?.substring(0, 10) || '', jv_partner: p.jv_partner || '', jv_share_percent: Number(p.jv_share_percent ?? 100), location: p.location || '', description: p.description || '' });
useUnsavedGuard(form);
const statuses = computed(() => ({ planning: t('projshow.st_planning'), active: t('projshow.st_active'), on_hold: t('projshow.st_on_hold'), completed: t('projshow.st_completed'), closed: t('projshow.st_closed') }));
const save = () => form.put(route('projects.update', p.id), { preserveScroll: true });
</script>

<template>
    <AppLayout own-errors>
        <Head :title="`${$t('projshow.edit')} ${project.code}`" />
        <PageHeader :title="`${$t('projshow.project_details')} — ${project.code}`" :subtitle="project.name" :crumbs="[{ label: $t('projshow.c_contracting') }, { label: $t('projshow.c_projects'), href: route('projects.index') }, { label: project.code, href: route('projects.show', project.id) }, { label: $t('projshow.edit') }]" />
        <form @submit.prevent="save" class="bg-white border border-slate-200 rounded-2xl p-5 space-y-4">
            <div class="grid grid-cols-1 md:grid-cols-4 gap-3">
                <Field :label="$t('projshow.name')" :error="form.errors.name" class="md:col-span-2"><input v-model="form.name" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
                <Field :label="$t('prj_projects_create.contract_number')" :error="form.errors.contract_number"><input v-model="form.contract_number" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
                <Field :label="$t('projshow.status')" :error="form.errors.status"><select v-model="form.status" class="w-full rounded-xl border-slate-200 text-xs"><option v-for="(label, key) in statuses" :key="key" :value="key">{{ label }}</option></select></Field>
                <Field :label="$t('prj_projects_create.project_manager')" :error="form.errors.manager_id"><SelectCreate v-model="form.manager_id" :options="managers" label="name" /></Field>
                <Field :label="$t('prj_projects_create.site_warehouse')" :error="form.errors.warehouse_id"><SelectCreate v-model="form.warehouse_id" :options="warehouses" entity="warehouse" label="name_ar" :placeholder="$t('prj_projects_create.default')" /></Field>
                <Field :label="$t('projshow.start')" :error="form.errors.start_date"><DatePicker v-model="form.start_date" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
                <Field :label="$t('projshow.expiry')" :error="form.errors.end_date"><DatePicker v-model="form.end_date" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
                <Field :label="$t('projshow.advance_recovery_2')" :error="form.errors.advance_percent"><input v-model.number="form.advance_percent" type="text" inputmode="decimal" data-num class="w-full rounded-xl border-slate-200 text-xs font-mono" /></Field>
                <Field :label="$t('projshow.retention_3')" :error="form.errors.retention_percent"><input v-model.number="form.retention_percent" type="text" inputmode="decimal" data-num class="w-full rounded-xl border-slate-200 text-xs font-mono" /></Field>
                <Field :label="$t('projshow.revenue_method')" :error="form.errors.revenue_method"><select v-model="form.revenue_method" data-revenue-method class="w-full rounded-xl border-slate-200 text-xs"><option value="output">{{ $t('projshow.method_output') }}</option><option value="cost">{{ $t('projshow.method_cost') }}</option></select></Field>
                <Field :label="$t('projshow.overrun_percent')"><input v-model="form.overrun_percent" type="text" inputmode="decimal" data-num class="w-full rounded-xl border-slate-200 text-xs font-mono" /></Field>
                <Field :label="$t('projshow.retention_first_percent')"><input v-model="form.retention_first_percent" type="text" inputmode="decimal" data-num class="w-full rounded-xl border-slate-200 text-xs font-mono" /></Field>
                <Field :label="$t('projshow.retention_period_days')"><input v-model="form.retention_period_days" type="text" inputmode="decimal" data-num class="w-full rounded-xl border-slate-200 text-xs font-mono" /></Field>
                <Field :label="$t('projshow.collection_days')"><input v-model="form.collection_days" type="text" inputmode="decimal" data-num :placeholder="$t('projshow.collection_days_hint')" class="w-full rounded-xl border-slate-200 text-xs font-mono" /></Field>
                <Field v-if="project.kind !== 'internal'" :label="$t('projshow.jv_share')" :hint="$t('projshow.jv_share_hint')" :error="form.errors.jv_share_percent"><input v-model="form.jv_share_percent" type="text" inputmode="decimal" data-num data-jv-share class="w-full rounded-xl border-slate-200 text-xs font-mono" /></Field>
                <Field v-if="project.kind !== 'internal' && Number(form.jv_share_percent) < 100" :label="$t('projshow.jv_partner')" :error="form.errors.jv_partner"><input v-model="form.jv_partner" data-jv-partner class="w-full rounded-xl border-slate-200 text-xs" /></Field>
                <Field :label="$t('projshow.handover_date')" :error="form.errors.handover_date"><DatePicker v-model="form.handover_date" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
                <Field :label="$t('projshow.location')" class="md:col-span-2"><input v-model="form.location" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
                <Field :label="$t('projshow.description')" class="md:col-span-4"><textarea v-model="form.description" rows="3" class="w-full rounded-xl border-slate-200 text-xs"></textarea></Field>
            </div>
            <div class="flex justify-end gap-2">
                <Link :href="route('projects.show', project.id)" class="px-5 py-2 rounded-xl border border-slate-200 text-xs font-bold">{{ $t('ui.cancel') }}</Link>
                <button type="submit" :disabled="form.processing" class="px-5 py-2 rounded-xl bg-indigo-600 text-white text-xs font-bold disabled:opacity-40">{{ $t('ui.save') }}</button>
            </div>
        </form>
    </AppLayout>
</template>
