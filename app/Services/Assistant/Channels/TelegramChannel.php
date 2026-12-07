<?php

namespace App\Services\Assistant\Channels;

use App\Models\Company;
use App\Services\Assistant\AssistantException;
use App\Services\Assistant\AssistantSettings;
use Illuminate\Support\Facades\Http;

/** Telegram Bot API: updates arrive on the webhook (or are pulled with getUpdates where the server has no public address). */
class TelegramChannel implements Channel
{
    public const BASE = 'https://api.telegram.org';

    public function __construct(protected AssistantSettings $settings) {}

    protected function token(Company $company): string
    {
        $token = $this->settings->get($company, 'assistant_telegram_token');
        if ($token === '') {
            throw new AssistantException(__('لم يُحفظ رمز بوت تيليجرام.'));
        }

        return $token;
    }

    protected function call(Company $company, string $method, array $params = [], int $timeout = 20)
    {
        return Http::timeout($timeout)->connectTimeout(10)->post(self::BASE.'/bot'.$this->token($company).'/'.$method, $params);
    }

    public function parse(array $payload): array
    {
        $message = $payload['message'] ?? null;
        if (! is_array($message) || ($message['chat']['type'] ?? 'private') !== 'private' || empty($message['from']['id'])) {
            return []; // only direct messages to the bot: a group has no single accountable sender
        }
        $file = null;
        if (! empty($message['photo']) && is_array($message['photo'])) {
            $photo = end($message['photo']); // the largest size
            $file = ['ref' => $photo['file_id'], 'mime' => 'image/jpeg', 'name' => 'photo.jpg', 'size' => $photo['file_size'] ?? null];
        } elseif (! empty($message['document']['file_id'])) {
            $file = ['ref' => $message['document']['file_id'], 'mime' => $message['document']['mime_type'] ?? '', 'name' => $message['document']['file_name'] ?? 'file', 'size' => $message['document']['file_size'] ?? null];
        }
        $body = $message['text'] ?? $message['caption'] ?? null;
        if ($body === null && $file === null) {
            return [];
        }

        return [[
            'external_id' => $message['chat']['id'].':'.$message['message_id'],
            'identifier' => (string) $message['from']['id'],
            'sender_name' => trim(($message['from']['first_name'] ?? '').' '.($message['from']['last_name'] ?? '')) ?: ($message['from']['username'] ?? null),
            'body' => $body,
            'file' => $file,
        ]];
    }

    public function download(Company $company, array $file): ?array
    {
        $mime = (string) ($file['mime'] ?? '');
        if (! isset(self::MIMES[$mime])) {
            throw new AssistantException(__('نوع الملف غير مدعوم؛ أرسل صورة أو ملف PDF.'));
        }
        if ((int) ($file['size'] ?? 0) > self::MAX_BYTES) {
            throw new AssistantException(__('الملف أكبر من 15 ميجابايت.'));
        }
        $info = $this->call($company, 'getFile', ['file_id' => $file['ref']]);
        $path = $info->json('result.file_path');
        if (! $info->successful() || ! $path) {
            throw new AssistantException(__('تعذّر تنزيل الملف من تيليجرام.'));
        }
        $response = Http::timeout(60)->get(self::BASE.'/file/bot'.$this->token($company).'/'.$path);
        if (! $response->successful() || strlen($response->body()) > self::MAX_BYTES) {
            throw new AssistantException(__('تعذّر تنزيل الملف من تيليجرام.'));
        }

        return ['contents' => $response->body(), 'mime' => $mime, 'name' => (string) ($file['name'] ?? 'file')];
    }

    public function send(Company $company, string $to, string $text): bool
    {
        try {
            return $this->call($company, 'sendMessage', ['chat_id' => $to, 'text' => mb_substr($text, 0, 4000)])->successful();
        } catch (\Throwable) {
            return false;
        }
    }

    public function test(Company $company): array
    {
        try {
            $response = $this->call($company, 'getMe');
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => mb_substr($e->getMessage(), 0, 200)];
        }

        return $response->successful() && $response->json('ok')
            ? ['ok' => true, 'message' => '@'.$response->json('result.username')]
            : ['ok' => false, 'message' => (string) ($response->json('description') ?: 'HTTP '.$response->status())];
    }

    /** Tells Telegram where to deliver updates, signed with our secret. @return array{ok: bool, message: string} */
    public function registerWebhook(Company $company): array
    {
        $url = $this->settings->hookUrls($company)['telegram'];
        if (! str_starts_with($url, 'https://')) {
            return ['ok' => false, 'message' => __('تيليجرام يقبل عنوان HTTPS عامًا فقط؛ فعّل الوصول عن بُعد أو اختر وضع «السحب».')];
        }
        try {
            $response = $this->call($company, 'setWebhook', ['url' => $url, 'secret_token' => $this->settings->generated($company, 'assistant_telegram_secret'), 'allowed_updates' => ['message']]);
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => mb_substr($e->getMessage(), 0, 200)];
        }

        return ['ok' => (bool) $response->json('ok'), 'message' => (string) ($response->json('description') ?: 'HTTP '.$response->status())];
    }

    /**
     * Pull mode: asks Telegram for the updates since the last one seen (a webhook, if any, is removed first: Telegram
     * serves one or the other).
     *
     * @return array<int, array> updates
     */
    public function pull(Company $company): array
    {
        $offset = (int) $company->setting('assistant_telegram_offset', 0);
        $response = $this->call($company, 'getUpdates', ['offset' => $offset, 'timeout' => 0, 'allowed_updates' => ['message']], 30);
        if ($response->status() === 409) {
            $this->call($company, 'deleteWebhook');
            $response = $this->call($company, 'getUpdates', ['offset' => $offset, 'timeout' => 0, 'allowed_updates' => ['message']], 30);
        }
        if (! $response->successful() || ! $response->json('ok')) {
            throw new AssistantException((string) ($response->json('description') ?: 'HTTP '.$response->status()));
        }
        $updates = (array) $response->json('result');
        if ($updates) {
            $company->setSetting('assistant_telegram_offset', (string) (max(array_column($updates, 'update_id')) + 1), AssistantSettings::GROUP);
        }

        return $updates;
    }
}
