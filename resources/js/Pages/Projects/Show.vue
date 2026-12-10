<script setup>
import DatePicker from '@/Components/UI/DatePicker.vue';
import SelectCreate from '@/Components/UI/SelectCreate.vue';
import PartyPicker from '@/Components/Documents/PartyPicker.vue';
import { taxRate } from '@/utils/tax';
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';

const { t } = useI18n();
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import axios from 'axios';
import AppLayout from '@/Layouts/AppLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import Dialog from '@/Components/UI/Dialog.vue';
import Field from '@/Components/UI/Field.vue';
import StatCard from '@/Components/UI/StatCard.vue';
import StatusBadge from '@/Components/Documents/StatusBadge.vue';
import CancelDocument from '@/Components/CancelDocument.vue';
import BoqEditor from '@/Components/Projects/BoqEditor.vue';
import AttachmentsPanel from '@/Components/Documents/AttachmentsPanel.vue';
import { money, date, qty, today } from '@/utils/format';

const props = defineProps({ project: Object, summary: Object, wip: { type: Object, default: null }, boq: Array, billings: Array, variations: Array, claims: { type: Array, default: () => [] }, subcontracts: { type: Array, default: () => [] }, costs: { type: Array, default: () => [] }, costsTotal: { type: Number, default: 0 }, guarantees: { type: Array, default: () => [] }, advances: { type: Array, default: () => [] }, financeEvents: { type: Array, default: () => [] }, dailyReports: { type: Array, default: () => [] }, bankAccounts: Array, warehouses: Array, sections: { type: Object, default: () => ({}) }, budget: { type: Object, default: null }, schedule: { type: Object, default: null }, cashflow: { type: Object, default: null }, materialRequests: { type: Array, default: () => [] }, timesheets: { type: Array, default: () => [] }, timesheetHours: { type: Number, default: 0 }, employees: { type: Array, default: () => [] } });
const tab = ref('overview');
const tabs = computed(() => [['overview', t('projshow.tab_overview')], ['boq', t('projshow.tab_boq')], ['billings', t('projshow.tab_billings')], ['variations', t('projshow.tab_variations')], ['subcontracts', t('projshow.tab_subs')], ['costs', t('projshow.tab_costs')], ['materials', t('projshow.tab_materials')], ['schedule', t('projshow.tab_schedule')], ['cashflow', t('projshow.tab_cashflow')], ['budget', t('projshow.tab_budget')], ['timesheets', t('projshow.tab_timesheets')], ['guarantees', t('projshow.tab_guarantees')], ['daily', t('projshow.tab_daily')], ['documents', t('projshow.tab_documents')]].filter(([key]) => props.sections[key] !== false));
const guaranteeType = computed(() => ({ bid: t('prj_projects_guarantees.bid'), performance: t('prj_projects_guarantees.performance_final'), advance_payment: t('prj_projects_guarantees.advance_payment'), retention: t('prj_projects_guarantees.retention') }));
const guaranteeStatus = computed(() => ({ active: t('prj_projects_guarantees.valid'), released: t('prj_projects_guarantees.released'), expired: t('prj_projects_guarantees.expired'), liquidated: t('prj_projects_guarantees.liquidated') }));
const deleteProject = () => { if (confirm(t('projshow.delete_project_confirm', { code: props.project.code }))) router.delete(route('projects.destroy', props.project.id)); };
// Suppliers already on this project's subcontracts, so a chosen one shows its name before any search.
const knownSuppliers = computed(() => Object.values(Object.fromEntries((props.subcontracts || []).filter((x) => x.supplier).map((x) => [x.supplier.id, x.supplier]))));
const boqLabel = (b) => `${b.code} — ${b.description}`;
const categoryLabel = computed(() => ({ material: t('projshow.cat_material'), labour: t('projshow.cat_labour'), equipment: t('projshow.cat_equipment'), subcontract: t('projshow.cat_subcontract'), other: t('projshow.cat_other'), overhead: t('projshow.cat_overhead') }));
// Hours of the employees on the project for one day; the month's payroll charges their pay by them.
const timesheetForm = useForm({ date: today(), rows: [] });
const openTimesheet = () => { timesheetForm.reset(); timesheetForm.date = today(); timesheetForm.rows = [{ employee_id: null, hours: 8, boq_item_id: '' }]; timesheetForm.clearErrors(); dialog.value = 'timesheet'; };
const saveTimesheet = () => timesheetForm.transform((d) => ({ date: d.date, rows: d.rows.filter((r) => r.employee_id).map((r) => ({ employee_id: r.employee_id, hours: Number(r.hours) || 0, boq_item_id: r.boq_item_id || null })) })).post(route('projects.timesheets.store', props.project.id), opts);
const removeTimesheet = (r) => router.delete(route('projects.timesheets.destroy', [props.project.id, r.id]), { preserveScroll: true });
// Programme: the stages are edited in place and saved together.
const scheduleForm = useForm({ milestones: [] });
const editingSchedule = ref(false);
const day = (v) => (v ? String(v).substring(0, 10) : '');
// Folders of the project file, and the files of one of its documents (opened from that document's row).
const docCategories = computed(() => Object.fromEntries(['contract', 'drawings', 'specifications', 'correspondence', 'approvals', 'permits', 'handover', 'photos', 'other'].map((k) => [k, t(`projshow.doc_${k}`)])));
const filesTarget = ref(null);
const openFiles = (kind, id, title) => { filesTarget.value = { kind, id, title }; dialog.value = 'files'; };
const editSchedule = () => {
    scheduleForm.milestones = (props.schedule?.milestones || []).map((m) => ({ id: m.id, name: m.name, planned_start: day(m.planned_start), planned_end: day(m.planned_end), weight: Number(m.weight), actual_start: day(m.actual_start), actual_end: day(m.actual_end), progress_percent: Number(m.progress_percent), notes: m.notes || '' }));
    if (!scheduleForm.milestones.length) addMilestone();
    scheduleForm.clearErrors();
    editingSchedule.value = true;
};
const addMilestone = () => scheduleForm.milestones.push({ id: null, name: '', planned_start: day(props.project.start_date) || today(), planned_end: day(props.project.end_date) || today(), weight: 1, actual_start: '', actual_end: '', progress_percent: 0, notes: '' });
const saveSchedule = () => scheduleForm.transform((d) => ({ milestones: d.milestones.map((m) => ({ ...m, actual_start: m.actual_start || null, actual_end: m.actual_end || null })) })).put(route('projects.schedule.update', props.project.id), { preserveScroll: true, onSuccess: () => (editingSchedule.value = false) });
// S-curve: planned and actual progress (%) month by month, drawn as two lines.
const curve = computed(() => {
    const points = props.schedule?.points || [];
    if (points.length < 2) return null;
    const w = 640, h = 200, x = (i) => 30 + (i * (w - 40)) / (points.length - 1), y = (v) => h - 20 - (v * (h - 30)) / 100;
    const line = (key) => points.map((p, i) => (p[key] === null || p[key] === undefined ? null : `${x(i).toFixed(1)},${y(p[key]).toFixed(1)}`)).filter(Boolean).join(' ');
    const step = Math.max(1, Math.ceil(points.length / 12));
    return { w, h, planned: line('planned'), actual: line('actual'), labels: points.map((p, i) => ({ x: x(i), text: p.month, show: i % step === 0 })), grid: [0, 25, 50, 75, 100].map((v) => ({ y: y(v), v })) };
});
// Cash flow: a bar per month (net) and the running balance as a line, on one scale around zero.
const cashChart = computed(() => {
    const months = props.cashflow?.months || [];
    if (!months.length) return null;
    const w = 640, h = 220, top = 10, bottom = h - 20;
    const hi = Math.max(0, ...months.map((m) => Math.max(m.net, m.balance))), lo = Math.min(0, ...months.map((m) => Math.min(m.net, m.balance)));
    const span = hi - lo || 1, y = (v) => top + ((hi - v) * (bottom - top)) / span, slot = (w - 50) / months.length, x = (i) => 45 + i * slot;
    const step = Math.max(1, Math.ceil(months.length / 12));
    return {
        w, h, zero: y(0),
        bars: months.map((m, i) => ({ x: x(i) + slot * 0.15, width: slot * 0.7, y: Math.min(y(m.net), y(0)), height: Math.max(Math.abs(y(m.net) - y(0)), 0.5), up: m.net >= 0, future: m.future })),
        line: months.map((m, i) => `${(x(i) + slot / 2).toFixed(1)},${y(m.balance).toFixed(1)}`).join(' '),
        labels: months.map((m, i) => ({ x: x(i) + slot / 2, text: m.month, show: i % step === 0 })),
        ticks: [hi, 0, lo].filter((v, i, a) => a.indexOf(v) === i).map((v) => ({ y: y(v), text: Math.round(v).toLocaleString('en-US') })),
    };
});
// Bars of the programme on one time scale.
const gantt = computed(() => {
    const rows = props.schedule?.milestones || [];
    if (!rows.length) return [];
    const time = (v) => new Date(day(v)).getTime();
    const from = Math.min(...rows.map((m) => time(m.planned_start)), ...rows.filter((m) => m.actual_start).map((m) => time(m.actual_start)));
    const to = Math.max(...rows.map((m) => time(m.planned_end)), ...rows.filter((m) => m.actual_end).map((m) => time(m.actual_end)), from + 86400000);
    const pos = (a, b) => ({ insetInlineStart: `${((time(a) - from) / (to - from)) * 100}%`, width: `${Math.max(((time(b) - time(a) + 86400000) / (to - from)) * 100, 1)}%` });
    const now = new Date(today()).getTime();
    return rows.map((m) => ({ ...m, plannedBar: pos(m.planned_start, m.planned_end), actualBar: m.actual_start ? pos(m.actual_start, m.actual_end || today()) : null, late: !m.actual_end && time(m.planned_end) < now }));
});
const budgetCategories = ['material', 'labour', 'equipment', 'subcontract', 'overhead', 'other'];
// A budget revision starts from the figures in force (or from the open draft when editing it).
const budgetForm = useForm({ date: today(), notes: '', lines: [] });
const editingBudget = ref(null);
const openBudget = (draft = null) => {
    editingBudget.value = draft;
    const source = draft || props.budget?.revisions?.find((r) => r.status === 'approved');
    budgetForm.date = draft?.date?.substring(0, 10) || today();
    budgetForm.notes = draft?.notes || '';
    budgetForm.lines = budgetCategories.map((category) => ({ category, amount: Number(source?.lines?.find((l) => l.category === category)?.amount || 0) }));
    budgetForm.clearErrors();
    dialog.value = 'budget';
};
const budgetTotal = computed(() => budgetForm.lines.reduce((sum, l) => sum + Number(l.amount || 0), 0));
const saveBudget = () => (editingBudget.value ? budgetForm.put(route('projects.budgets.update', [props.project.id, editingBudget.value.id]), opts) : budgetForm.post(route('projects.budgets.store', props.project.id), opts));
const budgetAct = (r, action) => (action === 'destroy' ? router.delete(route('projects.budgets.destroy', [props.project.id, r.id]), { preserveScroll: true }) : router.post(route('projects.budgets.approve', [props.project.id, r.id]), {}, { preserveScroll: true }));
const statusLabel = computed(() => ({ planning: t('projshow.st_planning'), active: t('projshow.st_active'), on_hold: t('projshow.st_on_hold'), completed: t('projshow.st_completed'), closed: t('projshow.st_closed') }));
const dialog = ref(null);
// Retention releases of the client, and the advances / releases of each subcontract: listed so each can be cancelled.
const clientReleases = computed(() => props.financeEvents.filter((e) => e.kind === 'retention_release'));
const subEvents = (id) => props.financeEvents.filter((e) => e.subcontract_id === id);
const close = () => (dialog.value = null);
const opts = { preserveScroll: true, onSuccess: close };

// BOQ
const boqForm = useForm({ boq: props.boq.filter((b) => !b.variation_id).map((b) => ({ code: b.code, parent_code: props.boq.find((p) => p.id === b.parent_id)?.code || null, description: b.description, unit: b.unit, quantity: Number(b.quantity), unit_price: Number(b.unit_price), unit_cost: Number(b.unit_cost), is_group: b.is_group })) });
const saveBoq = () => boqForm.put(route('projects.boq.update', props.project.id), { preserveScroll: true });
const billable = computed(() => props.boq.filter((b) => !b.is_group && Number(b.quantity) > 0));

// Billing
const billingForm = useForm({ billing_date: today(), period_from: '', period_to: today(), notes: '', exchange_rate: '', materials_on_site: 0, is_final: false, deductions: [], lines: [] });
// Materials on site are carried from the last approved billing until they are built into the work.
const materialsBefore = computed(() => Number([...props.billings].filter((b) => b.status === 'approved').sort((a, b) => b.sequence - a.sequence)[0]?.materials_on_site || 0));
const overrun = computed(() => 1 + Number(props.project.overrun_percent || 0) / 100);
const editingBilling = ref(null);
const openBilling = () => { editingBilling.value = null; billingForm.reset(); billingForm.clearErrors(); billingForm.lines = billable.value.map((b) => ({ boq_item_id: b.id, code: b.code, description: b.description, contract: Number(b.quantity), billed: Number(b.billed_quantity), price: Number(b.unit_price), current_quantity: 0 })); billingForm.materials_on_site = materialsBefore.value; billingForm.is_final = false; billingForm.deductions = []; dialog.value = 'billing'; };
const billingValue = computed(() => billingForm.lines.reduce((s, l) => s + Number(l.current_quantity || 0) * l.price, 0) + Number(billingForm.materials_on_site || 0) - materialsBefore.value);
// A draft opens in the same dialog with its own quantities, deductions and dates, and is saved under its number.
const editBilling = (b) => {
    openBilling();
    editingBilling.value = b;
    const drafted = Object.fromEntries((b.items || []).map((i) => [i.boq_item_id, Number(i.current_quantity)]));
    billingForm.lines.forEach((l) => { l.current_quantity = drafted[l.boq_item_id] || 0; });
    Object.assign(billingForm, { billing_date: String(b.billing_date || '').slice(0, 10), period_from: String(b.period_from || '').slice(0, 10), period_to: String(b.period_to || '').slice(0, 10), notes: b.notes || '',
        exchange_rate: b.exchange_rate || '', materials_on_site: Number(b.materials_on_site || 0), is_final: !!b.is_final,
        deductions: (b.deduction_lines || []).map((d) => ({ kind: d.kind, description: d.description, amount: Number(d.amount) })) });
};
onMounted(() => {
    const draft = props.billings.find((b) => b.status === 'draft' && String(b.id) === new URLSearchParams(window.location.search).get('edit_billing'));
    if (draft) editBilling(draft);
});
const saveBilling = () => {
    const sending = billingForm.transform((d) => ({ ...d, deductions: d.deductions.filter((x) => Number(x.amount) > 0), lines: d.lines.filter((l) => Number(l.current_quantity) > 0).map(({ boq_item_id, current_quantity }) => ({ boq_item_id, current_quantity })) }));
    return editingBilling.value ? sending.put(route('projects.billings.update', [props.project.id, editingBilling.value.id])) : sending.post(route('projects.billings.store', props.project.id));
};

// Advance / retention
const advanceForm = useForm({ date: today(), amount: 0, payment_method: 'bank_transfer', bank_account_id: '', exchange_rate: '' });
const retentionForm = useForm({ date: today(), amount: props.summary.retention_open });

