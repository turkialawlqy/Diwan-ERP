<script setup>
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { Head, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import Field from '@/Components/UI/Field.vue';
import { useUnsavedGuard } from '@/composables/useUnsavedGuard';
import { money } from '@/utils/format';

/** Designer of a report's print: header, columns (shown, order, headings, widths), colours, page and footer, with a live preview. */
const { t } = useI18n();
const props = defineProps({ template: Object, report: Object, layout: Object, sample: Object, company: Object });
const form = useForm({ name: props.template.name, layout: JSON.parse(JSON.stringify(props.layout)) });
useUnsavedGuard(form);

const L = computed(() => form.layout);
const input = 'w-full rounded-xl border-slate-200 text-xs';
const save = () => form.put(route('templates.reports.update', props.template.id), { preserveScroll: true });
const reset = () => { if (confirm(t('rtpl.confirm_reset', { n: props.report.title }))) router.delete(route('templates.reports.reset', props.template.id)); };
const move = (i, d) => {
    const cols = form.layout.table.columns;
    const j = i + d;
    if (j < 0 || j >= cols.length) return;
    [cols[i], cols[j]] = [cols[j], cols[i]];
};

// Preview: the visible columns in order with the sample rows.
const sampleByKey = computed(() => Object.fromEntries((props.sample?.columns || []).map((c) => [c.key, c])));
const visible = computed(() => L.value.table.columns.filter((c) => c.visible && sampleByKey.value[c.key]).map((c) => ({ ...c, type: sampleByKey.value[c.key].type })));
const cell = (c, row) => {
    const v = row[c.key];
    if (v === null || v === undefined || v === '') return '';
    return c.type === 'money' ? money(v) : v;
};
const borderCss = computed(() => ({ none: 'none', light: '1px solid #e2e8f0', full: '1px solid #94a3b8' }[L.value.table.borders]));
const pageStyle = computed(() => ({ fontSize: `${L.value.page.font_size * 1.1}px`, padding: `${L.value.page.margin}px`, aspectRatio: L.value.page.orientation === 'landscape' ? '1.414' : '0.707' }));
</script>

<template>
    <AppLayout>
        <Head :title="$t('rtpl.designer_title', { n: report.title })" />
        <PageHeader :title="$t('rtpl.designer_title', { n: report.title })" :subtitle="$t('rtpl.designer_hint')" :crumbs="[{ label: $t('z_templates_index.print_templates'), href: route('templates.index') }, { label: report.title }]">
            <template #actions>
                <a v-if="sample" :href="route('templates.reports.pdf', template.id)" target="_blank" class="px-4 py-2 rounded-xl border border-slate-200 text-xs font-bold" data-report-design-pdf>{{ $t('rtpl.preview_pdf') }}</a>
                <button v-if="$can('admin.templates.delete')" type="button" @click="reset" class="px-4 py-2 rounded-xl border border-rose-200 text-rose-600 text-xs font-bold">{{ $t('rtpl.reset') }}</button>
                <button type="button" @click="save" :disabled="form.processing" class="px-5 py-2 rounded-xl bg-indigo-600 text-white text-xs font-bold disabled:opacity-50" data-report-design-save>{{ $t('rtpl.save') }}</button>
            </template>
        </PageHeader>

        <p v-if="!sample" class="mb-3 rounded-xl bg-amber-50 border border-amber-200 text-amber-800 text-xs p-3">{{ $t('rtpl.no_sample') }}</p>

        <div class="grid grid-cols-1 xl:grid-cols-5 gap-4 text-xs">
            <div class="xl:col-span-2 space-y-3">
                <section class="bg-white border border-slate-200 rounded-2xl p-4 space-y-3">
                    <h3 class="font-black text-slate-700">{{ $t('rtpl.header') }}</h3>
                    <div class="grid grid-cols-2 gap-2">
                        <label class="flex items-center gap-2"><input v-model="L.header.show_logo" type="checkbox" class="rounded border-slate-300" /> {{ $t('rtpl.show_logo') }}</label>
                        <label class="flex items-center gap-2"><input v-model="L.header.show_company" type="checkbox" class="rounded border-slate-300" /> {{ $t('rtpl.show_company') }}</label>
                        <label class="flex items-center gap-2"><input v-model="L.header.show_tax_number" type="checkbox" class="rounded border-slate-300" /> {{ $t('rtpl.show_tax') }}</label>
                        <label class="flex items-center gap-2"><input v-model="L.header.show_date" type="checkbox" class="rounded border-slate-300" /> {{ $t('rtpl.show_date') }}</label>
                        <label class="flex items-center gap-2"><input v-model="L.header.show_subtitle" type="checkbox" class="rounded border-slate-300" /> {{ $t('rtpl.show_subtitle') }}</label>
                    </div>
                    <Field :label="$t('rtpl.title_text')" :hint="$t('rtpl.title_hint')"><input v-model="L.header.title" :class="input" :placeholder="report.title" /></Field>
                    <div class="grid grid-cols-3 gap-2">
                        <Field :label="$t('rtpl.title_align')"><select v-model="L.header.title_align" :class="input"><option value="right">{{ $t('rtpl.right') }}</option><option value="center">{{ $t('rtpl.center') }}</option><option value="left">{{ $t('rtpl.left') }}</option></select></Field>
                        <Field :label="$t('rtpl.title_size')"><input v-model.number="L.header.title_size" type="text" inputmode="decimal" data-num :class="input" class="font-mono" /></Field>
                        <Field :label="$t('rtpl.color')"><input v-model="L.color" type="color" class="h-8 w-full rounded-xl border-slate-200" /></Field>
                    </div>
                </section>

                <section class="bg-white border border-slate-200 rounded-2xl p-4 space-y-3">
                    <h3 class="font-black text-slate-700">{{ $t('rtpl.columns') }}</h3>
                    <p v-if="!L.table.columns.length" class="text-slate-400">{{ $t('rtpl.no_columns') }}</p>
                    <div v-for="(c, i) in L.table.columns" :key="c.key" class="grid grid-cols-12 gap-1.5 items-center" data-design-column>
                        <input v-model="c.visible" type="checkbox" class="col-span-1 rounded border-slate-300" :aria-label="$t('rtpl.visible')" />
                        <input v-model="c.label" :class="input" class="col-span-5" :aria-label="$t('rtpl.heading')" />
                        <input v-model.number="c.width" type="text" inputmode="decimal" data-num :class="input" class="col-span-2 font-mono" :placeholder="$t('rtpl.width')" :aria-label="$t('rtpl.width')" />
                        <select v-model="c.align" :class="input" class="col-span-2" :aria-label="$t('rtpl.align')"><option value="right">{{ $t('rtpl.right') }}</option><option value="center">{{ $t('rtpl.center') }}</option><option value="left">{{ $t('rtpl.left') }}</option></select>
                        <div class="col-span-2 flex justify-end gap-1">
                            <button type="button" class="px-1.5 rounded bg-slate-100" :disabled="i === 0" @click="move(i, -1)" :aria-label="$t('rtpl.up')">▲</button>
                            <button type="button" class="px-1.5 rounded bg-slate-100" :disabled="i === L.table.columns.length - 1" @click="move(i, 1)" :aria-label="$t('rtpl.down')">▼</button>
                        </div>
                    </div>
                    <p class="text-slate-400">{{ $t('rtpl.width_hint') }}</p>
                </section>

                <section class="bg-white border border-slate-200 rounded-2xl p-4 space-y-3">
                    <h3 class="font-black text-slate-700">{{ $t('rtpl.table_style') }}</h3>
                    <div class="grid grid-cols-3 gap-2">
                        <Field :label="$t('rtpl.header_bg')"><input v-model="L.table.header_bg" type="color" class="h-8 w-full rounded-xl border-slate-200" /></Field>
                        <Field :label="$t('rtpl.header_color')"><input v-model="L.table.header_color" type="color" class="h-8 w-full rounded-xl border-slate-200" /></Field>
                        <Field :label="$t('rtpl.total_bg')"><input v-model="L.table.total_bg" type="color" class="h-8 w-full rounded-xl border-slate-200" /></Field>
                    </div>
                    <div class="grid grid-cols-2 gap-2">
                        <Field :label="$t('rtpl.borders')"><select v-model="L.table.borders" :class="input"><option value="none">{{ $t('rtpl.b_none') }}</option><option value="light">{{ $t('rtpl.b_light') }}</option><option value="full">{{ $t('rtpl.b_full') }}</option></select></Field>
                        <label class="flex items-center gap-2 pt-6"><input v-model="L.table.zebra" type="checkbox" class="rounded border-slate-300" /> {{ $t('rtpl.zebra') }}</label>
                    </div>
                </section>

                <section class="bg-white border border-slate-200 rounded-2xl p-4 space-y-3">
                    <h3 class="font-black text-slate-700">{{ $t('rtpl.page') }}</h3>
                    <div class="grid grid-cols-2 md:grid-cols-4 gap-2">
                        <Field :label="$t('rtpl.orientation')"><select v-model="L.page.orientation" :class="input"><option value="portrait">{{ $t('rtpl.portrait') }}</option><option value="landscape">{{ $t('rtpl.landscape') }}</option></select></Field>
                        <Field :label="$t('rtpl.size')"><select v-model="L.page.size" :class="input"><option value="A4">A4</option><option value="A3">A3</option></select></Field>
                        <Field :label="$t('rtpl.margin')"><input v-model.number="L.page.margin" type="text" inputmode="decimal" data-num :class="input" class="font-mono" /></Field>
                        <Field :label="$t('rtpl.font_size')"><input v-model.number="L.page.font_size" type="text" inputmode="decimal" data-num :class="input" class="font-mono" /></Field>
                    </div>
                </section>

                <section class="bg-white border border-slate-200 rounded-2xl p-4 space-y-3">
                    <h3 class="font-black text-slate-700">{{ $t('rtpl.footer') }}</h3>
                    <Field :label="$t('rtpl.footer_text')"><input v-model="L.footer.text" :class="input" /></Field>
                    <label class="flex items-center gap-2"><input v-model="L.footer.show_page_number" type="checkbox" class="rounded border-slate-300" /> {{ $t('rtpl.page_number') }}</label>
                    <div class="grid grid-cols-3 gap-2">
                        <Field v-for="n in 3" :key="n" :label="$t('rtpl.signature_n', { n })"><input v-model="L.footer.signatures[n - 1]" :class="input" /></Field>
                    </div>
                </section>
            </div>

            <!-- Live preview -->
            <div class="xl:col-span-3">
                <div class="sticky top-4">
                    <div class="bg-slate-200 rounded-2xl p-3 overflow-auto max-h-[80vh]">
                        <div class="bg-white shadow mx-auto w-full overflow-hidden" :style="pageStyle" dir="rtl" data-report-preview>
                            <div class="flex items-start justify-between gap-2">
                                <div class="w-1/3">
                                    <div v-if="L.header.show_company" class="font-bold">{{ company.name }}</div>
                                    <div v-if="L.header.show_company && L.header.show_tax_number && company.tax_number" class="text-slate-500">{{ company.tax_number }}</div>
                                </div>
                                <div class="flex-1" :style="{ textAlign: L.header.title_align }">
                                    <div class="font-bold" :style="{ fontSize: `${L.header.title_size}px`, color: L.color }">{{ L.header.title || report.title }}</div>
                                    <div v-if="L.header.show_subtitle && sample" class="text-slate-500">{{ sample.subtitle }}</div>
                                </div>
                                <div class="w-1/4 text-start">
                                    <img v-if="L.header.show_logo && company.logo" :src="company.logo" class="max-h-10" alt="" />
                                    <div v-if="L.header.show_date" class="text-slate-500">{{ new Date().toISOString().slice(0, 16).replace('T', ' ') }}</div>
                                </div>
                            </div>
                            <div class="my-2" :style="{ borderBottom: `2px solid ${L.color}` }"></div>
                            <table v-if="sample" class="w-full" style="border-collapse: collapse;">
                                <thead><tr><th v-for="c in visible" :key="c.key" :style="{ background: L.table.header_bg, color: L.table.header_color, textAlign: c.align, borderBottom: `1px solid ${L.color}`, width: c.width ? `${c.width}%` : undefined, padding: '4px' }">{{ c.label }}</th></tr></thead>
                                <tbody>
                                    <tr v-for="(row, i) in sample.rows" :key="i" :style="{ background: sample.bold.includes(i) ? L.table.total_bg : (L.table.zebra && i % 2 ? '#f8fafc' : 'transparent'), fontWeight: sample.bold.includes(i) ? 'bold' : 'normal' }">
                                        <td v-for="c in visible" :key="c.key" :style="{ textAlign: c.align, borderBottom: borderCss, padding: '4px' }">{{ cell(c, row) }}</td>
                                    </tr>
                                </tbody>
                            </table>
                            <div v-if="L.footer.signatures.filter(Boolean).length" class="flex justify-around mt-8">
                                <div v-for="(s, i) in L.footer.signatures.filter(Boolean)" :key="i" class="text-center border-t border-slate-400 px-6 pt-1">{{ s }}</div>
                            </div>
                            <div class="mt-3 pt-1 border-t border-slate-200 text-slate-500 flex justify-between"><span>{{ L.footer.text }}</span><span v-if="L.footer.show_page_number">1 / 1</span></div>
                        </div>
                    </div>
                    <p class="mt-2 text-slate-500">{{ $t('rtpl.preview_note') }}</p>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
