<script setup>
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import PageHeader from '@/Components/UI/PageHeader.vue';
import Field from '@/Components/UI/Field.vue';
import Pagination from '@/Components/UI/Pagination.vue';
import SelectCreate from '@/Components/UI/SelectCreate.vue';
import { confirmAction } from '@/composables/useDialog';
import { useUnsavedGuard } from '@/composables/useUnsavedGuard';
import { dateTime } from '@/utils/format';

const { t } = useI18n();
const props = defineProps({
    values: Object, providers: Object, hooks: Object, publicAddress: Boolean, verifyToken: String,
    operations: Array, senders: Array, users: Array, messages: Object, filters: Object, counts: Object,
});

const form = useForm({ ...props.values });
useUnsavedGuard(form);
const opts = { preserveScroll: true };
const secrets = ['assistant_api_key', 'assistant_openai_api_key', 'assistant_gemini_api_key', 'assistant_telegram_token', 'assistant_whatsapp_token', 'assistant_whatsapp_app_secret'];
const save = () => form.put(route('settings.assistant.update'), { ...opts, onSuccess: () => { form.reset(...secrets); form.defaults(); } });
// Each provider keeps its own key; choosing another one proposes its first model.
const provider = computed(() => props.providers[form.assistant_provider] || {});
const pickProvider = () => { form.assistant_model = provider.value.models?.[0] || ''; };
const toggleOperation = (key) => {
    const i = form.assistant_operations.indexOf(key);
    if (i === -1) form.assistant_operations.push(key); else form.assistant_operations.splice(i, 1);
};

// Tests and channel actions use what is saved, so they wait for unsaved changes to be saved first.
const busy = ref('');
const run = (name, url, data) => { busy.value = name; router.post(url, data, { ...opts, onFinish: () => { busy.value = ''; } }); };
const test = (target) => run('test-' + target, route('settings.assistant.test'), { target });
const telegram = (action) => run('telegram-' + action, route('settings.assistant.telegram'), { action });

const copied = ref('');
const copy = async (key, text) => {
    try { await navigator.clipboard.writeText(text); copied.value = key; setTimeout(() => { copied.value = ''; }, 1500); } catch { /* the address stays selectable */ }
};

const senderForm = useForm({ channel: 'telegram', identifier: '', user_id: '', label: '' });
const addSender = () => senderForm.post(route('settings.assistant.senders.store'), { ...opts, onSuccess: () => senderForm.reset('identifier', 'user_id', 'label') });
const toggleSender = (s) => router.put(route('settings.assistant.senders.update', s.id), { is_active: !s.is_active }, opts);
const removeSender = async (s) => {
    if (await confirmAction(t('assistant.delete_sender_confirm'), { danger: true, confirmText: t('assistant.delete') })) router.delete(route('settings.assistant.senders.destroy', s.id), opts);
};
// An unknown sender in the log: one click puts its identifier in the form above.
const allow = (m) => { senderForm.channel = m.channel; senderForm.identifier = m.identifier; senderForm.label = m.sender_name || ''; document.getElementById('assistant-senders')?.scrollIntoView({ behavior: 'smooth' }); };
const known = computed(() => new Set(props.senders.map((s) => s.channel + ':' + s.identifier)));

const filter = (patch) => router.get(route('settings.assistant'), { ...props.filters, ...patch }, { preserveScroll: true, preserveState: true, replace: true });
const retry = (m) => router.post(route('settings.assistant.messages.retry', m.id), {}, opts);
const close = (m) => router.post(route('settings.assistant.messages.close', m.id), {}, opts);

const statusLabels = computed(() => ({
    received: t('assistant.st_received'), processing: t('assistant.st_processing'), needs_info: t('assistant.st_needs_info'), review: t('assistant.st_review'),
    done: t('assistant.st_done'), rejected: t('assistant.st_rejected'), failed: t('assistant.st_failed'),
}));
const statusClass = { received: 'bg-slate-100 text-slate-600', processing: 'bg-sky-50 text-sky-700', needs_info: 'bg-amber-50 text-amber-700', review: 'bg-indigo-50 text-indigo-700', done: 'bg-emerald-50 text-emerald-700', rejected: 'bg-slate-100 text-slate-500', failed: 'bg-rose-50 text-rose-700' };
const channelLabels = computed(() => ({ telegram: t('assistant.telegram'), whatsapp: t('assistant.whatsapp') }));