// Variations
const variationForm = useForm({ date: today(), description: '', amount: 0, cost_impact: 0, time_impact_days: 0, items: [] });
// With lines the order's value is their total: a quantity on a line of the contract (negative to omit), or a new line.
const variationPrice = (l) => (l.boq_item_id ? Number(props.boq.find((b) => b.id === l.boq_item_id)?.unit_price || 0) : Number(l.unit_price || 0));
const variationTotal = computed(() => variationForm.items.reduce((s, l) => s + Number(l.quantity || 0) * variationPrice(l), 0));
const saveVariation = () => variationForm.transform((d) => ({ ...d, amount: d.items.length ? variationTotal.value : d.amount, items: d.items.filter((l) => Number(l.quantity)).map((l) => ({ ...l, boq_item_id: l.boq_item_id || null })) })).post(route('projects.variations.store', props.project.id), { ...opts, onSuccess: () => { close(); variationForm.reset(); } });
const claimForm = useForm({ date: today(), title: '', details: '', amount: 0, time_days: 0 });
const decisionForm = useForm({ status: 'accepted', decided_on: today(), approved_amount: 0, approved_days: 0, decision_notes: '' });
const selectedClaim = ref(null);
const openDecision = (c) => { selectedClaim.value = c; decisionForm.status = 'accepted'; decisionForm.decided_on = today(); decisionForm.approved_amount = Number(c.amount); decisionForm.approved_days = Number(c.time_days); decisionForm.decision_notes = ''; decisionForm.clearErrors(); dialog.value = 'claimDecision'; };
const claimStatus = computed(() => ({ submitted: t('projshow.claim_submitted'), accepted: t('projshow.claim_accepted'), rejected: t('projshow.claim_rejected'), converted: t('projshow.claim_converted') }));
const variationAct = (v, action) => router.post(route(`projects.variations.${action}`, [props.project.id, v.id]), {}, { preserveScroll: true });

// Subcontracts
const subForm = useForm({ supplier_id: null, scope: '', contract_value: 0, retention_percent: 10, start_date: '', end_date: '' });
const selectedSub = ref(null);
const subAdvanceForm = useForm({ date: today(), amount: 0, payment_method: 'bank_transfer', bank_account_id: '' });
const releaseForm = useForm({ date: today(), amount: 0 });
// Revenue by progress: executed quantities per BOQ line and the WIP adjustment for a period end.
const progressForm = useForm({ lines: [] });
const wipForm = useForm({ date: today() });
const openProgress = () => { progressForm.lines = billable.value.map((b) => ({ boq_item_id: b.id, code: b.code, description: b.description, contract: Number(b.quantity), billed: Number(b.billed_quantity), executed_quantity: Number(b.executed_quantity || 0) })); dialog.value = 'progress'; };
const saveProgress = () => progressForm.transform((d) => ({ lines: d.lines.map(({ boq_item_id, executed_quantity }) => ({ boq_item_id, executed_quantity: Number(executed_quantity) || 0 })) })).put(route('projects.progress.update', props.project.id), opts);
const certifyForm = useForm({ date: today(), cumulative_value: 0, vat_rate: taxRate(), supplier_invoice_number: '', deductions: [] });
const deductionKinds = computed(() => ({ penalty: t('projshow.kind_penalty'), backcharge: t('projshow.kind_backcharge'), other: t('projshow.kind_other') }));
const deducted = computed(() => certifyForm.deductions.reduce((sum, d) => sum + Number(d.amount || 0), 0));
const certificateAct = (c, action) => (action === 'destroy' ? (window.confirm(t('projshow.delete_draft_confirm', { n: c.number })) && router.delete(route('projects.certificates.destroy', c.id), { preserveScroll: true })) : router.post(route('projects.certificates.approve', c.id), {}, { preserveScroll: true }));
const openSub = (s, kind) => { selectedSub.value = s; certifyForm.cumulative_value = Number(s.certified_to_date); certifyForm.deductions = []; certifyForm.clearErrors(); dialog.value = kind; };
// Subcontract after signing: corrections, addenda (the only way its value changes) and ending it.
const subEditForm = useForm({ scope: '', retention_percent: 0, start_date: '', end_date: '' });
const addendumForm = useForm({ date: today(), description: '', amount: 0, new_end_date: '' });
const endForm = useForm({ date: today(), reason: '', status: 'terminated' });
const openSubEdit = (s) => { Object.assign(subEditForm, { scope: s.scope, retention_percent: Number(s.retention_percent), start_date: s.start_date?.substring(0, 10) || '', end_date: s.end_date?.substring(0, 10) || '' }); openSub(s, 'subEdit'); };

// Costs
const costForm = useForm({ date: today(), category: 'labour', description: '', amount: 0, vat_amount: 0, paid_from: 'accrued', supplier_id: null, bank_account_id: '', reference: '', boq_item_id: '' });
const materialForm = useForm({ direction: 'issue', date: today(), warehouse_id: props.project.warehouse_id || '', reference: '', lines: [] });
const lookup = ref('');
const results = ref([]);
const searchProducts = async () => { results.value = lookup.value.length < 2 ? [] : (await axios.get(route('lookup.products'), { params: { q: lookup.value } })).data.data; };
const addMaterial = (p) => { materialForm.lines.push({ product_id: p.id, name: p.name_ar, quantity: 1, boq_item_id: '' }); results.value = []; lookup.value = ''; };

// Site material requests
const mrForm = useForm({ date: today(), required_date: '', notes: '', lines: [] });
const mrLookup = ref('');
const mrResults = ref([]);
const searchMr = async () => { mrResults.value = mrLookup.value.length < 2 ? [] : (await axios.get(route('lookup.products'), { params: { q: mrLookup.value } })).data.data; };
const addMrLine = (p) => { mrForm.lines.push({ product_id: p.id, name: p.name_ar, quantity: 1, boq_item_id: '' }); mrResults.value = []; mrLookup.value = ''; };
const saveMr = () => mrForm.transform((d) => ({ ...d, required_date: d.required_date || null, lines: d.lines.map(({ product_id, quantity, boq_item_id }) => ({ product_id, quantity, boq_item_id: boq_item_id || null })) }))
    .post(route('projects.material-requests.store', props.project.id), { preserveScroll: true, onSuccess: () => { close(); mrForm.reset(); mrForm.lines = []; } });
const mrStatus = computed(() => ({ pending: t('projshow.mr_pending'), approved: t('projshow.mr_approved'), rejected: t('projshow.mr_rejected'), fulfilled: t('projshow.mr_fulfilled'), closed: t('projshow.mr_closed') }));
const mrLeft = (i) => Math.max(0, Number(i.quantity) - Number(i.issued_quantity));
const mrShort = (r) => r.items.some((i) => Number(i.quantity) - Number(i.issued_quantity) - Number(i.ordered_quantity) > 0.0001);
const mrAct = (r, action, data = {}) => router.post(route(`projects.material-requests.${action}`, [props.project.id, r.id]), data, { preserveScroll: true });
const rejectMr = (r) => { const reason = window.prompt(t('projshow.mr_reject_reason')); if (reason) mrAct(r, 'decide', { decision: 'reject', reason }); };
const selectedMr = ref(null);
const mrIssueForm = useForm({ date: today(), warehouse_id: props.project.warehouse_id || '', lines: [] });
// Opens on what can go out now: what is left of each line, no more than the warehouse holds.
const openMrIssue = (r) => {
    selectedMr.value = r;
    mrIssueForm.clearErrors();
    mrIssueForm.lines = r.items.filter((i) => mrLeft(i) > 0).map((i) => ({ item_id: i.id, name: i.product?.name_ar, left: mrLeft(i), on_hand: i.on_hand, quantity: i.on_hand === null ? mrLeft(i) : Math.max(0, Math.min(mrLeft(i), Number(i.on_hand))) }));
    dialog.value = 'mrIssue';
};
const saveMrIssue = () => mrIssueForm.transform((d) => ({ date: d.date, warehouse_id: d.warehouse_id || null, lines: d.lines.map(({ item_id, quantity }) => ({ item_id, quantity })) }))
    .post(route('projects.material-requests.issue', [props.project.id, selectedMr.value.id]), { preserveScroll: true, onSuccess: () => close() });

// Daily report
const dailyForm = useForm({ date: today(), weather: '', manpower: 0, equipment: '', work_done: '', issues: '' });
</script>

