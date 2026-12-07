<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessAssistantMessage;
use App\Models\AssistantMessage;
use App\Models\AssistantSender;
use App\Models\User;
use App\Services\Assistant\AssistantException;
use App\Services\Assistant\AssistantInbox;
use App\Services\Assistant\AssistantSettings;
use App\Services\Assistant\Channels\TelegramChannel;
use App\Services\Assistant\Channels\WhatsAppChannel;
use App\Services\Assistant\OperationRegistry;
use App\Services\TenantManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * «الإعدادات ← المساعد الذكي»: the whole link is managed here with no file to edit — the AI provider, the Telegram bot
 * and the WhatsApp number, who may write to the system, which operations are on, and the log of what was received.
 */
class AssistantSettingsController extends Controller
{
    public function __construct(protected AssistantSettings $settings, protected AssistantInbox $inbox) {}

    protected function company()
    {
        return app(TenantManager::class)->getCompany();
    }

    public function index(Request $request)
    {
        $company = $this->company();
        $messages = AssistantMessage::with('user:id,name')
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))
            ->when($request->filled('channel'), fn ($q) => $q->where('channel', $request->input('channel')))
            ->latest('id')->paginate(25)->withQueryString()
            ->through(fn (AssistantMessage $m) => $m->only(['id', 'channel', 'identifier', 'sender_name', 'body', 'status', 'operation', 'results', 'reply', 'error', 'input_tokens', 'output_tokens', 'created_at'])
                + ['user' => $m->user?->name, 'reference' => $m->reference(), 'file' => $m->attachment_path ? route('settings.assistant.messages.file', $m->id) : null]);

        return Inertia::render('Settings/Assistant', [
            'values' => $this->settings->values($company),
            'providers' => collect(AssistantSettings::PROVIDERS)->map(fn ($p) => ['label' => $p['label'], 'key' => $p['key'], 'models' => $p['models']]),
            'hooks' => $this->settings->hookUrls($company),
            'publicAddress' => str_starts_with(url('/'), 'https://'),
            'verifyToken' => $this->settings->generated($company, 'assistant_whatsapp_verify_token'),
            'operations' => collect(OperationRegistry::all())->map(fn ($o) => ['key' => $o->key(), 'label' => __($o->label())])->values(),
            'senders' => AssistantSender::with('user:id,name')->orderBy('channel')->orderBy('id')->get()->map(fn ($s) => $s->only(['id', 'channel', 'identifier', 'label', 'is_active', 'user_id']) + ['user' => $s->user?->name]),
            'users' => User::where('company_id', $company->id)->where('status', 'active')->orderBy('name')->get(['id', 'name']),
            'messages' => $messages,
            'filters' => $request->only(['status', 'channel']),
            'counts' => AssistantMessage::selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status'),
        ]);
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'assistant_enabled' => 'boolean',
            'assistant_provider' => ['required', Rule::in(array_keys(AssistantSettings::PROVIDERS))],
            'assistant_model' => ['required', 'string', 'max:80', 'regex:/^[A-Za-z0-9._:\-]+$/'],
            'assistant_instructions' => 'nullable|string|max:4000',
            'assistant_operations' => 'array',
            'assistant_operations.*' => ['string', Rule::in(array_keys(OperationRegistry::all()))],
            'assistant_api_key' => 'nullable|string|max:500',
            'assistant_openai_api_key' => 'nullable|string|max:500',
            'assistant_gemini_api_key' => 'nullable|string|max:500',
            'assistant_telegram_enabled' => 'boolean',
            'assistant_telegram_mode' => 'required|in:webhook,pull',
            'assistant_telegram_token' => ['nullable', 'string', 'max:200', 'regex:/^\d+:[A-Za-z0-9_\-]+$/'],
            'assistant_whatsapp_enabled' => 'boolean',
            'assistant_whatsapp_phone_id' => ['nullable', 'string', 'max:40', 'regex:/^\d+$/'],
            'assistant_whatsapp_token' => 'nullable|string|max:1000',
            'assistant_whatsapp_app_secret' => 'nullable|string|max:200',
        ]);
        $this->settings->save($this->company(), $data + ['assistant_operations' => []]);

        return back()->with('success', __('حُفظت إعدادات المساعد الذكي'));
    }

    /** Asks the provider or the channel whether the saved settings work. */
    public function test(Request $request)
    {
        $target = $request->validate(['target' => 'required|in:ai,telegram,whatsapp'])['target'];
        $company = $this->company();
        try {
            $result = match ($target) {
                'ai' => $this->settings->apiKey($company) === ''
                    ? ['ok' => false, 'message' => __('لم يُحفظ مفتاح API لمزوّد الذكاء الاصطناعي.')]
                    : $this->settings->client($company)->test($this->settings->apiKey($company), $this->settings->model($company)),
                'telegram' => app(TelegramChannel::class)->test($company),
                'whatsapp' => app(WhatsAppChannel::class)->test($company),
            };
        } catch (AssistantException $e) {
            $result = ['ok' => false, 'message' => $e->getMessage()];
        }

        return $result['ok'] ? back()->with('success', __('الاتصال يعمل: :name', ['name' => $result['message']])) : back()->withErrors(['test_'.$target => __('فشل الاتصال: :reason', ['reason' => $result['message']])]);
    }

    /** Telegram: register this company's webhook address with the bot, or pull the waiting messages now. */
    public function telegram(Request $request)
    {
        $action = $request->validate(['action' => 'required|in:register,pull'])['action'];
        $company = $this->company();
        try {
            if ($action === 'register') {
                $result = app(TelegramChannel::class)->registerWebhook($company);

                return $result['ok'] ? back()->with('success', __('سُجّل عنوان الـWebhook لدى تيليجرام')) : back()->withErrors(['test_telegram' => $result['message']]);
            }
            $count = $this->inbox->pullTelegram($company);

            return back()->with('success', __('سُحبت :n رسالة من تيليجرام', ['n' => $count]));
        } catch (AssistantException $e) {
            return back()->withErrors(['test_telegram' => $e->getMessage()]);
        }
    }

    public function storeSender(Request $request)
    {
        $company = $this->company();
        $data = $request->validate([
            'channel' => 'required|in:telegram,whatsapp',
            'identifier' => 'required|string|max:60',
            'user_id' => ['required', Rule::exists('users', 'id')->where('company_id', $company->id)],
            'label' => 'nullable|string|max:120',
        ]);
        $data['identifier'] = $data['channel'] === 'whatsapp' ? WhatsAppChannel::digits($data['identifier']) : trim($data['identifier']);
        if (! preg_match('/^\d{5,20}$/', $data['identifier'])) {
            return back()->withErrors(['identifier' => $data['channel'] === 'whatsapp' ? __('اكتب الرقم بالصيغة الدولية، أرقامًا فقط (مثل 9665XXXXXXXX).') : __('معرّف تيليجرام رقم؛ يظهر في السجل عند أول رسالة يرسلها صاحبه للبوت.')]);
        }
        AssistantSender::updateOrCreate(['channel' => $data['channel'], 'identifier' => $data['identifier']], ['user_id' => $data['user_id'], 'label' => $data['label'] ?? null, 'is_active' => true]);

        return back()->with('success', __('أُضيف المرسل'));
    }

    public function updateSender(Request $request, AssistantSender $sender)
    {
        $sender->update($request->validate(['is_active' => 'required|boolean']));

        return back()->with('success', $sender->is_active ? __('فُعّل المرسل') : __('أُوقف المرسل'));
    }

    public function destroySender(AssistantSender $sender)
    {
        $sender->delete();

        return back()->with('success', __('حُذف المرسل'));
    }

    /** Runs a failed or refused message again (after the sender was allowed, or the key fixed). */
    public function retry(AssistantMessage $message)
    {
        if (! in_array($message->status, ['failed', 'rejected', 'received'], true)) {
            return back()->withErrors(['message' => __('هذه الرسالة عولجت؛ لا تُعاد.')]);
        }
        $message->update(['status' => 'received', 'error' => null]);
        ProcessAssistantMessage::dispatchAfterResponse($message->id);

        return back()->with('success', __('تُعاد معالجة الرسالة الآن؛ حدّث الصفحة بعد لحظات'));
    }

    /** A message waiting for review that needs nothing more (entered by hand, or not wanted). */
    public function close(AssistantMessage $message)
    {
        if ($message->status === 'review') {
            $message->update(['status' => 'done']);
        }

        return back()->with('success', __('أُغلقت الرسالة'));
    }

    public function file(AssistantMessage $message)
    {
        abort_unless($message->attachment_path && Storage::disk('local')->exists($message->attachment_path), 404);

        return Storage::disk('local')->response($message->attachment_path, $message->attachment_name ?: 'file', ['Content-Type' => $message->attachment_mime, 'X-Content-Type-Options' => 'nosniff']);
    }
}
