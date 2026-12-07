<?php

namespace App\Services\Assistant;

use App\Models\AssistantMessage;
use App\Models\AssistantSender;
use App\Models\Company;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\User;
use App\Services\ActiveBranch;
use App\Services\Assistant\Channels\Channel;
use App\Services\Assistant\Channels\TelegramChannel;
use App\Services\Assistant\Channels\WhatsAppChannel;
use App\Services\TenantManager;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Incoming messages: each is stored once (a provider may deliver it again), then processed — the sender is matched to
 * an allowed sender and its user, the file is fetched, the AI agent records the document as that user, and the answer
 * goes back on the same channel. Whatever happens is written on the message for the log.
 */
class AssistantInbox
{
    public const CHANNELS = ['telegram' => TelegramChannel::class, 'whatsapp' => WhatsAppChannel::class];

    public function __construct(protected AssistantSettings $settings, protected AssistantAgent $agent, protected TenantManager $tenants) {}

    public function channel(string $name): Channel
    {
        return app(self::CHANNELS[$name]);
    }

    /**
     * Stores what a webhook (or a pull) delivered. Must run inside the company (TenantManager::runAs).
     *
     * @return array<int, AssistantMessage> the new ones (already seen messages are skipped)
     */
    public function receive(string $channel, array $payload): array
    {
        $new = [];
        foreach ($this->channel($channel)->parse($payload) as $incoming) {
            $message = AssistantMessage::firstOrCreate(
                ['channel' => $channel, 'external_id' => mb_substr($incoming['external_id'], 0, 120)],
                ['identifier' => mb_substr($incoming['identifier'], 0, 60), 'sender_name' => $incoming['sender_name'] ? mb_substr($incoming['sender_name'], 0, 120) : null,
                    'body' => $incoming['body'] !== null ? mb_substr($incoming['body'], 0, 8000) : null, 'meta' => $incoming['file'] ? ['file' => $incoming['file']] : null, 'status' => 'received'],
            );
            if ($message->wasRecentlyCreated) {
                $new[] = $message;
            }
        }

        return $new;
    }

    /** Processes one stored message; safe to call twice (only a message still «received» is taken). */
    public function process(int $messageId): void
    {
        $message = AssistantMessage::withoutGlobalScopes()->find($messageId);
        $company = $message ? Company::find($message->company_id) : null;
        if (! $company || AssistantMessage::withoutGlobalScopes()->whereKey($messageId)->where('status', 'received')->update(['status' => 'processing']) !== 1) {
            return;
        }
        @set_time_limit(300);

        $this->tenants->runAs($company, function () use ($company, $message) {
            $message->refresh();
            $previousUser = auth()->user();
            $session = request()->hasSession() ? request()->session() : null;
            $branchChoice = $session?->pull(ActiveBranch::SESSION_KEY); // the linked user's own default branch applies, not the viewer's choice
            try {
                $this->run($company, $message);
            } catch (\Throwable $e) {
                $known = $e instanceof AssistantException;
                if (! $known) {
                    Log::error('assistant message failed', ['message' => $message->id, 'error' => $e->getMessage()]);
                }
                $reply = $known ? $e->getMessage() : __('تعذّرت معالجة رسالتك الآن؛ حاول لاحقًا أو تواصل مع مدير النظام.');
                $this->finish($company, $message, 'failed', $reply, ['error' => mb_substr($e->getMessage(), 0, 1000)]);
            } finally {
                $previousUser ? auth()->setUser($previousUser) : auth()->guard()->forgetUser();
                if ($branchChoice !== null) {
                    $session->put(ActiveBranch::SESSION_KEY, $branchChoice);
                }
            }
        });
    }