const input = 'w-full rounded-xl border-slate-200 text-xs';
const card = 'bg-white border border-slate-200 rounded-2xl p-5 space-y-3';
const ghost = 'px-3 py-2 rounded-xl border border-slate-200 font-bold hover:bg-slate-50 disabled:opacity-50';
const aiReady = computed(() => props.values.assistant_enabled && !!props.values[(props.providers[props.values.assistant_provider]?.key || '') + '_set']);
const telegramReady = computed(() => props.values.assistant_telegram_enabled && props.values.assistant_telegram_token_set);
const whatsappReady = computed(() => props.values.assistant_whatsapp_enabled && props.values.assistant_whatsapp_token_set && props.values.assistant_whatsapp_app_secret_set && !!props.values.assistant_whatsapp_phone_id);
</script>

<template>
    <AppLayout>
        <Head :title="$t('assistant.title')" />
        <PageHeader :title="$t('assistant.title')" :subtitle="$t('assistant.subtitle')" :crumbs="[{ label: $t('assistant.settings') }, { label: $t('assistant.title') }]" />

        <!-- Status of each link, with a connection test against what is saved -->
        <div class="grid grid-cols-1 md:grid-cols-3 gap-4 text-xs mb-5" data-assistant-status>
            <div v-for="s in [
                { key: 'ai', title: $t('assistant.ai_provider'), ready: aiReady, detail: values.assistant_model },
                { key: 'telegram', title: $t('assistant.telegram'), ready: telegramReady, detail: values.assistant_telegram_mode === 'pull' ? $t('assistant.mode_pull') : $t('assistant.mode_webhook') },
                { key: 'whatsapp', title: $t('assistant.whatsapp'), ready: whatsappReady, detail: values.assistant_whatsapp_phone_id || '—' },
            ]" :key="s.key" class="bg-white border border-slate-200 rounded-2xl p-4 flex items-center justify-between gap-3">
                <div>
                    <div class="font-black text-slate-700">{{ s.title }}</div>
                    <div class="text-slate-400 mt-0.5" dir="ltr">{{ s.detail }}</div>
                    <span class="inline-block mt-2 px-2 py-0.5 rounded-full font-bold" :class="s.ready ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-500'">{{ s.ready ? $t('assistant.ready') : $t('assistant.not_ready') }}</span>
                </div>
                <button type="button" :class="ghost" :disabled="busy !== '' || form.isDirty" @click="test(s.key)" :data-test="s.key">{{ busy === 'test-' + s.key ? $t('assistant.testing') : $t('assistant.test_connection') }}</button>
            </div>
        </div>
        <p v-if="form.isDirty" class="text-[11px] text-amber-700 font-bold mb-3">{{ $t('assistant.save_before_testing') }}</p>

        <form class="space-y-5 text-xs" @submit.prevent="save">
            <section :class="card">
                <div class="flex items-center justify-between">
                    <h3 class="font-black text-slate-700">{{ $t('assistant.ai_provider') }}</h3>
                    <label class="flex items-center gap-2 font-bold"><input v-model="form.assistant_enabled" type="checkbox" class="rounded" /> {{ $t('assistant.enabled') }}</label>
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                    <Field :label="$t('assistant.provider')"><select v-model="form.assistant_provider" :class="input" @change="pickProvider"><option v-for="(p, key) in providers" :key="key" :value="key">{{ p.label }}</option></select></Field>
                    <Field :label="$t('assistant.model')" :hint="$t('assistant.model_hint')" :error="form.errors.assistant_model"><input v-model="form.assistant_model" type="text" list="assistant-models" :class="input" dir="ltr" autocomplete="off" /><datalist id="assistant-models"><option v-for="m in provider.models || []" :key="m" :value="m"></option></datalist></Field>
                    <Field :key="provider.key" :label="$t('assistant.api_key') + (values[provider.key + '_set'] ? $t('assistant.saved_leave_empty') : '')" :error="form.errors[provider.key]"><input v-model="form[provider.key]" type="password" :class="input" dir="ltr" autocomplete="new-password" /></Field>
                    <Field :label="$t('assistant.instructions')" :hint="$t('assistant.instructions_hint')" class="sm:col-span-3"><textarea v-model="form.assistant_instructions" rows="3" :class="input"></textarea></Field>
                </div>
            </section>

            <section :class="card" data-assistant-operations>
                <h3 class="font-black text-slate-700">{{ $t('assistant.operations') }}</h3>
                <p class="text-slate-500">{{ $t('assistant.operations_hint') }}</p>
                <div class="flex flex-wrap gap-2">
                    <label v-for="o in operations" :key="o.key" class="flex items-center gap-2 px-3 py-2 rounded-xl border cursor-pointer" :class="form.assistant_operations.includes(o.key) ? 'border-indigo-300 bg-indigo-50 text-indigo-800' : 'border-slate-200 text-slate-600'">
                        <input type="checkbox" class="rounded" :checked="form.assistant_operations.includes(o.key)" @change="toggleOperation(o.key)" /> {{ o.label }}
                    </label>
                </div>
            </section>

            <section :class="card" data-assistant-telegram>
                <div class="flex items-center justify-between">
                    <h3 class="font-black text-slate-700">{{ $t('assistant.telegram') }}</h3>
                    <label class="flex items-center gap-2 font-bold"><input v-model="form.assistant_telegram_enabled" type="checkbox" class="rounded" /> {{ $t('assistant.enabled') }}</label>
                </div>
                <p class="text-slate-500">{{ $t('assistant.telegram_hint') }}</p>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <Field :label="$t('assistant.bot_token') + (values.assistant_telegram_token_set ? $t('assistant.saved_leave_empty') : '')" :error="form.errors.assistant_telegram_token"><input v-model="form.assistant_telegram_token" type="password" :class="input" dir="ltr" autocomplete="new-password" /></Field>
                    <Field :label="$t('assistant.receive_mode')">
                        <select v-model="form.assistant_telegram_mode" :class="input"><option value="webhook">{{ $t('assistant.mode_webhook') }}</option><option value="pull">{{ $t('assistant.mode_pull') }}</option></select>
                    </Field>
                </div>
                <div v-if="form.assistant_telegram_mode === 'webhook'" class="space-y-2">
                    <div class="flex items-center gap-2"><span class="font-mono break-all flex-1 bg-slate-50 rounded-xl px-3 py-2" dir="ltr">{{ hooks.telegram }}</span><button type="button" :class="ghost" @click="copy('telegram', hooks.telegram)">{{ copied === 'telegram' ? $t('assistant.copied') : $t('assistant.copy') }}</button></div>
                    <p v-if="!publicAddress" class="text-amber-700 font-bold">{{ $t('assistant.needs_public_address') }}</p>
                    <button type="button" :class="ghost" :disabled="busy !== '' || form.isDirty" @click="telegram('register')" data-telegram-register>{{ $t('assistant.register_webhook') }}</button>
                </div>
                <div v-else class="space-y-2">
                    <p class="text-slate-500">{{ $t('assistant.pull_hint') }}</p>
                    <button type="button" :class="ghost" :disabled="busy !== '' || form.isDirty" @click="telegram('pull')" data-telegram-pull>{{ busy === 'telegram-pull' ? $t('assistant.pulling') : $t('assistant.pull_now') }}</button>
                </div>
            </section>

            <section :class="card" data-assistant-whatsapp>
                <div class="flex items-center justify-between">
                    <h3 class="font-black text-slate-700">{{ $t('assistant.whatsapp_cloud') }}</h3>
                    <label class="flex items-center gap-2 font-bold"><input v-model="form.assistant_whatsapp_enabled" type="checkbox" class="rounded" /> {{ $t('assistant.enabled') }}</label>
                </div>
                <p class="text-slate-500">{{ $t('assistant.whatsapp_hint') }}</p>
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                    <Field :label="$t('assistant.phone_number_id')" :error="form.errors.assistant_whatsapp_phone_id"><input v-model="form.assistant_whatsapp_phone_id" type="text" inputmode="numeric" data-num :class="input" dir="ltr" /></Field>
                    <Field :label="$t('assistant.access_token') + (values.assistant_whatsapp_token_set ? $t('assistant.saved_leave_empty') : '')"><input v-model="form.assistant_whatsapp_token" type="password" :class="input" dir="ltr" autocomplete="new-password" /></Field>
                    <Field :label="$t('assistant.app_secret') + (values.assistant_whatsapp_app_secret_set ? $t('assistant.saved_leave_empty') : '')"><input v-model="form.assistant_whatsapp_app_secret" type="password" :class="input" dir="ltr" autocomplete="new-password" /></Field>
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div><div class="font-bold text-slate-600 mb-1">{{ $t('assistant.callback_url') }}</div><div class="flex items-center gap-2"><span class="font-mono break-all flex-1 bg-slate-50 rounded-xl px-3 py-2" dir="ltr">{{ hooks.whatsapp }}</span><button type="button" :class="ghost" @click="copy('whatsapp', hooks.whatsapp)">{{ copied === 'whatsapp' ? $t('assistant.copied') : $t('assistant.copy') }}</button></div></div>
                    <div><div class="font-bold text-slate-600 mb-1">{{ $t('assistant.verify_token') }}</div><div class="flex items-center gap-2"><span class="font-mono break-all flex-1 bg-slate-50 rounded-xl px-3 py-2" dir="ltr">{{ verifyToken }}</span><button type="button" :class="ghost" @click="copy('verify', verifyToken)">{{ copied === 'verify' ? $t('assistant.copied') : $t('assistant.copy') }}</button></div></div>
                </div>
                <p v-if="!publicAddress" class="text-amber-700 font-bold">{{ $t('assistant.needs_public_address') }}</p>
            </section>

            <div class="flex justify-end"><button type="submit" :disabled="form.processing" class="px-5 py-2.5 rounded-xl bg-indigo-600 text-white font-bold" data-save>{{ $t('assistant.save') }}</button></div>
        </form>

        <!-- Who may write to the system -->
        <section id="assistant-senders" :class="card + ' mt-5 text-xs'" data-assistant-senders>
            <h3 class="font-black text-slate-700">{{ $t('assistant.allowed_senders') }}</h3>
            <p class="text-slate-500">{{ $t('assistant.senders_hint') }}</p>
            <div class="overflow-x-auto">
                <table class="w-full">
                    <thead><tr class="text-slate-400 text-start"><th class="py-2 text-start">{{ $t('assistant.channel') }}</th><th class="text-start">{{ $t('assistant.identifier') }}</th><th class="text-start">{{ $t('assistant.system_user') }}</th><th class="text-start">{{ $t('assistant.note') }}</th><th></th></tr></thead>
                    <tbody>
                        <tr v-for="s in senders" :key="s.id" class="border-t border-slate-100" :class="s.is_active ? '' : 'opacity-50'">
                            <td class="py-2">{{ channelLabels[s.channel] }}</td>
                            <td class="font-mono" dir="ltr">{{ s.identifier }}</td>
                            <td>{{ s.user }}</td>
                            <td>{{ s.label }}</td>
                            <td class="text-end whitespace-nowrap">
                                <button type="button" class="text-indigo-600 font-bold me-3" @click="toggleSender(s)">{{ s.is_active ? $t('assistant.suspend') : $t('assistant.activate') }}</button>
                                <button type="button" class="text-rose-600 font-bold" @click="removeSender(s)">{{ $t('assistant.delete') }}</button>
                            </td>
                        </tr>
                        <tr v-if="!senders.length"><td colspan="5" class="py-4 text-center text-slate-400">{{ $t('assistant.no_senders') }}</td></tr>
                    </tbody>
                </table>
            </div>
            <div class="grid grid-cols-1 sm:grid-cols-5 gap-3 items-end pt-2 border-t border-slate-100">
                <Field :label="$t('assistant.channel')"><select v-model="senderForm.channel" :class="input"><option value="telegram">{{ $t('assistant.telegram') }}</option><option value="whatsapp">{{ $t('assistant.whatsapp') }}</option></select></Field>
                <Field :label="senderForm.channel === 'whatsapp' ? $t('assistant.whatsapp_number') : $t('assistant.telegram_id')" :error="senderForm.errors.identifier"><input v-model="senderForm.identifier" type="text" inputmode="numeric" data-num :class="input" dir="ltr" /></Field>
                <Field :label="$t('assistant.system_user')" :error="senderForm.errors.user_id"><SelectCreate v-model="senderForm.user_id" :options="users" label="name" /></Field>
                <Field :label="$t('assistant.note')"><input v-model="senderForm.label" :class="input" /></Field>
                <button type="button" :disabled="senderForm.processing || !senderForm.identifier || !senderForm.user_id" class="px-4 py-2 rounded-xl bg-indigo-600 text-white font-bold disabled:opacity-50" @click="addSender" data-add-sender>{{ $t('assistant.add_sender') }}</button>
            </div>
        </section>

        <!-- What was received and what became of it -->
        <section :class="card + ' mt-5 text-xs'" data-assistant-log>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <h3 class="font-black text-slate-700">{{ $t('assistant.message_log') }}</h3>
                <div class="flex flex-wrap gap-2">
                    <select :value="filters.channel || ''" :class="input + ' w-auto'" @change="filter({ channel: $event.target.value || undefined, page: undefined })">
                        <option value="">{{ $t('assistant.all_channels') }}</option><option value="telegram">{{ $t('assistant.telegram') }}</option><option value="whatsapp">{{ $t('assistant.whatsapp') }}</option>
                    </select>
                    <select :value="filters.status || ''" :class="input + ' w-auto'" @change="filter({ status: $event.target.value || undefined, page: undefined })">
                        <option value="">{{ $t('assistant.all_statuses') }}</option>
                        <option v-for="(label, key) in statusLabels" :key="key" :value="key">{{ label }} ({{ counts[key] || 0 }})</option>
                    </select>
                </div>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full">
                    <thead><tr class="text-slate-400"><th class="py-2 text-start">{{ $t('assistant.time') }}</th><th class="text-start">{{ $t('assistant.sender') }}</th><th class="text-start">{{ $t('assistant.message') }}</th><th class="text-start">{{ $t('assistant.status') }}</th><th class="text-start">{{ $t('assistant.outcome') }}</th><th></th></tr></thead>
                    <tbody>
                        <tr v-for="m in messages.data" :key="m.id" class="border-t border-slate-100 align-top">
                            <td class="py-2 whitespace-nowrap text-slate-500">{{ dateTime(m.created_at) }}<div class="text-slate-400">{{ channelLabels[m.channel] }}</div></td>
                            <td>{{ m.user || m.sender_name || '—' }}<div class="font-mono text-slate-400" dir="ltr">{{ m.identifier }}</div></td>
                            <td class="max-w-xs"><p class="whitespace-pre-line break-words line-clamp-4">{{ m.body }}</p><a v-if="m.file" :href="m.file" target="_blank" class="text-indigo-600 font-bold">{{ $t('assistant.open_file') }}</a></td>
                            <td><span class="px-2 py-0.5 rounded-full font-bold whitespace-nowrap" :class="statusClass[m.status]">{{ statusLabels[m.status] }}</span></td>
                            <td class="max-w-sm">
                                <div v-for="(r, i) in m.results || []" :key="i"><Link v-if="r.url" :href="r.url" class="text-indigo-600 font-bold">{{ r.label }} {{ r.number }}</Link><span v-else class="font-bold">{{ r.label }} {{ r.number }}</span></div>
                                <p v-if="m.reply" class="text-slate-500 whitespace-pre-line break-words line-clamp-4">{{ m.reply }}</p>
                                <p v-if="m.error" class="text-rose-600 break-words">{{ m.error }}</p>
                            </td>
                            <td class="text-end whitespace-nowrap">
                                <button v-if="m.status === 'rejected' && !known.has(m.channel + ':' + m.identifier)" type="button" class="text-indigo-600 font-bold me-3" @click="allow(m)">{{ $t('assistant.allow_sender') }}</button>
                                <button v-if="['failed', 'rejected', 'received'].includes(m.status)" type="button" class="text-indigo-600 font-bold me-3" @click="retry(m)">{{ $t('assistant.retry') }}</button>
                                <button v-if="m.status === 'review'" type="button" class="text-slate-500 font-bold" @click="close(m)">{{ $t('assistant.close_message') }}</button>
                            </td>
                        </tr>
                        <tr v-if="!messages.data.length"><td colspan="6" class="py-6 text-center text-slate-400">{{ $t('assistant.no_messages') }}</td></tr>
                    </tbody>
                </table>
            </div>
            <Pagination :paginator="messages" />
        </section>
    </AppLayout>
</template>