<template>
    <AppLayout>
        <Head :title="project.name" />
        <PageHeader :title="`${project.code} — ${project.name}`" :subtitle="$t('projshow.subtitle_cc', { customer: project.customer?.name || $t('projshow.kind_internal'), status: statusLabel[project.status], cc: project.cost_center?.code })" :crumbs="[{ label: $t('projshow.c_contracting') }, { label: $t('projshow.c_projects'), href: route('projects.index') }, { label: project.code }]">
            <template #actions>
                <button v-if="$can('projects.finance.create') && project.kind !== 'internal'" @click="dialog = 'advance'" class="px-3 py-2 rounded-xl border border-slate-200 text-xs font-bold">{{ $t('projshow.advance_payment') }}</button>
                <button v-if="$can('projects.billings.create') && billable.length && project.kind !== 'internal'" @click="openBilling" class="px-3 py-2 rounded-xl bg-indigo-600 text-white text-xs font-bold">{{ $t('projshow.new_progress_billing') }}</button>
                <Link v-if="$can('projects.projects.edit')" :href="route('projects.edit', project.id)" class="px-3 py-2 rounded-xl border border-slate-200 text-xs font-bold" data-edit-project>{{ $t('projshow.edit') }}</Link>
                <button v-if="$can('projects.projects.delete')" type="button" @click="deleteProject" class="px-3 py-2 rounded-xl border border-rose-200 text-rose-600 text-xs font-bold" data-delete-project>{{ $t('projshow.delete_project') }}</button>
            </template>
        </PageHeader>

        <div class="grid grid-cols-2 md:grid-cols-4 gap-3 mb-4">
            <StatCard :label="$t('projshow.contract_value') + (summary.currency ? ` (${summary.currency})` : '')" :value="money(summary.contract_value)" />
            <StatCard v-if="summary.currency" :label="$t('projshow.contract_value')" :value="$t('projshow.in_base_at_rate', { amount: money(summary.contract_value_base), rate: summary.rate })" data-contract-base />
            <StatCard :label="$t('projshow.billed_completed_work')" :value="`${money(summary.billed_to_date)} (${summary.progress_percent}%)`" />
            <StatCard :label="$t('projshow.actual_estimated_cost')" :value="`${money(summary.actual_cost)} / ${money(summary.estimated_cost)}`" />
            <StatCard :label="$t('projshow.gross_profit')" :value="`${money(summary.gross_profit)}${summary.margin_percent !== null ? ` (${summary.margin_percent}%)` : ''}`" />
            <StatCard v-if="summary.jv_share < 100" :label="$t('projshow.our_share_card', { n: summary.jv_share, partner: summary.jv_partner })" :value="$t('projshow.our_share_value', { contract: money(summary.our_contract), profit: money(summary.our_gross_profit) })" data-jv-card />
        </div>

        <div class="flex flex-wrap gap-1 mb-3 border-b border-slate-200">
            <button v-for="[key, label] in tabs" :key="key" @click="tab = key" :class="tab === key ? 'border-indigo-600 text-indigo-700' : 'border-transparent text-slate-500'" class="px-3 py-2 text-xs font-bold border-b-2">{{ label }}</button>
        </div>

        <!-- Overview -->
        <div v-if="tab === 'overview'" class="grid grid-cols-1 md:grid-cols-3 gap-4 text-xs">
            <div class="bg-white border border-slate-200 rounded-2xl p-4 space-y-1.5">
                <h3 class="font-black text-slate-700 mb-2">{{ $t('projshow.contract') }}</h3>
                <div class="flex justify-between"><span>{{ $t('projshow.approved_variation_orders') }}</span><b class="font-mono">{{ money(summary.approved_variations) }}</b></div>
                <div class="flex justify-between"><span>{{ $t('projshow.remaining_to_bill') }}</span><b class="font-mono">{{ money(summary.remaining_to_bill) }}</b></div>
                <div class="flex justify-between"><span>{{ $t('projshow.expected_margin_per_boq') }}</span><b class="font-mono">{{ summary.projected_margin ?? '—' }}%</b></div>
                <div class="flex justify-between"><span>{{ $t('projshow.period') }}</span><b class="font-mono">{{ date(project.start_date) }} → {{ date(project.end_date) }}</b></div>
            </div>
            <div v-if="wip" class="bg-white border border-slate-200 rounded-2xl p-4 space-y-1.5" data-wip>
                <h3 class="font-black text-slate-700 mb-2">{{ $t('projshow.revenue_by_progress_wip') }}</h3>
                <div class="flex justify-between"><span>{{ wip.method === 'cost' ? $t('projshow.progress_by_cost') : $t('projshow.progress_bill_of_quantities') }}</span><b class="font-mono">{{ wip.percent }}%</b></div>
                <div v-if="wip.method === 'cost'" class="flex justify-between text-slate-500" data-cost-to-cost><span>{{ $t('projshow.cost_over_completion') }}</span><b class="font-mono">{{ money(wip.cost) }} / {{ money(wip.cost_at_completion) }}</b></div>
                <div class="flex justify-between"><span>{{ $t('projshow.earned_revenue') }}</span><b class="font-mono">{{ money(wip.earned) }}</b></div>
                <div class="flex justify-between"><span>{{ $t('projshow.approved_billed') }}</span><b class="font-mono">{{ money(wip.billed) }}</b></div>
                <div class="flex justify-between"><span>{{ wip.wip >= 0 ? $t('projshow.wip_asset') : $t('projshow.wip_liability') }}</span><b class="font-mono" :class="wip.wip >= 0 ? 'text-emerald-700' : 'text-rose-700'">{{ money(Math.abs(wip.wip)) }}</b></div>
                <template v-if="wip.expected_loss > 0 || wip.loss_held > 0">
                    <div class="flex justify-between text-rose-700" data-expected-loss><span>{{ $t('projshow.expected_loss') }}</span><b class="font-mono">{{ money(wip.expected_loss) }}</b></div>
                    <div class="flex justify-between"><span>{{ $t('projshow.loss_provision_held') }}</span><b class="font-mono">{{ money(wip.loss_held) }} <span class="text-slate-500 font-normal">/ {{ money(wip.loss_required) }}</span></b></div>
                </template>
                <div class="flex gap-2 pt-2">
                    <button v-if="$can('projects.boq.edit')" @click="openProgress" data-open-progress class="px-3 py-1.5 rounded-xl border border-slate-200 font-bold">{{ $t('projshow.update_progress') }}</button>
                    <button v-if="$can('projects.finance.approve')" @click="dialog = 'wip'" data-open-wip class="px-3 py-1.5 rounded-xl bg-indigo-600 text-white font-bold">{{ $t('projshow.post_wip_adjustment') }}</button>
                </div>
            </div>
            <div class="bg-white border border-slate-200 rounded-2xl p-4 space-y-1.5">
                <h3 class="font-black text-slate-700 mb-2">{{ $t('projshow.advance_and_retention') }}</h3>
                <div class="flex justify-between"><span>{{ $t('projshow.advance_received') }}</span><b class="font-mono">{{ money(project.advance_received) }}</b></div>
                <div class="flex justify-between"><span>{{ $t('projshow.advance_not_yet_recovered') }}</span><b class="font-mono">{{ money(summary.advance_open) }}</b></div>
                <div class="flex justify-between"><span>{{ $t('projshow.retention_held') }}</span><b class="font-mono">{{ money(summary.retention_open) }}</b></div>
                <div class="flex justify-between"><span>{{ $t('projshow.collected') }}</span><b class="font-mono">{{ money(summary.collected) }}</b></div>
                <div v-if="project.retention_first_percent !== null && project.retention_first_percent !== undefined" class="text-slate-500" data-retention-stages>{{ project.handover_date ? $t('projshow.retention_stages', { first: Number(project.retention_first_percent), date: date(project.handover_date), days: project.retention_period_days || 0 }) : $t('projshow.retention_stages_pending', { first: Number(project.retention_first_percent) }) }}</div>
                <button v-if="summary.retention_open > 0 && $can('projects.finance.approve')" @click="dialog = 'retention'" class="mt-2 text-indigo-600 font-bold">{{ $t('projshow.release_retention') }}</button>
                <div v-if="advances.length || clientReleases.length" class="border-t border-slate-100 pt-2 mt-2 space-y-1" data-finance-moves>
                    <div v-for="a in advances" :key="`a${a.id}`" class="flex items-center justify-between gap-2" :class="a.status === 'cancelled' ? 'text-slate-400 line-through' : ''">
                        <span>{{ $t('projshow.advance_payment') }} <span class="font-mono">{{ date(a.date) }}</span> <Link v-if="a.invoice" :href="route('sales.invoices.show', a.invoice.id)" class="text-indigo-600 font-mono">{{ a.invoice.invoice_number }}</Link></span>
                        <span class="flex items-center gap-2 no-underline"><b class="font-mono">{{ money(a.amount) }}</b><CancelDocument v-if="a.status === 'cancelled' || $can('projects.finance.approve')" :url="route('projects.advances.cancel', a.id)" :label="$t('projshow.advance_payment')" :status="a.status" /></span>
                    </div>
                    <div v-for="e in clientReleases" :key="`e${e.id}`" class="flex items-center justify-between gap-2" :class="e.status === 'cancelled' ? 'text-slate-400 line-through' : ''">
                        <span>{{ $t('projshow.release_retention') }} <span class="font-mono">{{ date(e.date) }}</span></span>
                        <span class="flex items-center gap-2"><b class="font-mono">{{ money(e.amount) }}</b><CancelDocument v-if="e.status === 'cancelled' || $can('projects.finance.approve')" :url="route('projects.finance-events.cancel', e.id)" :label="$t('projshow.release_retention')" :status="e.status" /></span>
                    </div>
                </div>
            </div>
            <div class="bg-white border border-slate-200 rounded-2xl p-4 space-y-1.5" data-forecast>
                <h3 class="font-black text-slate-700 mb-2">{{ $t('projshow.commitments_and_forecast') }}</h3>
                <div class="flex justify-between"><span>{{ $t('projshow.committed_orders', { n: summary.open_orders }) }}</span><b class="font-mono">{{ money(summary.committed_orders) }}</b></div>
                <div class="flex justify-between"><span>{{ $t('projshow.committed_subcontracts') }}</span><b class="font-mono">{{ money(summary.committed_subcontracts) }}</b></div>
                <div class="flex justify-between"><span>{{ $t('projshow.spent_to_date') }}</span><b class="font-mono">{{ money(summary.actual_cost) }}</b></div>
                <div class="flex justify-between border-t pt-1"><span>{{ $t('projshow.forecast_cost') }}</span><b class="font-mono">{{ money(summary.forecast_cost) }}</b></div>
                <div v-if="summary.budget_total > 0" class="flex justify-between"><span>{{ $t('projshow.approved_budget') }}</span><b class="font-mono">{{ money(summary.budget_total) }}</b></div>
                <div class="flex justify-between"><span>{{ $t('projshow.forecast_variance') }}</span><b class="font-mono" :class="summary.forecast_variance < 0 ? 'text-rose-600' : 'text-emerald-600'">{{ money(summary.forecast_variance) }}</b></div>
                <div class="flex justify-between"><span>{{ $t('projshow.forecast_profit') }}</span><b class="font-mono" :class="summary.forecast_profit < 0 ? 'text-rose-600' : ''">{{ money(summary.forecast_profit) }}<span v-if="summary.forecast_margin !== null"> ({{ summary.forecast_margin }}%)</span></b></div>
            </div>
            <div class="bg-white border border-slate-200 rounded-2xl p-4 space-y-1.5">
                <h3 class="font-black text-slate-700 mb-2">{{ $t('projshow.costs_by_type') }}</h3>
                <div v-for="(label, key) in categoryLabel" :key="key" class="flex justify-between"><span>{{ label }}</span><b class="font-mono">{{ money(summary.costs_by_category[key] || 0) }}</b></div>
                <div class="flex justify-between border-t pt-1"><span>{{ $t('projshow.cost_variance_estimate_actual') }}</span><b class="font-mono" :class="summary.cost_variance < 0 ? 'text-rose-600' : 'text-emerald-600'">{{ money(summary.cost_variance) }}</b></div>
            </div>
        </div>

        <!-- BOQ -->
        <div v-if="tab === 'boq'" class="bg-white border border-slate-200 rounded-2xl p-4">
            <template v-if="!billings.length && $can('projects.boq.edit')">
                <BoqEditor v-model="boqForm.boq" />
                <p v-for="(msg, key) in boqForm.errors" :key="key" class="text-xs text-rose-600">{{ msg }}</p>
                <div class="flex justify-end mt-3"><button @click="saveBoq" :disabled="boqForm.processing" class="px-4 py-2 rounded-xl bg-indigo-600 text-white text-xs font-bold">{{ $t('projshow.save_the_bill_of_quantities') }}</button></div>
            </template>
            <div class="overflow-x-auto" v-else><table class="w-full text-xs">
                <thead class="bg-slate-50 text-slate-500"><tr><th class="text-start px-3 py-2">{{ $t('projshow.code') }}</th><th class="text-start px-3 py-2">{{ $t('projshow.description') }}</th><th class="px-3 py-2">{{ $t('projshow.unit') }}</th><th class="px-3 py-2">{{ $t('projshow.quantity') }}</th><th class="px-3 py-2">{{ $t('projshow.executed') }}</th><th class="px-3 py-2">%</th><th class="px-3 py-2">{{ $t('projshow.billed_col') }}</th><th class="px-3 py-2 text-end">{{ $t('projshow.unit_price') }}</th><th class="px-3 py-2 text-end">{{ $t('projshow.value') }}</th><th v-if="sections.costs !== false" class="px-3 py-2 text-end">{{ $t('projshow.estimated_cost') }}</th><th v-if="sections.costs !== false" class="px-3 py-2 text-end">{{ $t('projshow.actual_cost') }}</th></tr></thead>
                <tbody>
                    <tr v-for="b in boq" :key="b.id" class="border-t border-slate-100" :class="b.is_group ? 'bg-slate-50 font-bold' : ''">
                        <td class="px-3 py-1.5 font-mono">{{ b.code }}</td><td class="px-3 py-1.5">{{ b.description }}</td>
                        <template v-if="!b.is_group">
                            <td class="px-3 py-1.5 text-center">{{ b.unit }}</td><td class="px-3 py-1.5 text-center font-mono">{{ qty(b.quantity) }}</td><td class="px-3 py-1.5 text-center font-mono">{{ qty(b.executed_quantity || 0) }}</td>
                            <td class="px-3 py-1.5 text-center font-mono">{{ Number(b.quantity) ? Math.round((b.executed_quantity || 0) / b.quantity * 100) : 0 }}%</td>
                            <td class="px-3 py-1.5 text-center font-mono">{{ qty(b.billed_quantity) }}</td>
                            <td class="px-3 py-1.5 text-end font-mono">{{ money(b.unit_price) }}</td><td class="px-3 py-1.5 text-end font-mono">{{ money(b.quantity * b.unit_price) }}</td>
                            <template v-if="sections.costs !== false"><td class="px-3 py-1.5 text-end font-mono">{{ money(b.quantity * b.unit_cost) }}</td><td class="px-3 py-1.5 text-end font-mono" :class="Number(b.actual_cost) > b.quantity * b.unit_cost + 0.005 ? 'text-rose-600 font-bold' : ''">{{ money(b.actual_cost || 0) }}</td></template>
                        </template>
                        <td v-else :colspan="sections.costs !== false ? 9 : 7"></td>
                    </tr>
                </tbody>
            </table></div>
        </div>

        <!-- Billings -->
        <div v-if="tab === 'billings'" class="bg-white border border-slate-200 rounded-2xl overflow-hidden">
            <table class="w-full text-xs">
                <thead class="bg-slate-50 text-slate-500"><tr><th class="text-start px-3 py-2">{{ $t('projshow.billing') }}</th><th class="px-3 py-2">{{ $t('projshow.date') }}</th><th class="px-3 py-2 text-end">{{ $t('projshow.period_works') }}</th><th class="px-3 py-2 text-end">{{ $t('projshow.advance_recovery') }}</th><th class="px-3 py-2 text-end">{{ $t('projshow.retention') }}</th><th class="px-3 py-2 text-end">{{ $t('projshow.tax') }}</th><th class="px-3 py-2 text-end">{{ $t('projshow.net_payable') }}</th><th class="px-3 py-2">{{ $t('projshow.status') }}</th><th class="px-3 py-2">{{ $t('projshow.invoice') }}</th></tr></thead>
                <tbody>
                    <tr v-for="b in billings" :key="b.id" class="border-t border-slate-100">
                        <td class="px-3 py-2"><Link :href="route('projects.billings.show', [project.id, b.id])" class="text-indigo-600 font-mono font-bold">{{ b.number }}</Link><button v-if="b.status === 'draft' && $can('projects.billings.create')" type="button" @click="editBilling(b)" class="ms-2 text-indigo-600 font-bold" data-edit-billing>{{ $t('ui.edit') }}</button></td>
                        <td class="px-3 py-2 text-center font-mono">{{ date(b.billing_date) }}</td>
                        <td class="px-3 py-2 text-end font-mono">{{ money(b.current_value) }}</td>
                        <td class="px-3 py-2 text-end font-mono">{{ money(b.advance_recovery) }}</td>
                        <td class="px-3 py-2 text-end font-mono">{{ money(b.retention) }}</td>
                        <td class="px-3 py-2 text-end font-mono">{{ money(b.vat_amount) }}</td>
                        <td class="px-3 py-2 text-end font-mono font-bold">{{ money(b.net_payable) }}</td>
                        <td class="px-3 py-2 text-center"><StatusBadge :status="b.status" /></td>
                        <td class="px-3 py-2 text-center"><Link v-if="b.invoice" :href="route('sales.invoices.show', b.invoice.id)" class="text-indigo-600 font-mono">{{ b.invoice.invoice_number }}</Link></td>
                    </tr>
                    <tr v-if="!billings.length"><td colspan="9" class="py-8 text-center text-slate-400">{{ $t('projshow.no_progress_billings') }}</td></tr>
                </tbody>
            </table>
        </div>

        <!-- Variations -->
        <div v-if="tab === 'variations'" class="bg-white border border-slate-200 rounded-2xl overflow-hidden">
            <div class="p-3 border-b border-slate-100 text-end"><button v-if="$can('projects.variations.create')" @click="dialog = 'variation'" class="px-3 py-1.5 rounded-xl bg-indigo-600 text-white text-xs font-bold">{{ $t('projshow.variation_order') }}</button></div>
            <table class="w-full text-xs">
                <thead class="bg-slate-50 text-slate-500"><tr><th class="text-start px-3 py-2">{{ $t('projshow.number') }}</th><th class="px-3 py-2">{{ $t('projshow.date') }}</th><th class="text-start px-3 py-2">{{ $t('projshow.description') }}</th><th class="px-3 py-2 text-end">{{ $t('projshow.value') }}</th><th class="px-3 py-2 text-end">{{ $t('projshow.cost_impact') }}</th><th class="px-3 py-2">{{ $t('projshow.days') }}</th><th class="px-3 py-2">{{ $t('projshow.status') }}</th><th></th></tr></thead>
                <tbody>
                    <tr v-for="v in variations" :key="v.id" class="border-t border-slate-100">
                        <td class="px-3 py-2 font-mono">{{ v.number }}</td><td class="px-3 py-2 text-center font-mono">{{ date(v.date) }}</td><td class="px-3 py-2">{{ v.description }}<div v-for="l in v.items || []" :key="l.id" class="text-slate-500" data-variation-item><span class="font-mono">{{ l.boq_item?.code || '+' }}</span> {{ l.description }} — <span class="font-mono">{{ qty(l.quantity) }} × {{ money(l.unit_price) }}</span></div></td>
                        <td class="px-3 py-2 text-end font-mono">{{ money(v.amount) }}</td><td class="px-3 py-2 text-end font-mono">{{ money(v.cost_impact) }}</td><td class="px-3 py-2 text-center">{{ v.time_impact_days }}</td>
                        <td class="px-3 py-2 text-center"><StatusBadge :status="v.status" /></td>
                        <td class="px-3 py-2 text-end whitespace-nowrap"><button v-if="$can('admin.attachments.view')" @click="openFiles('project-variation', v.id, v.number)" data-files class="text-slate-500 font-bold me-2">{{ $t('projshow.files') }}</button><template v-if="v.status === 'draft' && $can('projects.variations.approve')"><button @click="variationAct(v, 'approve')" class="text-emerald-600 font-bold me-2">{{ $t('projshow.approve') }}</button><button @click="variationAct(v, 'reject')" class="text-rose-600 font-bold">{{ $t('projshow.reject') }}</button></template></td>
                    </tr>
                    <tr v-if="!variations.length"><td colspan="8" class="py-8 text-center text-slate-400">{{ $t('projshow.no_variation_orders') }}</td></tr>
                </tbody>
            </table>
        </div>

        <!-- Claims -->
        <div v-if="tab === 'variations'" class="bg-white border border-slate-200 rounded-2xl overflow-hidden mt-3" data-claims>
            <div class="p-3 border-b border-slate-100 flex items-center justify-between"><b class="text-xs">{{ $t('projshow.claims') }}</b><button v-if="$can('projects.variations.create')" @click="dialog = 'claim'" data-new-claim class="px-3 py-1.5 rounded-xl border border-slate-200 text-xs font-bold">{{ $t('projshow.new_claim') }}</button></div>
            <table class="w-full text-xs">
                <thead class="bg-slate-50 text-slate-500"><tr><th class="text-start px-3 py-2">{{ $t('projshow.number') }}</th><th class="px-3 py-2">{{ $t('projshow.date') }}</th><th class="text-start px-3 py-2">{{ $t('projshow.description') }}</th><th class="px-3 py-2 text-end">{{ $t('projshow.claimed') }}</th><th class="px-3 py-2 text-end">{{ $t('projshow.granted') }}</th><th class="px-3 py-2">{{ $t('projshow.status') }}</th><th></th></tr></thead>
                <tbody>
                    <tr v-for="c in claims" :key="c.id" class="border-t border-slate-100">
                        <td class="px-3 py-2 font-mono">{{ c.number }}</td><td class="px-3 py-2 text-center font-mono">{{ date(c.date) }}</td><td class="px-3 py-2">{{ c.title }}<div v-if="c.decision_notes" class="text-slate-500">{{ c.decision_notes }}</div></td>
                        <td class="px-3 py-2 text-end font-mono">{{ money(c.amount) }}<span v-if="c.time_days" class="text-slate-500"> + {{ c.time_days }} {{ $t('projshow.days') }}</span></td>
                        <td class="px-3 py-2 text-end font-mono"><template v-if="c.status !== 'submitted' && c.status !== 'rejected'">{{ money(c.approved_amount) }}<span v-if="c.approved_days" class="text-slate-500"> + {{ c.approved_days }} {{ $t('projshow.days') }}</span></template><template v-else>—</template></td>
                        <td class="px-3 py-2 text-center">{{ claimStatus[c.status] || c.status }} <span v-if="c.variation" class="font-mono text-slate-500">{{ c.variation.number }}</span></td>
                        <td class="px-3 py-2 text-end whitespace-nowrap">
                            <button v-if="$can('admin.attachments.view')" @click="openFiles('project-claim', c.id, c.number)" data-files class="text-slate-500 font-bold me-2">{{ $t('projshow.files') }}</button>
                            <button v-if="c.status === 'submitted' && $can('projects.variations.approve')" @click="openDecision(c)" data-decide-claim class="text-indigo-600 font-bold">{{ $t('projshow.client_reply') }}</button>
                            <button v-if="c.status === 'accepted' && $can('projects.variations.create')" @click="router.post(route('projects.claims.convert', [project.id, c.id]), {}, { preserveScroll: true })" data-convert-claim class="text-emerald-600 font-bold">{{ $t('projshow.to_variation') }}</button>
                        </td>
                    </tr>
                    <tr v-if="!claims.length"><td colspan="7" class="py-6 text-center text-slate-400">{{ $t('projshow.no_claims') }}</td></tr>
                </tbody>
            </table>
        </div>

        <!-- Subcontracts -->
        <div v-if="tab === 'subcontracts'" class="space-y-3">
            <div class="text-end"><button v-if="$can('projects.subcontracts.create')" @click="dialog = 'subcontract'" class="px-3 py-1.5 rounded-xl bg-indigo-600 text-white text-xs font-bold">{{ $t('projshow.subcontract') }}</button></div>
            <div v-for="s in subcontracts" :key="s.id" class="bg-white border border-slate-200 rounded-2xl p-4 text-xs">
                <div class="flex flex-wrap justify-between gap-2">
                    <div><b class="font-mono">{{ s.number }}</b> — {{ s.supplier?.name }} <span v-if="s.status !== 'active'" class="ms-1 px-2 py-0.5 rounded-full bg-slate-100 text-slate-600 font-bold" data-sub-status>{{ s.status === 'completed' ? $t('projshow.sub_completed') : $t('projshow.sub_terminated') }}</span><div class="text-slate-500">{{ s.scope }}</div><div v-if="s.termination_reason" class="text-slate-400">{{ date(s.terminated_on) }} — {{ s.termination_reason }}</div><button v-if="$can('admin.attachments.view')" @click="openFiles('subcontract', s.id, s.number)" data-files class="text-indigo-600 font-bold mt-1">{{ $t('projshow.files') }}</button></div>
                    <div class="flex flex-wrap gap-2 h-fit" v-if="s.status === 'active' && $can('projects.subcontracts.create') && !$can('projects.subcontracts.approve')">
                        <button @click="openSubEdit(s)" class="px-3 py-1.5 rounded-xl border border-slate-200 font-bold">{{ $t('projshow.edit') }}</button>
                        <button @click="openSub(s, 'certify')" class="px-3 py-1.5 rounded-xl bg-indigo-600 text-white font-bold">{{ $t('projshow.billing_2') }}</button>
                    </div>
                    <div class="flex flex-wrap gap-2 h-fit" v-if="$can('projects.subcontracts.approve')">
                        <template v-if="s.status === 'active'">
                            <button v-if="$can('projects.subcontracts.create')" @click="openSubEdit(s)" class="px-3 py-1.5 rounded-xl border border-slate-200 font-bold">{{ $t('projshow.edit') }}</button>
                            <button @click="openSub(s, 'addendum')" data-sub-addendum class="px-3 py-1.5 rounded-xl border border-slate-200 font-bold">{{ $t('projshow.addendum') }}</button>
                            <button @click="openSub(s, 'endSub')" data-sub-end class="px-3 py-1.5 rounded-xl border border-rose-200 text-rose-600 font-bold">{{ $t('projshow.end_contract') }}</button>
                        </template>
                        <button v-if="s.status === 'active'" @click="openSub(s, 'subAdvance')" class="px-3 py-1.5 rounded-xl border border-slate-200 font-bold">{{ $t('projshow.advance_payment') }}</button>
                        <button v-if="Number(s.retention_held) - Number(s.retention_released || 0) > 0.004" @click="() => { releaseForm.amount = Number(s.retention_held) - Number(s.retention_released || 0); openSub(s, 'releaseSub'); }" data-release-sub-retention class="px-3 py-1.5 rounded-xl border border-slate-200 font-bold">{{ $t('projshow.retention_release') }}</button>
                        <button v-if="s.status === 'active' && $can('projects.subcontracts.create')" @click="openSub(s, 'certify')" class="px-3 py-1.5 rounded-xl bg-indigo-600 text-white font-bold">{{ $t('projshow.billing_2') }}</button>
                    </div>
                </div>
                <div class="grid grid-cols-2 md:grid-cols-5 gap-2 mt-3">
                    <div>{{ $t('projshow.contract_2') }} <b class="font-mono">{{ money(s.contract_value) }}</b></div>
                    <div>{{ $t('projshow.approved') }} <b class="font-mono">{{ money(s.certified_to_date) }}</b></div>
                    <div>{{ $t('projshow.advance') }} <b class="font-mono">{{ money(s.advance_paid) }}</b> {{ $t('projshow.recovered') }} <b class="font-mono">{{ money(s.advance_recovered) }}</b></div>
                    <div>{{ $t('projshow.retention_2') }} <b class="font-mono">{{ money(s.retention_held) }}</b> ({{ s.retention_percent }}%)</div>
                    <div>{{ $t('projshow.billings') }} <b>{{ s.certificates.length }}</b></div>
                </div>
                <div v-if="s.addenda?.length" class="mt-2 border-t border-slate-100 pt-2 space-y-1" data-sub-addenda>
                    <div class="text-slate-500">{{ $t('projshow.original_value') }} <b class="font-mono">{{ money(s.original_value ?? s.contract_value) }}</b></div>
                    <div v-for="a in s.addenda" :key="a.id" class="flex items-center justify-between gap-2"><span>{{ $t('projshow.addendum_line', { n: a.sequence }) }} <span class="font-mono">{{ date(a.date) }}</span> — {{ a.description }}</span><b class="font-mono" :class="Number(a.amount) < 0 ? 'text-rose-600' : ''">{{ money(a.amount) }}</b></div>
                </div>
                <div class="overflow-x-auto" v-if="s.certificates.length"><table class="w-full mt-3">
                    <tr v-for="c in s.certificates" :key="c.id" class="border-t border-slate-100" :class="c.status === 'cancelled' ? 'text-slate-400' : ''"><td class="py-1 font-mono">{{ c.number }}</td><td class="font-mono">{{ date(c.date) }}</td><td class="text-end font-mono">{{ money(c.current_value) }}</td><td class="text-end font-mono"><span v-if="Number(c.deductions) > 0" class="text-rose-600 me-2" :title="(c.deduction_lines || []).map((d) => `${deductionKinds[d.kind] || d.kind}: ${d.description}`).join(' — ')">{{ $t('projshow.deducted_n', { n: money(c.deductions) }) }}</span>{{ $t('projshow.net_n', { n: money(c.net_payable) }) }}</td><td class="text-end whitespace-nowrap w-56"><a :href="route('documents.pdf', { type: 'sub_certificate', id: c.id })" target="_blank" class="text-indigo-600 font-bold me-2" data-certificate-print>{{ $t('ui.print') }}</a><template v-if="c.status === 'draft'"><span class="px-2 py-0.5 rounded-full bg-amber-100 text-amber-700 font-bold me-2" data-certificate-draft>{{ $t('projshow.draft') }}</span><button v-if="$can('projects.subcontracts.approve')" @click="certificateAct(c, 'approve')" data-certificate-approve class="text-emerald-600 font-bold me-2">{{ $t('projshow.approve') }}</button><button v-if="$can('projects.subcontracts.create')" @click="certificateAct(c, 'destroy')" class="text-rose-600 font-bold">{{ $t('ui.delete') }}</button></template><CancelDocument v-else-if="c.status === 'cancelled' || $can('projects.subcontracts.approve')" :url="route('projects.certificates.cancel', c.id)" :label="c.number" :status="c.status" /></td></tr>
                </table></div>
                <div v-if="subEvents(s.id).length" class="mt-2 border-t border-slate-100 pt-2 space-y-1">
                    <div v-for="e in subEvents(s.id)" :key="e.id" class="flex items-center justify-between gap-2" :class="e.status === 'cancelled' ? 'text-slate-400 line-through' : ''">
                        <span>{{ e.kind === 'sub_advance' ? $t('projshow.advance_payment') : $t('projshow.retention_release') }} <span class="font-mono">{{ date(e.date) }}</span></span>
                        <span class="flex items-center gap-2"><b class="font-mono">{{ money(e.amount) }}</b><CancelDocument v-if="e.status === 'cancelled' || $can('projects.subcontracts.approve')" :url="route('projects.finance-events.cancel', e.id)" :label="e.kind === 'sub_advance' ? $t('projshow.advance_payment') : $t('projshow.retention_release')" :status="e.status" /></span>
                    </div>
                </div>
            </div>
            <p v-if="!subcontracts.length" class="text-xs text-slate-400 text-center py-8">{{ $t('projshow.no_subcontracts') }}</p>
        </div>

        <!-- Site material requests -->
        <div v-if="tab === 'materials'" class="space-y-3 text-xs" data-material-requests>
            <div class="text-end"><button v-if="$can('projects.material_requests.create')" @click="dialog = 'mr'" data-new-mr class="px-3 py-1.5 rounded-xl bg-indigo-600 text-white font-bold">{{ $t('projshow.mr_new') }}</button></div>
            <div v-for="r in materialRequests" :key="r.id" class="bg-white border border-slate-200 rounded-2xl overflow-hidden" data-mr>
                <div class="p-3 flex flex-wrap items-center justify-between gap-2 border-b border-slate-100">
                    <div><b class="font-mono">{{ r.number }}</b> <span class="text-slate-500 font-mono">{{ date(r.date) }}</span> <span class="ms-1 px-2 py-0.5 rounded-full font-bold" :class="{ pending: 'bg-amber-100 text-amber-800', approved: 'bg-indigo-100 text-indigo-700', fulfilled: 'bg-emerald-100 text-emerald-700' }[r.status] || 'bg-slate-100 text-slate-600'" data-mr-status>{{ mrStatus[r.status] || r.status }}</span>
                        <div class="text-slate-500">{{ r.requester?.name }}<template v-if="r.required_date"> · {{ $t('projshow.mr_needed_by') }} <span class="font-mono">{{ date(r.required_date) }}</span></template><template v-if="r.purchase_request"> · {{ $t('projshow.mr_purchase_request') }} <span class="font-mono">{{ r.purchase_request.request_number }}</span></template></div>
                        <div v-if="r.notes" class="text-slate-500">{{ r.notes }}</div><div v-if="r.decision_notes" class="text-rose-600">{{ r.decision_notes }}</div>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <template v-if="r.status === 'pending' && $can('projects.material_requests.approve')"><button @click="mrAct(r, 'decide', { decision: 'approve' })" data-mr-approve class="px-3 py-1.5 rounded-xl bg-emerald-600 text-white font-bold">{{ $t('projshow.approve') }}</button><button @click="rejectMr(r)" class="px-3 py-1.5 rounded-xl border border-rose-200 text-rose-600 font-bold">{{ $t('projshow.reject') }}</button></template>
                        <template v-if="r.status === 'approved'">
                            <button v-if="$can('projects.costs.create')" @click="openMrIssue(r)" data-mr-issue class="px-3 py-1.5 rounded-xl bg-indigo-600 text-white font-bold">{{ $t('projshow.mr_issue') }}</button>
                            <button v-if="mrShort(r) && $can('purchases.requests.create')" @click="mrAct(r, 'purchase')" data-mr-purchase class="px-3 py-1.5 rounded-xl border border-slate-200 font-bold">{{ $t('projshow.mr_to_purchase') }}</button>
                        </template>
                        <button v-if="['pending', 'approved'].includes(r.status) && $can('projects.material_requests.approve')" @click="mrAct(r, 'close')" class="px-3 py-1.5 rounded-xl border border-slate-200 font-bold">{{ $t('projshow.mr_close') }}</button>
                    </div>
                </div>
                <table class="w-full">
                    <thead class="bg-slate-50 text-slate-500"><tr><th class="text-start px-3 py-2">{{ $t('projshow.mr_material') }}</th><th class="px-3 py-2">{{ $t('projshow.boq_item') }}</th><th class="px-3 py-2 text-end">{{ $t('projshow.mr_requested') }}</th><th class="px-3 py-2 text-end">{{ $t('projshow.mr_issued') }}</th><th class="px-3 py-2 text-end">{{ $t('projshow.mr_on_order') }}</th><th class="px-3 py-2 text-end">{{ $t('projshow.mr_on_hand') }}</th></tr></thead>
                    <tbody><tr v-for="i in r.items" :key="i.id" class="border-t border-slate-100"><td class="px-3 py-2">{{ i.product?.name_ar }} <span class="text-slate-400 font-mono">{{ i.product?.sku }}</span></td><td class="px-3 py-2 text-center font-mono">{{ i.boq_item?.code || '—' }}</td><td class="px-3 py-2 text-end font-mono">{{ qty(i.quantity) }}</td><td class="px-3 py-2 text-end font-mono">{{ qty(i.issued_quantity) }}</td><td class="px-3 py-2 text-end font-mono">{{ qty(i.ordered_quantity) }}</td><td class="px-3 py-2 text-end font-mono" :class="i.on_hand !== null && i.on_hand !== undefined && Number(i.on_hand) < mrLeft(i) ? 'text-rose-600 font-bold' : ''">{{ i.on_hand === null || i.on_hand === undefined ? '—' : qty(i.on_hand) }}</td></tr></tbody>
                </table>
            </div>
            <p v-if="!materialRequests.length" class="bg-white border border-slate-200 rounded-2xl py-8 text-center text-slate-400">{{ $t('projshow.mr_empty') }}</p>
        </div>

        <!-- Costs -->
        <div v-if="tab === 'costs'" class="bg-white border border-slate-200 rounded-2xl overflow-hidden">
            <div class="p-3 border-b border-slate-100 flex justify-end gap-2" v-if="$can('projects.costs.create')">
                <button @click="materialForm.direction = 'issue'; dialog = 'materials'" class="px-3 py-1.5 rounded-xl border border-slate-200 text-xs font-bold">{{ $t('projshow.issue_materials') }}</button>
                <button @click="materialForm.direction = 'return'; dialog = 'materials'" class="px-3 py-1.5 rounded-xl border border-slate-200 text-xs font-bold">{{ $t('projshow.return_materials') }}</button>
                <button @click="dialog = 'cost'" class="px-3 py-1.5 rounded-xl bg-indigo-600 text-white text-xs font-bold">{{ $t('projshow.direct_cost') }}</button>
            </div>
            <div class="overflow-x-auto"><table class="w-full text-xs">
                <thead class="bg-slate-50 text-slate-500"><tr><th class="px-3 py-2">{{ $t('projshow.date') }}</th><th class="px-3 py-2">{{ $t('projshow.type') }}</th><th class="text-start px-3 py-2">{{ $t('projshow.statement') }}</th><th class="px-3 py-2">{{ $t('projshow.quantity') }}</th><th class="px-3 py-2 text-end">{{ $t('projshow.amount') }}</th><th class="w-16"></th></tr></thead>
                <tbody>
                    <tr v-for="c in costs" :key="c.id" class="border-t border-slate-100" :class="c.cancelled_on ? 'text-slate-400' : ''">
                        <td class="px-3 py-2 text-center font-mono">{{ date(c.date) }}</td><td class="px-3 py-2 text-center">{{ categoryLabel[c.category] }}</td><td class="px-3 py-2">{{ c.description }}</td>
                        <td class="px-3 py-2 text-center font-mono">{{ Number(c.quantity) ? qty(c.quantity) : '' }}</td><td class="px-3 py-2 text-end font-mono" :class="c.amount < 0 ? 'text-rose-600' : ''">{{ money(c.amount) }}</td>
                        <td class="px-3 py-2 text-end"><CancelDocument v-if="c.source === 'direct' && (c.cancelled_on || $can('projects.finance.approve'))" :url="route('projects.costs.cancel', c.id)" :label="$t('projshow.direct_cost')" :status="c.cancelled_on ? 'cancelled' : null" /></td>
                    </tr>
                    <tr v-if="!costs.length"><td colspan="6" class="py-8 text-center text-slate-400">{{ $t('projshow.no_costs') }}</td></tr>
                </tbody>
            </table></div>
            <p v-if="costsTotal > costs.length" class="p-3 text-[11px] text-slate-500 border-t border-slate-100" data-costs-more>{{ $t('projshow.costs_latest_of', { shown: costs.length, total: costsTotal }) }}</p>
        </div>

        <!-- Schedule -->
        <div v-if="tab === 'schedule'" class="space-y-3 text-xs" data-schedule>
            <div class="grid grid-cols-2 md:grid-cols-5 gap-3">
                <StatCard :label="$t('projshow.planned_progress')" :value="`${schedule?.planned_percent ?? 0}%`" />
                <StatCard :label="$t('projshow.actual_progress')" :value="`${schedule?.actual_percent ?? 0}%`" :tone="(schedule?.actual_percent ?? 0) < (schedule?.planned_percent ?? 0) ? 'rose' : 'emerald'" />
                <StatCard :label="$t('projshow.spi')" :value="schedule?.spi ?? '—'" :tone="schedule?.spi !== null && schedule?.spi < 1 ? 'rose' : 'slate'" />
                <StatCard :label="$t('projshow.cpi')" :value="schedule?.cpi ?? '—'" :tone="schedule?.cpi !== null && schedule?.cpi < 1 ? 'rose' : 'slate'" />
                <StatCard :label="$t('projshow.delayed_stages')" :value="schedule?.delayed ?? 0" :tone="schedule?.delayed ? 'rose' : 'slate'" />
            </div>
            <div v-if="curve" class="bg-white border border-slate-200 rounded-2xl p-3" data-s-curve>
                <div class="flex items-center gap-4 mb-1"><b>{{ $t('projshow.s_curve') }}</b><span class="flex items-center gap-1"><span class="inline-block w-4 h-0.5 bg-slate-400"></span>{{ $t('projshow.planned_progress') }}</span><span class="flex items-center gap-1"><span class="inline-block w-4 h-0.5 bg-indigo-600"></span>{{ $t('projshow.actual_progress') }}</span></div>
                <svg :viewBox="`0 0 ${curve.w} ${curve.h}`" class="w-full" dir="ltr">
                    <g v-for="g in curve.grid" :key="g.v"><line :x1="30" :x2="curve.w - 10" :y1="g.y" :y2="g.y" stroke="#e2e8f0" stroke-width="1" /><text :x="26" :y="g.y + 3" text-anchor="end" font-size="9" fill="#94a3b8">{{ g.v }}</text></g>
                    <template v-for="l in curve.labels" :key="l.text"><text v-if="l.show" :x="l.x" :y="curve.h - 5" text-anchor="middle" font-size="9" fill="#94a3b8">{{ l.text }}</text></template>
                    <polyline :points="curve.planned" fill="none" stroke="#94a3b8" stroke-width="2" stroke-dasharray="4 3" />
                    <polyline :points="curve.actual" fill="none" stroke="#4f46e5" stroke-width="2.5" />
                </svg>
            </div>
            <div class="bg-white border border-slate-200 rounded-2xl overflow-hidden">
                <div class="p-3 border-b border-slate-100 flex items-center justify-between"><b>{{ $t('projshow.programme') }}</b>
                    <span v-if="$can('projects.boq.edit')" class="flex gap-2">
                        <template v-if="editingSchedule"><button @click="addMilestone" data-add-milestone class="px-3 py-1.5 rounded-xl border border-slate-200 font-bold">+ {{ $t('projshow.add_stage') }}</button><button @click="editingSchedule = false" class="px-3 py-1.5 rounded-xl border border-slate-200 font-bold">{{ $t('ui.cancel') }}</button><button @click="saveSchedule" :disabled="scheduleForm.processing" data-save-schedule class="px-3 py-1.5 rounded-xl bg-indigo-600 text-white font-bold">{{ $t('ui.save') }}</button></template>
                        <button v-else @click="editSchedule" data-edit-schedule class="px-3 py-1.5 rounded-xl bg-indigo-600 text-white font-bold">{{ $t('projshow.edit_programme') }}</button>
                    </span>
                </div>
                <div v-if="editingSchedule" class="p-3 space-y-2">
                    <div v-for="(m, i) in scheduleForm.milestones" :key="i" class="grid grid-cols-2 md:grid-cols-8 gap-2 items-end border-b border-slate-100 pb-2" data-milestone-row>
                        <Field :label="$t('projshow.stage')" class="md:col-span-2"><input v-model="m.name" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
                        <Field :label="$t('projshow.planned_start')"><DatePicker v-model="m.planned_start" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
                        <Field :label="$t('projshow.planned_end')"><DatePicker v-model="m.planned_end" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
                        <Field :label="$t('projshow.weight')"><input v-model.number="m.weight" type="text" inputmode="decimal" data-num class="w-full rounded-xl border-slate-200 text-xs font-mono" /></Field>
                        <Field :label="$t('projshow.actual_start')"><DatePicker v-model="m.actual_start" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
                        <Field :label="$t('projshow.actual_end')"><DatePicker v-model="m.actual_end" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
                        <div class="flex items-end gap-1"><Field label="%" class="flex-1"><input v-model.number="m.progress_percent" type="text" inputmode="decimal" data-num class="w-full rounded-xl border-slate-200 text-xs font-mono" /></Field><button type="button" @click="scheduleForm.milestones.splice(i, 1)" class="text-rose-600 font-bold pb-2">×</button></div>
                    </div>
                    <p v-for="(msg, key) in scheduleForm.errors" :key="key" class="text-rose-600">{{ msg }}</p>
                </div>
                <div v-else>
                    <div v-for="m in gantt" :key="m.id" class="flex items-center gap-3 px-3 py-2 border-t border-slate-100" data-gantt-row>
                        <div class="w-56 shrink-0"><b :class="m.late ? 'text-rose-600' : ''">{{ m.name }}</b><div class="text-slate-500 font-mono">{{ date(m.planned_start) }} → {{ date(m.planned_end) }}</div></div>
                        <div class="flex-1 relative h-6" dir="ltr">
                            <div class="absolute top-0 h-2.5 rounded bg-slate-300" :style="m.plannedBar"></div>
                            <div v-if="m.actualBar" class="absolute top-3 h-2.5 rounded" :class="m.late ? 'bg-rose-500' : 'bg-indigo-600'" :style="m.actualBar"></div>
                        </div>
                        <div class="w-14 text-end font-mono">{{ Number(m.progress_percent) }}%</div>
                    </div>
                    <p v-if="!gantt.length" class="py-8 text-center text-slate-400">{{ $t('projshow.no_programme') }}</p>
                </div>
            </div>
        </div>

        <!-- Cash flow -->
        <div v-if="tab === 'cashflow'" class="space-y-3 text-xs" data-cashflow>
            <div class="grid grid-cols-2 md:grid-cols-4 gap-3">
                <StatCard :label="$t('projshow.cash_received')" :value="money(cashflow?.totals?.received)" tone="emerald" />
                <StatCard :label="$t('projshow.cash_paid')" :value="money(cashflow?.totals?.paid)" tone="rose" />
                <StatCard :label="$t('projshow.cash_position')" :value="money(cashflow?.totals?.position)" :tone="(cashflow?.totals?.position ?? 0) < 0 ? 'rose' : 'emerald'" data-cash-position />
                <StatCard :label="$t('projshow.cash_peak_need')" :value="cashflow?.totals?.peak_month ? `${money(cashflow.totals.peak_need)} · ${cashflow.totals.peak_month}` : money(0)" :tone="cashflow?.totals?.peak_need ? 'rose' : 'slate'" />
                <StatCard :label="$t('projshow.cash_expected_in')" :value="money(cashflow?.totals?.expected_in)" />
                <StatCard :label="$t('projshow.cash_expected_out')" :value="money(cashflow?.totals?.expected_out)" />
                <StatCard :label="$t('projshow.cash_final')" :value="money(cashflow?.totals?.final)" :tone="(cashflow?.totals?.final ?? 0) < 0 ? 'rose' : 'emerald'" />
            </div>
            <div v-if="cashChart" class="bg-white border border-slate-200 rounded-2xl p-3" data-cash-chart>
                <div class="flex flex-wrap items-center gap-4 mb-1"><b>{{ $t('projshow.cash_by_month') }}</b><span class="flex items-center gap-1"><span class="inline-block w-3 h-3 bg-emerald-500"></span>{{ $t('projshow.cash_net_in') }}</span><span class="flex items-center gap-1"><span class="inline-block w-3 h-3 bg-rose-500"></span>{{ $t('projshow.cash_net_out') }}</span><span class="flex items-center gap-1"><span class="inline-block w-4 h-0.5 bg-indigo-600"></span>{{ $t('projshow.cash_balance') }}</span><span class="text-slate-400">{{ $t('projshow.cash_future_hint') }}</span></div>
                <svg :viewBox="`0 0 ${cashChart.w} ${cashChart.h}`" class="w-full" dir="ltr">
                    <g v-for="g in cashChart.ticks" :key="g.text"><line :x1="45" :x2="cashChart.w - 5" :y1="g.y" :y2="g.y" stroke="#e2e8f0" stroke-width="1" /><text :x="42" :y="g.y + 3" text-anchor="end" font-size="8" fill="#94a3b8">{{ g.text }}</text></g>
                    <rect v-for="(b, i) in cashChart.bars" :key="i" :x="b.x" :y="b.y" :width="b.width" :height="b.height" :fill="b.up ? '#10b981' : '#f43f5e'" :opacity="b.future ? 0.45 : 1" />
                    <polyline :points="cashChart.line" fill="none" stroke="#4f46e5" stroke-width="2" />
                    <template v-for="l in cashChart.labels" :key="l.text"><text v-if="l.show" :x="l.x" :y="cashChart.h - 6" text-anchor="middle" font-size="8" fill="#64748b">{{ l.text }}</text></template>
                </svg>
            </div>
            <div class="grid md:grid-cols-3 gap-3">
                <div class="md:col-span-2 bg-white border border-slate-200 rounded-2xl overflow-x-auto">
                    <table class="w-full text-xs">
                        <thead class="bg-slate-50 text-slate-500"><tr><th class="p-2 text-start">{{ $t('projshow.month') }}</th><th class="p-2 text-end">{{ $t('projshow.cash_received') }}</th><th class="p-2 text-end">{{ $t('projshow.cash_paid') }}</th><th class="p-2 text-end">{{ $t('projshow.cash_expected_in') }}</th><th class="p-2 text-end">{{ $t('projshow.cash_expected_out') }}</th><th class="p-2 text-end">{{ $t('projshow.cash_net') }}</th><th class="p-2 text-end">{{ $t('projshow.cash_balance') }}</th></tr></thead>
                        <tbody>
                            <tr v-for="m in cashflow?.months || []" :key="m.month" class="border-t border-slate-100" :class="m.future ? 'text-slate-500' : ''" data-cash-month>
                                <td class="p-2 font-mono">{{ m.month }}</td><td class="p-2 text-end font-mono">{{ money(m.in) }}</td><td class="p-2 text-end font-mono">{{ money(m.out) }}</td><td class="p-2 text-end font-mono">{{ money(m.in_forecast) }}</td><td class="p-2 text-end font-mono">{{ money(m.out_forecast) }}</td>
                                <td class="p-2 text-end font-mono" :class="m.net < 0 ? 'text-rose-600' : ''">{{ money(m.net) }}</td><td class="p-2 text-end font-mono font-bold" :class="m.balance < 0 ? 'text-rose-600' : ''">{{ money(m.balance) }}</td>
                            </tr>
                            <tr v-if="!(cashflow?.months || []).length"><td colspan="7" class="p-6 text-center text-slate-400">{{ $t('projshow.cash_empty') }}</td></tr>
                        </tbody>
                    </table>
                </div>
                <div class="bg-white border border-slate-200 rounded-2xl overflow-x-auto">
                    <table class="w-full text-xs">
                        <thead class="bg-slate-50 text-slate-500"><tr><th class="p-2 text-start">{{ $t('projshow.cash_source') }}</th><th class="p-2 text-end">{{ $t('projshow.cash_actual') }}</th><th class="p-2 text-end">{{ $t('projshow.cash_expected') }}</th></tr></thead>
                        <tbody>
                            <tr v-for="s in cashflow?.sources || []" :key="s.key" class="border-t border-slate-100" data-cash-source>
                                <td class="p-2"><span :class="s.direction === 'in' ? 'text-emerald-600' : 'text-rose-600'">{{ s.direction === 'in' ? '+' : '−' }}</span> {{ $t(`projshow.cash_src_${s.key}`) }}</td><td class="p-2 text-end font-mono">{{ money(s.actual) }}</td><td class="p-2 text-end font-mono">{{ money(s.forecast) }}</td>
                            </tr>
                        </tbody>
                    </table>
                    <p class="p-2 text-slate-400 border-t border-slate-100">{{ $t('projshow.cash_note', { days: cashflow?.collection_days ?? 30 }) }}</p>
                </div>
            </div>
        </div>

        <!-- Budget -->
        <div v-if="tab === 'budget'" class="space-y-3 text-xs" data-budget>
            <div class="bg-white border border-slate-200 rounded-2xl overflow-hidden">
                <div class="p-3 border-b border-slate-100 flex items-center justify-between">
                    <b>{{ budget?.comparison?.revision ? $t('projshow.budget_in_force', { n: budget.comparison.revision }) : $t('projshow.no_budget') }}</b>
                    <button v-if="$can('projects.boq.edit') && !budget?.revisions?.some((r) => r.status === 'draft')" @click="openBudget()" data-new-budget class="px-3 py-1.5 rounded-xl bg-indigo-600 text-white font-bold">{{ $t('projshow.new_budget_revision') }}</button>
                </div>
                <table class="w-full">
                    <thead class="bg-slate-50 text-slate-500"><tr><th class="text-start px-3 py-2">{{ $t('projshow.type') }}</th><th class="px-3 py-2 text-end">{{ $t('projshow.budget') }}</th><th class="px-3 py-2 text-end">{{ $t('projshow.actual') }}</th><th class="px-3 py-2 text-end">{{ $t('projshow.remaining') }}</th><th class="px-3 py-2 text-end">%</th></tr></thead>
                    <tbody>
                        <tr v-for="r in budget?.comparison?.rows || []" :key="r.category" class="border-t border-slate-100">
                            <td class="px-3 py-2">{{ categoryLabel[r.category] || r.category }}</td><td class="px-3 py-2 text-end font-mono">{{ money(r.budget) }}</td><td class="px-3 py-2 text-end font-mono">{{ money(r.actual) }}</td>
                            <td class="px-3 py-2 text-end font-mono" :class="r.variance < 0 ? 'text-rose-600 font-bold' : ''">{{ money(r.variance) }}</td><td class="px-3 py-2 text-end font-mono">{{ r.used_percent !== null ? `${r.used_percent}%` : '—' }}</td>
                        </tr>
                        <tr v-if="budget?.comparison" class="border-t border-slate-200 font-bold bg-slate-50"><td class="px-3 py-2">{{ $t('projshow.total') }}</td><td class="px-3 py-2 text-end font-mono">{{ money(budget.comparison.total_budget) }}</td><td class="px-3 py-2 text-end font-mono">{{ money(budget.comparison.total_actual) }}</td><td class="px-3 py-2 text-end font-mono" :class="budget.comparison.total_budget - budget.comparison.total_actual < 0 ? 'text-rose-600' : ''">{{ money(budget.comparison.total_budget - budget.comparison.total_actual) }}</td><td></td></tr>
                    </tbody>
                </table>
            </div>
            <div v-if="budget?.revisions?.length" class="bg-white border border-slate-200 rounded-2xl p-3 space-y-1.5">
                <b>{{ $t('projshow.budget_revisions') }}</b>
                <div v-for="r in budget.revisions" :key="r.id" class="flex items-center justify-between gap-2 border-t border-slate-100 pt-1.5">
                    <span>{{ $t('projshow.revision_n', { n: r.revision }) }} <span class="font-mono">{{ date(r.date) }}</span> <span class="text-slate-500">{{ r.author?.name }}</span> <span v-if="r.notes" class="text-slate-500">— {{ r.notes }}</span></span>
                    <span class="flex items-center gap-2 whitespace-nowrap"><b class="font-mono">{{ money(r.total) }}</b>
                        <template v-if="r.status === 'draft'"><span class="px-2 py-0.5 rounded-full bg-amber-100 text-amber-700 font-bold">{{ $t('projshow.draft') }}</span>
                            <button v-if="$can('projects.boq.edit')" @click="openBudget(r)" class="text-indigo-600 font-bold">{{ $t('projshow.edit') }}</button>
                            <button v-if="$can('projects.finance.approve')" @click="budgetAct(r, 'approve')" data-approve-budget class="text-emerald-600 font-bold">{{ $t('projshow.approve') }}</button>
                            <button v-if="$can('projects.boq.edit')" @click="budgetAct(r, 'destroy')" class="text-rose-600 font-bold">{{ $t('ui.delete') }}</button></template>
                        <StatusBadge v-else :status="r.status" /></span>
                </div>
            </div>
        </div>

        <!-- Timesheets -->
        <div v-if="tab === 'timesheets'" class="bg-white border border-slate-200 rounded-2xl overflow-hidden text-xs" data-timesheets>
            <div class="p-3 border-b border-slate-100 flex items-center justify-between gap-3">
                <span><b>{{ $t('projshow.total_hours') }}</b> <b class="font-mono">{{ qty(timesheetHours) }}</b> <span class="text-slate-500 ms-2">{{ $t('projshow.timesheet_note') }}</span></span>
                <button v-if="$can('projects.costs.create') && project.status !== 'closed'" @click="openTimesheet" data-new-timesheet class="px-3 py-1.5 rounded-xl bg-indigo-600 text-white font-bold whitespace-nowrap">{{ $t('projshow.log_hours') }}</button>
            </div>
            <table class="w-full">
                <thead class="bg-slate-50 text-slate-500"><tr><th class="px-3 py-2 text-center">{{ $t('projshow.date') }}</th><th class="text-start px-3 py-2">{{ $t('projshow.employee') }}</th><th class="px-3 py-2 text-center">{{ $t('projshow.boq_item') }}</th><th class="px-3 py-2 text-end">{{ $t('projshow.hours') }}</th><th class="w-16"></th></tr></thead>
                <tbody>
                    <tr v-for="r in timesheets" :key="r.id" class="border-t border-slate-100">
                        <td class="px-3 py-2 text-center font-mono">{{ date(r.date) }}</td><td class="px-3 py-2">{{ r.employee?.name }} <span class="text-slate-400 font-mono">{{ r.employee?.employee_number }}</span></td>
                        <td class="px-3 py-2 text-center font-mono">{{ r.boq_item?.code || '—' }}</td><td class="px-3 py-2 text-end font-mono">{{ qty(r.hours) }}</td>
                        <td class="px-3 py-2 text-end"><button v-if="$can('projects.costs.create')" @click="removeTimesheet(r)" class="text-rose-600 font-bold">{{ $t('ui.delete') }}</button></td>
                    </tr>
                    <tr v-if="!timesheets.length"><td colspan="5" class="px-3 py-6 text-center text-slate-400">{{ $t('projshow.no_hours') }}</td></tr>
                </tbody>
            </table>
        </div>

        <!-- Guarantees -->
        <div v-if="tab === 'guarantees'" class="bg-white border border-slate-200 rounded-2xl overflow-hidden">
            <table class="w-full text-xs">
                <thead class="bg-slate-50 text-slate-500"><tr><th class="text-start px-3 py-2">{{ $t('projshow.number') }}</th><th class="px-3 py-2">{{ $t('projshow.type') }}</th><th class="px-3 py-2">{{ $t('projshow.bank') }}</th><th class="px-3 py-2 text-end">{{ $t('projshow.amount') }}</th><th class="px-3 py-2">{{ $t('projshow.expiry') }}</th><th class="px-3 py-2">{{ $t('projshow.status') }}</th><th></th></tr></thead>
                <tbody>
                    <tr v-for="g in guarantees" :key="g.id" class="border-t border-slate-100"><td class="px-3 py-2 font-mono">{{ g.number }}</td><td class="px-3 py-2 text-center">{{ guaranteeType[g.type] || g.type }}</td><td class="px-3 py-2 text-center">{{ g.bank_name }}</td><td class="px-3 py-2 text-end font-mono">{{ money(g.amount) }}</td><td class="px-3 py-2 text-center font-mono">{{ date(g.expiry_date) }}</td><td class="px-3 py-2 text-center">{{ guaranteeStatus[g.status] || g.status }}</td><td class="px-3 py-2 text-end"><button v-if="$can('admin.attachments.view')" @click="openFiles('guarantee', g.id, g.number)" data-files class="text-slate-500 font-bold">{{ $t('projshow.files') }}</button></td></tr>
                    <tr v-if="!guarantees.length"><td colspan="7" class="py-8 text-center text-slate-400">{{ $t('projshow.no_letters_of_guarantee_managed') }} <Link :href="route('projects.guarantees.index')" class="text-indigo-600">{{ $t('projshow.letters_of_guarantee') }}</Link></td></tr>
                </tbody>
            </table>
        </div>

        <!-- Documents -->
        <div v-if="tab === 'documents'" data-documents>
            <AttachmentsPanel kind="project" :id="project.id" :categories="docCategories" />
            <p v-if="!$can('admin.attachments.view')" class="bg-white border border-slate-200 rounded-2xl p-6 text-center text-xs text-slate-400">{{ $t('projshow.no_files_permission') }}</p>
        </div>

        <!-- Daily reports -->
        <div v-if="tab === 'daily'" class="grid grid-cols-1 md:grid-cols-3 gap-4">
            <div v-if="$can('projects.daily_reports.create')" class="bg-white border border-slate-200 rounded-2xl p-4 space-y-2">
                <Field :label="$t('projshow.date')" :error="dailyForm.errors.date"><DatePicker v-model="dailyForm.date" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
                <div class="grid grid-cols-2 gap-2">
                    <Field :label="$t('projshow.weather')"><input v-model="dailyForm.weather" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
                    <Field :label="$t('projshow.labour_2')"><input v-model.number="dailyForm.manpower" type="text" inputmode="decimal" data-num min="0" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
                </div>
                <Field :label="$t('projshow.equipment_2')"><input v-model="dailyForm.equipment" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
                <Field :label="$t('projshow.work_done')" :error="dailyForm.errors.work_done"><textarea v-model="dailyForm.work_done" rows="3" class="w-full rounded-xl border-slate-200 text-xs"></textarea></Field>
                <Field :label="$t('projshow.obstacles')"><textarea v-model="dailyForm.issues" rows="2" class="w-full rounded-xl border-slate-200 text-xs"></textarea></Field>
                <button @click="dailyForm.post(route('projects.daily-reports.store', project.id), { preserveScroll: true, onSuccess: () => dailyForm.reset('work_done', 'issues') })" class="w-full px-4 py-2 rounded-xl bg-indigo-600 text-white text-xs font-bold">{{ $t('projshow.save_the_report') }}</button>
            </div>
            <div class="md:col-span-2 space-y-2">
                <div v-for="r in dailyReports" :key="r.id" class="bg-white border border-slate-200 rounded-2xl p-3 text-xs">
                    <div class="flex justify-between text-slate-500"><b class="font-mono text-slate-800">{{ date(r.date) }}</b><span>{{ $t('projshow.weather_line', { weather: r.weather, n: r.manpower, author: r.author?.name }) }}</span></div>
                    <p class="mt-1 whitespace-pre-line">{{ r.work_done }}</p>
                    <p v-if="r.issues" class="mt-1 text-rose-600 whitespace-pre-line">{{ r.issues }}</p>
                </div>
            </div>
        </div>

        <!-- Dialogs -->
        <Dialog :show="dialog === 'billing'" :title="editingBilling ? $t('projshow.edit_draft_billing', { n: editingBilling.number }) : $t('projshow.new_progress_billing')" size="xl" @close="close">
            <div class="grid grid-cols-3 gap-3 mb-3">
                <Field :label="$t('projshow.billing_date')"><DatePicker v-model="billingForm.billing_date" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
                <Field :label="$t('projshow.period_from')"><DatePicker v-model="billingForm.period_from" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
                <Field :label="$t('projshow.to')"><DatePicker v-model="billingForm.period_to" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
                <Field v-if="project.currency_code" :label="$t('projshow.exchange_rate_of', { code: project.currency_code })" :hint="$t('projshow.rate_hint')" :error="billingForm.errors.exchange_rate"><input v-model="billingForm.exchange_rate" type="text" inputmode="decimal" data-num class="w-full rounded-xl border-slate-200 text-xs font-mono" /></Field>
            </div>
            <div class="max-h-96 overflow-y-auto">
                <table class="w-full text-xs">
                    <tr class="text-slate-500"><th class="text-start">{{ $t('projshow.item') }}</th><th>{{ $t('projshow.contract_quantity') }}</th><th>{{ $t('projshow.previously_executed') }}</th><th class="w-28">{{ $t('projshow.period_quantity') }}</th><th class="text-end">{{ $t('projshow.value') }}</th></tr>
                    <tr v-for="l in billingForm.lines" :key="l.boq_item_id" class="border-t border-slate-100">
                        <td class="py-1.5"><span class="font-mono">{{ l.code }}</span> {{ l.description }}</td>
                        <td class="text-center font-mono">{{ qty(l.contract) }}</td><td class="text-center font-mono">{{ qty(l.billed) }}</td>
                        <td><input v-model.number="l.current_quantity" type="text" inputmode="decimal" data-num min="0" :max="l.contract * overrun - l.billed" step="0.0001" class="w-full rounded-lg border-slate-200 text-xs font-mono" /></td>
                        <td class="text-end font-mono">{{ money(l.current_quantity * l.price) }}</td>
                    </tr>
                </table>
            </div>
            <div class="grid grid-cols-3 gap-3 mt-3 text-xs" data-billing-terms>
                <Field :label="$t('projshow.materials_on_site')" :hint="$t('projshow.materials_on_site_hint', { before: money(materialsBefore) })" :error="billingForm.errors.materials_on_site"><input v-model.number="billingForm.materials_on_site" type="text" inputmode="decimal" data-num class="w-full rounded-xl border-slate-200 text-xs font-mono" /></Field>
                <label class="flex items-center gap-2 mt-5"><input v-model="billingForm.is_final" type="checkbox" class="rounded border-slate-300" data-final-billing /> {{ $t('projshow.final_billing') }}</label>
            </div>
            <div class="mt-3 border-t border-slate-100 pt-2" data-billing-deductions>
                <div class="flex items-center justify-between text-xs mb-1"><b>{{ $t('projshow.client_deductions') }}</b><button type="button" @click="billingForm.deductions.push({ kind: 'penalty', description: '', amount: 0 })" data-add-billing-deduction class="text-indigo-600 font-bold">+ {{ $t('projshow.add_deduction') }}</button></div>
                <div v-for="(d, i) in billingForm.deductions" :key="i" class="flex items-center gap-2 text-xs mb-1.5">
                    <select v-model="d.kind" class="w-32 rounded-lg border-slate-200 text-xs"><option value="penalty">{{ $t('projshow.kind_penalty') }}</option><option value="other">{{ $t('projshow.kind_other') }}</option></select>
                    <input v-model="d.description" class="flex-1 rounded-lg border-slate-200 text-xs" :placeholder="$t('projshow.description')" />
                    <input v-model.number="d.amount" type="text" inputmode="decimal" data-num class="w-28 rounded-lg border-slate-200 text-xs font-mono" />
                    <button type="button" @click="billingForm.deductions.splice(i, 1)" class="text-rose-600 font-bold">×</button>
                </div>
            </div>
            <p class="text-xs mt-2">{{ $t('projshow.value_of_period_works') }} <b class="font-mono">{{ money(billingValue) }}</b> {{ $t('projshow.billing_note', { adv: project.advance_percent, ret: project.retention_percent }) }}</p>
            <p v-for="(msg, key) in billingForm.errors" :key="key" class="text-xs text-rose-600">{{ msg }}</p>
            <template #footer><button @click="saveBilling" :disabled="billingForm.processing || billingValue <= 0" class="px-4 py-2 rounded-xl bg-indigo-600 text-white text-xs font-bold disabled:opacity-40">{{ $t('projshow.save_as_draft') }}</button></template>
        </Dialog>

        <Dialog :show="dialog === 'mr'" :title="$t('projshow.mr_new')" size="lg" @close="close">
            <div class="grid grid-cols-2 gap-3 mb-3">
                <Field :label="$t('projshow.date')" :error="mrForm.errors.date"><DatePicker v-model="mrForm.date" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
                <Field :label="$t('projshow.mr_needed_by')" :error="mrForm.errors.required_date"><DatePicker v-model="mrForm.required_date" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
                <Field :label="$t('projshow.notes')" class="col-span-2"><input v-model="mrForm.notes" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
            </div>
            <div class="relative mb-2">
                <input v-model="mrLookup" @input="searchMr" :placeholder="$t('projshow.search_for_an_item')" data-mr-search class="w-full rounded-xl border-slate-200 text-xs" />
                <div v-if="mrResults.length" class="absolute z-10 mt-1 w-full bg-white border rounded-xl shadow max-h-48 overflow-y-auto"><button type="button" v-for="p in mrResults" :key="p.id" @mousedown.prevent="addMrLine(p)" @keydown.enter.prevent="addMrLine(p)" class="block w-full text-start px-3 py-2 text-xs hover:bg-indigo-50">{{ p.name_ar }}</button></div>
            </div>
            <table class="w-full text-xs"><tr v-for="(l, i) in mrForm.lines" :key="i" class="border-t border-slate-100"><td class="py-1.5">{{ l.name }}</td><td v-if="billable.length" class="w-64 px-2"><SelectCreate v-model="l.boq_item_id" :options="billable" :label="boqLabel" :placeholder="$t('projshow.boq_item')" /></td><td class="w-32"><input v-model.number="l.quantity" type="text" inputmode="decimal" data-num class="w-full rounded-lg border-slate-200 text-xs font-mono" /></td><td class="w-8 text-center"><button @click="mrForm.lines.splice(i, 1)" class="text-rose-500">✕</button></td></tr></table>
            <p v-for="(msg, key) in mrForm.errors" :key="key" class="text-xs text-rose-600">{{ msg }}</p>
            <template #footer><button @click="saveMr" :disabled="!mrForm.lines.length || mrForm.processing" data-save-mr class="px-4 py-2 rounded-xl bg-indigo-600 text-white text-xs font-bold disabled:opacity-40">{{ $t('ui.save') }}</button></template>
        </Dialog>

        <Dialog :show="dialog === 'mrIssue'" :title="`${$t('projshow.mr_issue')} — ${selectedMr?.number || ''}`" size="lg" @close="close">
            <div class="grid grid-cols-2 gap-3 mb-3">
                <Field :label="$t('projshow.date')" :error="mrIssueForm.errors.date"><DatePicker v-model="mrIssueForm.date" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
                <Field :label="$t('projshow.warehouse')"><SelectCreate v-model="mrIssueForm.warehouse_id" :options="warehouses" entity="warehouse" label="name_ar" :placeholder="$t('projshow.default')" /></Field>
            </div>
            <table class="w-full text-xs">
                <thead class="text-slate-500"><tr><th class="text-start py-1">{{ $t('projshow.mr_material') }}</th><th class="text-end">{{ $t('projshow.mr_left') }}</th><th class="text-end">{{ $t('projshow.mr_on_hand') }}</th><th class="text-end w-32">{{ $t('projshow.mr_issue_now') }}</th></tr></thead>
                <tr v-for="(l, i) in mrIssueForm.lines" :key="i" class="border-t border-slate-100"><td class="py-1.5">{{ l.name }}</td><td class="text-end font-mono">{{ qty(l.left) }}</td><td class="text-end font-mono">{{ l.on_hand === null || l.on_hand === undefined ? '—' : qty(l.on_hand) }}</td><td><input v-model.number="l.quantity" type="text" inputmode="decimal" data-num class="w-full rounded-lg border-slate-200 text-xs font-mono" /></td></tr>
            </table>
            <p v-for="(msg, key) in mrIssueForm.errors" :key="key" class="text-xs text-rose-600">{{ msg }}</p>
            <template #footer><button @click="saveMrIssue" :disabled="mrIssueForm.processing" data-save-mr-issue class="px-4 py-2 rounded-xl bg-indigo-600 text-white text-xs font-bold">{{ $t('projshow.execute') }}</button></template>
        </Dialog>

        <Dialog :show="dialog === 'files'" :title="`${$t('projshow.files')} — ${filesTarget?.title || ''}`" size="lg" @close="close">
            <AttachmentsPanel v-if="dialog === 'files' && filesTarget" :key="`${filesTarget.kind}-${filesTarget.id}`" :kind="filesTarget.kind" :id="filesTarget.id" />
        </Dialog>

        <Dialog :show="dialog === 'advance'" :title="$t('projshow.advance_payment_from_the_custome')" @close="close">
            <div class="grid grid-cols-2 gap-3">
                <Field :label="$t('projshow.date')"><DatePicker v-model="advanceForm.date" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
                <Field :label="$t('projshow.amount_before_tax')" :error="advanceForm.errors.amount"><input v-model.number="advanceForm.amount" type="text" inputmode="decimal" data-num step="0.01" class="w-full rounded-xl border-slate-200 text-xs font-mono" /></Field>
                <Field v-if="project.currency_code" :label="$t('projshow.exchange_rate_of', { code: project.currency_code })" :hint="$t('projshow.rate_hint')" :error="advanceForm.errors.exchange_rate"><input v-model="advanceForm.exchange_rate" type="text" inputmode="decimal" data-num class="w-full rounded-xl border-slate-200 text-xs font-mono" /></Field>
                <Field :label="$t('projshow.receiving_method')"><select v-model="advanceForm.payment_method" class="w-full rounded-xl border-slate-200 text-xs"><option value="bank_transfer">{{ $t('projshow.bank_transfer') }}</option><option value="cheque">{{ $t('projshow.cheque') }}</option><option value="cash">{{ $t('projshow.cash') }}</option></select></Field>
                <Field :label="$t('projshow.account')"><SelectCreate v-model="advanceForm.bank_account_id" :options="bankAccounts" entity="bank" label="name" :placeholder="$t('projshow.default')" /></Field>
            </div>
            <p class="text-[11px] text-slate-500 mt-2">{{ $t('projshow.advance_note', { adv: project.advance_percent }) }}</p>
            <template #footer><button @click="advanceForm.post(route('projects.advance', project.id), opts)" :disabled="advanceForm.processing" class="px-4 py-2 rounded-xl bg-indigo-600 text-white text-xs font-bold">{{ $t('projshow.record') }}</button></template>
        </Dialog>

        <Dialog :show="dialog === 'retention'" :title="$t('projshow.release_retention')" @close="close">
            <div class="grid grid-cols-2 gap-3">
                <Field :label="$t('projshow.date')"><DatePicker v-model="retentionForm.date" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
                <Field :label="$t('projshow.amount')" :error="retentionForm.errors.amount"><input v-model.number="retentionForm.amount" type="text" inputmode="decimal" data-num step="0.01" class="w-full rounded-xl border-slate-200 text-xs font-mono" /></Field>
            </div>
            <template #footer><button @click="retentionForm.post(route('projects.retention.release', project.id), opts)" class="px-4 py-2 rounded-xl bg-indigo-600 text-white text-xs font-bold">{{ $t('projshow.release') }}</button></template>
        </Dialog>

        <Dialog :show="dialog === 'claim'" :title="$t('projshow.new_claim')" @close="close">
            <div class="grid grid-cols-2 gap-3">
                <Field :label="$t('projshow.description')" :error="claimForm.errors.title" class="col-span-2"><input v-model="claimForm.title" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
                <Field :label="$t('projshow.date')" :error="claimForm.errors.date"><DatePicker v-model="claimForm.date" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
                <Field :label="$t('projshow.claimed')" :error="claimForm.errors.amount"><input v-model.number="claimForm.amount" type="text" inputmode="decimal" data-num class="w-full rounded-xl border-slate-200 text-xs font-mono" /></Field>
                <Field :label="$t('projshow.duration_extension_days')" :error="claimForm.errors.time_days"><input v-model.number="claimForm.time_days" type="text" inputmode="decimal" data-num class="w-full rounded-xl border-slate-200 text-xs font-mono" /></Field>
                <Field :label="$t('projshow.reason')" class="col-span-2"><textarea v-model="claimForm.details" rows="3" class="w-full rounded-xl border-slate-200 text-xs"></textarea></Field>
            </div>
            <template #footer><button @click="claimForm.post(route('projects.claims.store', project.id), { ...opts, onSuccess: () => { close(); claimForm.reset(); } })" :disabled="claimForm.processing" class="px-4 py-2 rounded-xl bg-indigo-600 text-white text-xs font-bold">{{ $t('projshow.save') }}</button></template>
        </Dialog>

        <Dialog :show="dialog === 'claimDecision'" :title="`${$t('projshow.client_reply')} — ${selectedClaim?.number || ''}`" @close="close">
            <div class="grid grid-cols-2 gap-3">
                <Field :label="$t('projshow.status')"><select v-model="decisionForm.status" class="w-full rounded-xl border-slate-200 text-xs"><option value="accepted">{{ $t('projshow.claim_accepted') }}</option><option value="rejected">{{ $t('projshow.claim_rejected') }}</option></select></Field>
                <Field :label="$t('projshow.date')" :error="decisionForm.errors.decided_on"><DatePicker v-model="decisionForm.decided_on" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
                <template v-if="decisionForm.status === 'accepted'">
                    <Field :label="$t('projshow.granted')" :error="decisionForm.errors.approved_amount"><input v-model.number="decisionForm.approved_amount" type="text" inputmode="decimal" data-num class="w-full rounded-xl border-slate-200 text-xs font-mono" /></Field>
                    <Field :label="$t('projshow.duration_extension_days')"><input v-model.number="decisionForm.approved_days" type="text" inputmode="decimal" data-num class="w-full rounded-xl border-slate-200 text-xs font-mono" /></Field>
                </template>
                <Field :label="$t('projshow.reason')" class="col-span-2"><input v-model="decisionForm.decision_notes" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
            </div>
            <p v-for="(msg, key) in decisionForm.errors" :key="key" class="text-xs text-rose-600">{{ msg }}</p>
            <template #footer><button @click="decisionForm.post(route('projects.claims.decide', [project.id, selectedClaim.id]), opts)" :disabled="decisionForm.processing" class="px-4 py-2 rounded-xl bg-indigo-600 text-white text-xs font-bold">{{ $t('projshow.save') }}</button></template>
        </Dialog>

        <Dialog :show="dialog === 'variation'" :title="$t('projshow.variation_order')" @close="close">
            <div class="grid grid-cols-2 gap-3">
                <Field :label="$t('projshow.description')" :error="variationForm.errors.description" class="col-span-2"><input v-model="variationForm.description" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
                <Field :label="$t('projshow.date')"><DatePicker v-model="variationForm.date" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
                <Field :label="$t('projshow.value_negative_to_remove')"><input v-if="!variationForm.items.length" v-model.number="variationForm.amount" type="text" inputmode="decimal" data-num step="0.01" class="w-full rounded-xl border-slate-200 text-xs font-mono" /><div v-else class="py-2 font-mono font-bold text-xs" data-variation-total>{{ money(variationTotal) }}</div></Field>
                <Field :label="$t('projshow.cost_impact')"><input v-model.number="variationForm.cost_impact" type="text" inputmode="decimal" data-num step="0.01" class="w-full rounded-xl border-slate-200 text-xs font-mono" /></Field>
                <Field :label="$t('projshow.duration_extension_days')"><input v-model.number="variationForm.time_impact_days" type="text" inputmode="decimal" data-num min="0" class="w-full rounded-xl border-slate-200 text-xs font-mono" /></Field>
            </div>
                        <div class="mt-3 border-t border-slate-100 pt-2" data-variation-items>
                <div class="flex items-center justify-between text-xs mb-1"><b>{{ $t('projshow.variation_lines') }}</b><button type="button" @click="variationForm.items.push({ boq_item_id: '', description: '', unit: '', quantity: 0, unit_price: 0, unit_cost: 0 })" data-add-variation-item class="text-indigo-600 font-bold">+ {{ $t('projshow.add_line') }}</button></div>
                <div v-for="(l, i) in variationForm.items" :key="i" class="flex items-center gap-1.5 text-xs mb-1.5">
                    <select v-model="l.boq_item_id" class="w-36 rounded-lg border-slate-200 text-xs"><option value="">{{ $t('projshow.new_line') }}</option><option v-for="b in billable" :key="b.id" :value="b.id">{{ b.code }} {{ b.description }}</option></select>
                    <input v-if="!l.boq_item_id" v-model="l.description" class="flex-1 rounded-lg border-slate-200 text-xs" :placeholder="$t('projshow.description')" />
                    <span v-else class="flex-1 text-slate-500 truncate">{{ boq.find((b) => b.id === l.boq_item_id)?.description }}</span>
                    <input v-if="!l.boq_item_id" v-model="l.unit" class="w-14 rounded-lg border-slate-200 text-xs" :placeholder="$t('projshow.unit')" />
                    <input v-model.number="l.quantity" type="text" inputmode="decimal" data-num class="w-20 rounded-lg border-slate-200 text-xs font-mono" :placeholder="$t('projshow.quantity')" />
                    <input v-if="!l.boq_item_id" v-model.number="l.unit_price" type="text" inputmode="decimal" data-num class="w-24 rounded-lg border-slate-200 text-xs font-mono" :placeholder="$t('projshow.unit_price')" />
                    <span v-else class="w-24 text-end font-mono">{{ money(variationPrice(l)) }}</span>
                    <input v-if="!l.boq_item_id" v-model.number="l.unit_cost" type="text" inputmode="decimal" data-num class="w-24 rounded-lg border-slate-200 text-xs font-mono" :placeholder="$t('projshow.cost_impact')" />
                    <button type="button" @click="variationForm.items.splice(i, 1)" class="text-rose-600 font-bold">×</button>
                </div>
                <p v-for="(msg, key) in variationForm.errors" :key="key" class="text-xs text-rose-600">{{ msg }}</p>
            </div>
            <template #footer><button @click="saveVariation" class="px-4 py-2 rounded-xl bg-indigo-600 text-white text-xs font-bold">{{ $t('projshow.save') }}</button></template>
        </Dialog>

        <Dialog :show="dialog === 'subcontract'" :title="$t('projshow.subcontract_2')" @close="close">
            <div class="grid grid-cols-2 gap-3">
                <Field :label="$t('projshow.contractor_supplier')" :error="subForm.errors.supplier_id" class="col-span-2"><PartyPicker v-model="subForm.supplier_id" route-name="lookup.suppliers" :initial="knownSuppliers.find((x) => x.id === subForm.supplier_id) || null" data-sub-supplier /></Field>
                <Field :label="$t('projshow.scope_of_work')" :error="subForm.errors.scope" class="col-span-2"><input v-model="subForm.scope" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
                <Field :label="$t('projshow.contract_value')"><input v-model.number="subForm.contract_value" type="text" inputmode="decimal" data-num step="0.01" class="w-full rounded-xl border-slate-200 text-xs font-mono" /></Field>
                <Field :label="$t('projshow.retention_3')"><input v-model.number="subForm.retention_percent" type="text" inputmode="decimal" data-num step="0.01" class="w-full rounded-xl border-slate-200 text-xs font-mono" /></Field>
            </div>
            <template #footer><button @click="subForm.post(route('projects.subcontracts.store', project.id), opts)" class="px-4 py-2 rounded-xl bg-indigo-600 text-white text-xs font-bold">{{ $t('projshow.save') }}</button></template>
        </Dialog>

        <Dialog :show="dialog === 'subAdvance'" :title="$t('projshow.sub_advance_title', { n: selectedSub?.number })" @close="close">
            <div class="grid grid-cols-2 gap-3">
                <Field :label="$t('projshow.date')"><DatePicker v-model="subAdvanceForm.date" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
                <Field :label="$t('projshow.amount')"><input v-model.number="subAdvanceForm.amount" type="text" inputmode="decimal" data-num step="0.01" class="w-full rounded-xl border-slate-200 text-xs font-mono" /></Field>
                <Field :label="$t('projshow.account')" class="col-span-2"><SelectCreate v-model="subAdvanceForm.bank_account_id" :options="bankAccounts" entity="bank" label="name" :placeholder="$t('projshow.default')" /></Field>
            </div>
            <template #footer><button @click="subAdvanceForm.post(route('projects.subcontracts.advance', selectedSub.id), opts)" class="px-4 py-2 rounded-xl bg-indigo-600 text-white text-xs font-bold">{{ $t('projshow.issue') }}</button></template>
        </Dialog>

        <Dialog :show="dialog === 'releaseSub'" :title="$t('projshow.sub_release_title', { n: selectedSub?.number })" @close="close">
            <div class="grid grid-cols-2 gap-3">
                <Field :label="$t('projshow.date')"><DatePicker v-model="releaseForm.date" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
                <Field :label="$t('projshow.amount')" :error="releaseForm.errors.amount"><input v-model.number="releaseForm.amount" type="text" inputmode="decimal" data-num step="0.01" class="w-full rounded-xl border-slate-200 text-xs font-mono" /></Field>
            </div>
            <p class="text-xs mt-2 text-slate-500">{{ $t('projshow.retention_held_2') }} <b class="font-mono">{{ money(Number(selectedSub?.retention_held || 0) - Number(selectedSub?.retention_released || 0)) }}</b>{{ $t('projshow.it_is_added_to_the_contractor_s') }}</p>
            <template #footer><button @click="releaseForm.post(route('projects.subcontracts.release-retention', selectedSub.id), opts)" class="px-4 py-2 rounded-xl bg-indigo-600 text-white text-xs font-bold">{{ $t('projshow.release') }}</button></template>
        </Dialog>

        <Dialog :show="dialog === 'progress'" :title="$t('projshow.update_progress_quantities_execu')" @close="close">
            <div class="max-h-96 overflow-y-auto space-y-1.5">
                <div v-for="l in progressForm.lines" :key="l.boq_item_id" class="flex items-center gap-3 text-xs" data-progress-row>
                    <span class="font-mono w-14">{{ l.code }}</span><span class="flex-1 truncate">{{ l.description }}</span>
                    <span class="text-slate-500 w-28 text-end">{{ $t('projshow.contract_billed', { contract: l.contract, billed: l.billed }) }}</span>
                    <input v-model="l.executed_quantity" type="text" inputmode="decimal" data-num class="w-24 rounded-lg border border-slate-200 px-2 py-1 font-mono text-center" />
                </div>
            </div>
            <p v-for="(msg, key) in progressForm.errors" :key="key" class="text-xs text-rose-600 mt-2">{{ msg }}</p>
            <template #footer><button @click="saveProgress" :disabled="progressForm.processing" class="px-4 py-2 rounded-xl bg-indigo-600 text-white text-xs font-bold">{{ $t('projshow.save') }}</button></template>
        </Dialog>

        <Dialog :show="dialog === 'wip'" :title="$t('projshow.post_the_revenue_by_progress_adj')" @close="close">
            <Field :label="$t('projshow.period_end_date')" :error="wipForm.errors.date"><DatePicker v-model="wipForm.date" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
            <p class="text-xs mt-2 text-slate-500">{{ $t('projshow.wip_note', { wip: money(wip?.wip || 0) }) }}</p>
            <template #footer><button @click="wipForm.post(route('projects.wip.post', project.id), opts)" class="px-4 py-2 rounded-xl bg-indigo-600 text-white text-xs font-bold">{{ $t('projshow.post') }}</button></template>
        </Dialog>

        <Dialog :show="dialog === 'certify'" :title="$t('projshow.sub_certify_title', { n: selectedSub?.number })" @close="close">
            <div class="grid grid-cols-2 gap-3">
                <Field :label="$t('projshow.date')"><DatePicker v-model="certifyForm.date" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
                <Field :label="$t('projshow.cumulative_value_of_works')"><input v-model.number="certifyForm.cumulative_value" type="text" inputmode="decimal" data-num step="0.01" class="w-full rounded-xl border-slate-200 text-xs font-mono" /></Field>
                <Field :label="$t('projshow.tax_rate')"><input v-model.number="certifyForm.vat_rate" type="text" inputmode="decimal" data-num step="0.01" class="w-full rounded-xl border-slate-200 text-xs font-mono" /></Field>
                <Field :label="$t('projshow.contractor_invoice_number')"><input v-model="certifyForm.supplier_invoice_number" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
            </div>
            <div class="mt-3 border-t border-slate-100 pt-2" data-deductions>
                <div class="flex items-center justify-between text-xs mb-1"><b>{{ $t('projshow.deductions') }}</b><button type="button" @click="certifyForm.deductions.push({ kind: 'penalty', description: '', amount: 0 })" data-add-deduction class="text-indigo-600 font-bold">+ {{ $t('projshow.add_deduction') }}</button></div>
                <div v-for="(d, i) in certifyForm.deductions" :key="i" class="flex items-center gap-2 mb-1">
                    <select v-model="d.kind" class="w-32 rounded-lg border-slate-200 text-xs"><option v-for="(label, key) in deductionKinds" :key="key" :value="key">{{ label }}</option></select>
                    <input v-model="d.description" :placeholder="$t('projshow.statement')" class="flex-1 rounded-lg border-slate-200 text-xs" />
                    <input v-model.number="d.amount" type="text" inputmode="decimal" data-num class="w-28 rounded-lg border-slate-200 text-xs font-mono" />
                    <button type="button" @click="certifyForm.deductions.splice(i, 1)" class="text-rose-500">✕</button>
                </div>
            </div>
            <p class="text-xs mt-2">{{ $t('projshow.period_works_2') }} <b class="font-mono">{{ money(certifyForm.cumulative_value - (selectedSub?.certified_to_date || 0)) }}</b><span v-if="deducted > 0" class="text-rose-600 ms-3">{{ $t('projshow.deducted_n', { n: money(deducted) }) }}</span></p>
            <p v-for="(msg, key) in certifyForm.errors" :key="key" class="text-xs text-rose-600">{{ msg }}</p>
            <template #footer><button @click="certifyForm.post(route('projects.subcontracts.certify', selectedSub.id), opts)" :disabled="certifyForm.processing" class="px-4 py-2 rounded-xl bg-indigo-600 text-white text-xs font-bold">{{ $t('projshow.save_as_draft') }}</button></template>
        </Dialog>

        <Dialog :show="dialog === 'cost'" :title="$t('projshow.direct_cost_on_the_project')" @close="close">
            <div class="grid grid-cols-2 gap-3">
                <Field :label="$t('projshow.type')"><select v-model="costForm.category" class="w-full rounded-xl border-slate-200 text-xs"><option value="labour">{{ $t('projshow.labour') }}</option><option value="equipment">{{ $t('projshow.equipment') }}</option><option value="other">{{ $t('projshow.other') }}</option></select></Field>
                <Field :label="$t('projshow.date')"><DatePicker v-model="costForm.date" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
                <Field :label="$t('projshow.statement')" :error="costForm.errors.description" class="col-span-2"><input v-model="costForm.description" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
                <Field :label="$t('projshow.amount_before_tax')" :error="costForm.errors.amount"><input v-model.number="costForm.amount" type="text" inputmode="decimal" data-num step="0.01" class="w-full rounded-xl border-slate-200 text-xs font-mono" /></Field>
                <Field :label="$t('projshow.input_tax')"><input v-model.number="costForm.vat_amount" type="text" inputmode="decimal" data-num step="0.01" class="w-full rounded-xl border-slate-200 text-xs font-mono" /></Field>
                <Field :label="$t('projshow.payment')"><select v-model="costForm.paid_from" class="w-full rounded-xl border-slate-200 text-xs"><option value="accrued">{{ $t('projshow.payable_later') }}</option><option value="payables">{{ $t('projshow.on_credit_from_a_supplier') }}</option><option value="cash">{{ $t('projshow.cash') }}</option><option value="bank_transfer">{{ $t('projshow.bank_2') }}</option></select></Field>
                <Field v-if="costForm.paid_from === 'payables'" :label="$t('projshow.supplier')" :error="costForm.errors.supplier_id"><PartyPicker v-model="costForm.supplier_id" route-name="lookup.suppliers" data-cost-supplier /></Field>
                <Field v-if="['cash', 'bank_transfer'].includes(costForm.paid_from)" :label="$t('projshow.account')"><SelectCreate v-model="costForm.bank_account_id" :options="bankAccounts" entity="bank" label="name" :placeholder="$t('projshow.default')" /></Field>
                <Field v-if="billable.length" :label="$t('projshow.boq_item')" :error="costForm.errors.boq_item_id" class="col-span-2"><SelectCreate v-model="costForm.boq_item_id" :options="billable" :label="boqLabel" /></Field>
            </div>
            <template #footer><button @click="costForm.post(route('projects.costs.store', project.id), { ...opts, onSuccess: () => { close(); costForm.reset('description', 'amount', 'vat_amount'); } })" class="px-4 py-2 rounded-xl bg-indigo-600 text-white text-xs font-bold">{{ $t('projshow.record') }}</button></template>
        </Dialog>

        <Dialog :show="dialog === 'materials'" :title="materialForm.direction === 'issue' ? $t('projshow.issue_materials_title') : $t('projshow.return_materials_title')" size="lg" @close="close">
            <div class="grid grid-cols-3 gap-3 mb-3">
                <Field :label="$t('projshow.date')"><DatePicker v-model="materialForm.date" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
                <Field :label="$t('projshow.warehouse')"><SelectCreate v-model="materialForm.warehouse_id" :options="warehouses" entity="warehouse" label="name_ar" :placeholder="$t('projshow.default')" /></Field>
                <Field :label="$t('projshow.reference')"><input v-model="materialForm.reference" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
            </div>
            <div class="relative mb-2">
                <input v-model="lookup" @input="searchProducts" :placeholder="$t('projshow.search_for_an_item')" class="w-full rounded-xl border-slate-200 text-xs" />
                <div v-if="results.length" class="absolute z-10 mt-1 w-full bg-white border rounded-xl shadow max-h-48 overflow-y-auto"><button type="button" v-for="p in results" :key="p.id" @mousedown.prevent="addMaterial(p)" @keydown.enter.prevent="addMaterial(p)" class="block w-full text-start px-3 py-2 text-xs hover:bg-indigo-50">{{ p.name_ar }}</button></div>
            </div>
            <table class="w-full text-xs"><tr v-for="(l, i) in materialForm.lines" :key="i" class="border-t border-slate-100"><td class="py-1.5">{{ l.name }}</td><td v-if="billable.length" class="w-64 px-2"><SelectCreate v-model="l.boq_item_id" :options="billable" :label="boqLabel" :placeholder="$t('projshow.boq_item')" /></td><td class="w-32"><input v-model.number="l.quantity" type="text" inputmode="decimal" data-num step="0.0001" min="0" class="w-full rounded-lg border-slate-200 text-xs font-mono" /></td><td class="w-8 text-center"><button @click="materialForm.lines.splice(i, 1)" class="text-rose-500">✕</button></td></tr></table>
            <p v-for="(msg, key) in materialForm.errors" :key="key" class="text-xs text-rose-600">{{ msg }}</p>
            <template #footer><button @click="materialForm.transform((d) => ({ ...d, lines: d.lines.map(({ product_id, quantity, boq_item_id }) => ({ product_id, quantity, boq_item_id: boq_item_id || null })) })).post(route('projects.materials', project.id), { ...opts, onSuccess: () => { close(); materialForm.lines = []; } })" :disabled="!materialForm.lines.length" class="px-4 py-2 rounded-xl bg-indigo-600 text-white text-xs font-bold disabled:opacity-40">{{ $t('projshow.execute') }}</button></template>
        </Dialog>

        <Dialog :show="dialog === 'timesheet'" :title="$t('projshow.log_hours')" size="lg" @close="close">
            <Field :label="$t('projshow.date')" :error="timesheetForm.errors.date" class="mb-3"><DatePicker v-model="timesheetForm.date" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
            <div v-for="(r, i) in timesheetForm.rows" :key="i" class="flex items-center gap-2 text-xs mb-1.5" data-timesheet-row>
                <SelectCreate v-model="r.employee_id" :options="employees" entity="employee" label="name" class="flex-1" :placeholder="$t('projshow.employee')" />
                <input v-model.number="r.hours" type="text" inputmode="decimal" data-num class="w-20 rounded-lg border-slate-200 text-xs font-mono" :placeholder="$t('projshow.hours')" />
                <select v-model="r.boq_item_id" class="w-40 rounded-lg border-slate-200 text-xs"><option value="">{{ $t('projshow.boq_item') }} —</option><option v-for="b in billable" :key="b.id" :value="b.id">{{ b.code }} {{ b.description }}</option></select>
                <button type="button" @click="timesheetForm.rows.splice(i, 1)" class="text-rose-600 font-bold">×</button>
            </div>
            <button type="button" @click="timesheetForm.rows.push({ employee_id: null, hours: 8, boq_item_id: '' })" data-add-timesheet-row class="text-indigo-600 font-bold text-xs">+ {{ $t('projshow.add_employee') }}</button>
            <p v-for="(msg, key) in timesheetForm.errors" :key="key" class="text-xs text-rose-600">{{ msg }}</p>
            <template #footer><button @click="saveTimesheet" :disabled="timesheetForm.processing || !timesheetForm.rows.some((r) => r.employee_id)" class="px-4 py-2 rounded-xl bg-indigo-600 text-white text-xs font-bold disabled:opacity-40">{{ $t('ui.save') }}</button></template>
        </Dialog>

        <Dialog :show="dialog === 'budget'" :title="editingBudget ? $t('projshow.revision_n', { n: editingBudget.revision }) : $t('projshow.new_budget_revision')" @close="close">
            <div class="grid grid-cols-2 gap-3 mb-3">
                <Field :label="$t('projshow.date')" :error="budgetForm.errors.date"><DatePicker v-model="budgetForm.date" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
                <Field :label="$t('projshow.reason')"><input v-model="budgetForm.notes" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
            </div>
            <div v-for="l in budgetForm.lines" :key="l.category" class="flex items-center gap-3 text-xs mb-1.5" data-budget-line>
                <span class="flex-1">{{ categoryLabel[l.category] }}</span>
                <input v-model.number="l.amount" type="text" inputmode="decimal" data-num class="w-40 rounded-lg border-slate-200 text-xs font-mono" />
            </div>
            <p class="text-xs mt-2">{{ $t('projshow.total') }} <b class="font-mono">{{ money(budgetTotal) }}</b> <span class="text-slate-500 ms-2">{{ $t('projshow.estimated_cost') }} {{ money(summary.estimated_cost) }}</span></p>
            <p v-for="(msg, key) in budgetForm.errors" :key="key" class="text-xs text-rose-600">{{ msg }}</p>
            <template #footer><button @click="saveBudget" :disabled="budgetForm.processing || budgetTotal <= 0" class="px-4 py-2 rounded-xl bg-indigo-600 text-white text-xs font-bold disabled:opacity-40">{{ $t('projshow.save_as_draft') }}</button></template>
        </Dialog>

        <Dialog :show="dialog === 'subEdit'" :title="$t('projshow.edit_subcontract_title', { n: selectedSub?.number })" @close="close">
            <div class="grid grid-cols-2 gap-3">
                <Field :label="$t('projshow.scope_of_work')" :error="subEditForm.errors.scope" class="col-span-2"><input v-model="subEditForm.scope" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
                <Field :label="$t('projshow.sub_start')"><DatePicker v-model="subEditForm.start_date" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
                <Field :label="$t('projshow.sub_end')" :error="subEditForm.errors.end_date"><DatePicker v-model="subEditForm.end_date" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
                <Field :label="$t('projshow.retention_3')" :error="subEditForm.errors.retention_percent"><input v-model.number="subEditForm.retention_percent" type="text" inputmode="decimal" data-num class="w-full rounded-xl border-slate-200 text-xs font-mono" /></Field>
            </div>
            <p v-if="subEditForm.errors.subcontract" class="text-xs text-rose-600 mt-2">{{ subEditForm.errors.subcontract }}</p>
            <template #footer><button @click="subEditForm.put(route('projects.subcontracts.update', selectedSub.id), opts)" :disabled="subEditForm.processing" class="px-4 py-2 rounded-xl bg-indigo-600 text-white text-xs font-bold">{{ $t('projshow.save') }}</button></template>
        </Dialog>

        <Dialog :show="dialog === 'addendum'" :title="$t('projshow.addendum_title', { n: selectedSub?.number })" @close="close">
            <div class="grid grid-cols-2 gap-3">
                <Field :label="$t('projshow.description')" :error="addendumForm.errors.description" class="col-span-2"><input v-model="addendumForm.description" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
                <Field :label="$t('projshow.date')"><DatePicker v-model="addendumForm.date" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
                <Field :label="$t('projshow.addendum_amount')" :error="addendumForm.errors.amount"><input v-model.number="addendumForm.amount" type="text" inputmode="decimal" data-num class="w-full rounded-xl border-slate-200 text-xs font-mono" /></Field>
                <Field :label="$t('projshow.new_end_date')"><DatePicker v-model="addendumForm.new_end_date" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
            </div>
            <p class="text-xs mt-2 text-slate-500">{{ $t('projshow.contract_2') }} <b class="font-mono">{{ money(selectedSub?.contract_value || 0) }}</b> → <b class="font-mono">{{ money(Number(selectedSub?.contract_value || 0) + Number(addendumForm.amount || 0)) }}</b></p>
            <template #footer><button @click="addendumForm.post(route('projects.subcontracts.addenda.store', selectedSub.id), { ...opts, onSuccess: () => { close(); addendumForm.reset(); } })" :disabled="addendumForm.processing" class="px-4 py-2 rounded-xl bg-indigo-600 text-white text-xs font-bold">{{ $t('projshow.save') }}</button></template>
        </Dialog>

        <Dialog :show="dialog === 'endSub'" :title="$t('projshow.end_contract_title', { n: selectedSub?.number })" @close="close">
            <div class="grid grid-cols-2 gap-3">
                <Field :label="$t('projshow.date')"><DatePicker v-model="endForm.date" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
                <Field :label="$t('projshow.end_as')"><select v-model="endForm.status" class="w-full rounded-xl border-slate-200 text-xs"><option value="terminated">{{ $t('projshow.sub_terminated') }}</option><option value="completed">{{ $t('projshow.sub_completed') }}</option></select></Field>
                <Field :label="$t('projshow.reason')" :error="endForm.errors.reason" class="col-span-2"><input v-model="endForm.reason" class="w-full rounded-xl border-slate-200 text-xs" /></Field>
            </div>
            <p class="text-[11px] text-slate-500 mt-2">{{ $t('projshow.end_note') }}</p>
            <template #footer><button @click="endForm.post(route('projects.subcontracts.terminate', selectedSub.id), { ...opts, onSuccess: () => { close(); endForm.reset(); } })" :disabled="endForm.processing" class="px-4 py-2 rounded-xl bg-rose-600 text-white text-xs font-bold">{{ $t('projshow.end_contract') }}</button></template>
        </Dialog>
    </AppLayout>
</template>