    protected function run(Company $company, AssistantMessage $message): void
    {
        $sender = AssistantSender::where('channel', $message->channel)->where('identifier', $message->identifier)->where('is_active', true)->first();
        $user = $sender ? User::where('company_id', $company->id)->where('status', 'active')->find($sender->user_id) : null;
        if (! $user) {
            // An unknown sender costs no AI call, and is told their identifier once in a while so the administrator can allow it.
            $recently = AssistantMessage::where('channel', $message->channel)->where('identifier', $message->identifier)->where('status', 'rejected')->where('created_at', '>=', now()->subMinutes(10))->exists();
            $this->finish($company, $message, 'rejected', $recently ? null : __('هذا الحساب غير مسجَّل في النظام. أرسل هذا المعرّف لمدير النظام لإضافتك: :id', ['id' => $message->identifier]),
                ['error' => __('مرسل غير مسموح')]);

            return;
        }
        $message->update(['user_id' => $user->id]);
        if (! $this->settings->on($company, 'assistant_enabled')) {
            throw new AssistantException(__('المساعد الذكي غير مفعّل حاليًا.'));
        }

        $this->fetchFile($company, $message);

        auth()->setUser($user);
        $enabled = $this->settings->operations($company);
        $operations = array_filter(OperationRegistry::all(), fn ($o) => in_array($o->key(), $enabled, true) && $o->available($user, $company));
        if (! $operations) {
            throw new AssistantException(__('لا توجد عمليات متاحة لحسابك عبر المساعد.'));
        }

        $outcome = $this->agent->handle($company, $message, $user, $operations);
        $results = $outcome['results'];
        $review = collect($results)->firstWhere('review', true);
        $this->finish($company, $message, ! $results ? 'needs_info' : ($review ? 'review' : 'done'), $outcome['reply'], [
            'operation' => $results[0]['operation'] ?? null,
            'results' => array_map(fn ($r) => ['operation' => $r['operation'], 'label' => $r['label'], 'number' => $r['number'], 'url' => $r['url'] ?? null], $results) ?: null,
            'payload' => $review['payload'] ?? null,
            'input_tokens' => $outcome['input_tokens'], 'output_tokens' => $outcome['output_tokens'],
        ]);
    }

    /** Downloads the message's photo / PDF into the company's private storage. */
    protected function fetchFile(Company $company, AssistantMessage $message): void
    {
        $file = $message->meta['file'] ?? null;
        if (! $file || $message->attachment_path) {
            return;
        }
        $downloaded = $this->channel($message->channel)->download($company, $file);
        if (! $downloaded) {
            return;
        }
        $path = "companies/{$company->id}/assistant/".Str::uuid().'.'.Channel::MIMES[$downloaded['mime']];
        Storage::disk('local')->put($path, $downloaded['contents']);
        $message->update(['attachment_path' => $path, 'attachment_mime' => $downloaded['mime'], 'attachment_name' => mb_substr($downloaded['name'], 0, 255)]);
    }

    protected function finish(Company $company, AssistantMessage $message, string $status, ?string $reply, array $extra = []): void
    {
        $message->update(['status' => $status, 'reply' => $reply, 'processed_at' => now()] + $extra);
        if ($reply !== null && $reply !== '') {
            $this->channel($message->channel)->send($company, $message->identifier, $reply);
        }
    }

    /**
     * A supplier invoice waiting for review, shaped for the purchase-invoice form (null when there is none).
     *
     * @return array{message_id: int, reference: string, file: ?string, data: array, supplier: ?array, products: array}|null
     */
    public function prefill(int $messageId): ?array
    {
        $message = $messageId ? AssistantMessage::where('status', 'review')->where('operation', 'supplier_invoice')->find($messageId) : null;
        if (! $message || ! is_array($message->payload)) {
            return null;
        }
        $data = $message->payload;
        $productIds = collect($data['items'] ?? [])->pluck('product_id')->filter()->unique()->values();

        return [
            'message_id' => $message->id,
            'reference' => $message->reference(),
            'file' => $message->attachment_path ? route('settings.assistant.messages.file', $message->id, false) : null,
            'data' => $data,
            'supplier' => empty($data['supplier_id']) ? null : Supplier::find($data['supplier_id'], ['id', 'name', 'company_name', 'tax_number', 'phone', 'current_balance']),
            'products' => Product::whereIn('id', $productIds)->get(['id', 'name_ar', 'name_en', 'sku', 'barcode', 'purchase_price', 'selling_price', 'tax_rate']),
        ];
    }

    /** The reviewer saved the real document: the message is done and points at it. */
    public function completed(int $messageId, string $label, string $number, string $url): void
    {
        $message = $messageId ? AssistantMessage::where('status', 'review')->find($messageId) : null;
        $message?->update(['status' => 'done', 'results' => array_merge($message->results ?? [], [['operation' => $message->operation, 'label' => $label, 'number' => $number, 'url' => $url]])]);
    }

    /** Pull mode for Telegram (no public address needed). Must run inside the company. @return int new messages */
    public function pullTelegram(Company $company): int
    {
        $new = [];
        foreach (app(TelegramChannel::class)->pull($company) as $update) {
            array_push($new, ...$this->receive('telegram', (array) $update));
        }
        foreach ($new as $message) {
            $this->process($message->id);
        }

        return count($new);
    }
}
