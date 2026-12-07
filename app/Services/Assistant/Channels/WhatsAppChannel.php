<?php

namespace App\Services\Assistant\Channels;

use App\Models\Company;
use App\Services\Assistant\AssistantException;
use App\Services\Assistant\AssistantSettings;
use Illuminate\Support\Facades\Http;

/** WhatsApp Business Cloud API (Meta): messages arrive on the webhook signed with the app secret. */
class WhatsAppChannel implements Channel
{
    public const BASE = 'https://graph.facebook.com/v21.0';

    public function __construct(protected AssistantSettings $settings) {}

    protected function http(Company $company, int $timeout = 20)
    {
        $token = $this->settings->get($company, 'assistant_whatsapp_token');
        if ($token === '') {
            throw new AssistantException(__('لم يُحفظ رمز الوصول لواتساب.'));
        }

        return Http::withToken($token)->acceptJson()->timeout($timeout)->connectTimeout(10);
    }

    public function parse(array $payload): array
    {
        $out = [];
        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                $value = $change['value'] ?? [];
                $names = collect($value['contacts'] ?? [])->mapWithKeys(fn ($c) => [(string) ($c['wa_id'] ?? '') => $c['profile']['name'] ?? null]);
                foreach ((array) ($value['messages'] ?? []) as $message) {
                    $type = $message['type'] ?? '';
                    $file = null;
                    if (in_array($type, ['image', 'document'], true) && ! empty($message[$type]['id'])) {
                        $file = ['ref' => $message[$type]['id'], 'mime' => strtok((string) ($message[$type]['mime_type'] ?? ''), ';'), 'name' => $message[$type]['filename'] ?? ($type === 'image' ? 'photo.jpg' : 'file')];
                    }
                    $body = $message['text']['body'] ?? $message[$type]['caption'] ?? null;
                    if (empty($message['id']) || empty($message['from']) || ($body === null && $file === null)) {
                        continue;
                    }
                    $out[] = ['external_id' => (string) $message['id'], 'identifier' => self::digits((string) $message['from']), 'sender_name' => $names[(string) $message['from']] ?? null, 'body' => $body, 'file' => $file];
                }
            }
        }

        return $out;
    }

    /** A number as WhatsApp writes it: digits only, country code first. */
    public static function digits(string $number): string
    {
        $digits = preg_replace('/\D+/', '', $number);

        return str_starts_with($digits, '00') ? substr($digits, 2) : $digits;
    }

    public function download(Company $company, array $file): ?array
    {
        $mime = (string) ($file['mime'] ?? '');
        if (! isset(self::MIMES[$mime])) {
            throw new AssistantException(__('نوع الملف غير مدعوم؛ أرسل صورة أو ملف PDF.'));
        }
        $info = $this->http($company)->get(self::BASE.'/'.$file['ref']);
        $url = (string) $info->json('url');
        // The file is fetched from Meta's own hosts only, with the access token.
        $host = (string) parse_url($url, PHP_URL_HOST);
        if (! $info->successful() || ! str_starts_with($url, 'https://') || ! preg_match('/(^|\.)(facebook\.com|fbcdn\.net|whatsapp\.net|fbsbx\.com)$/', $host)) {
            throw new AssistantException(__('تعذّر تنزيل الملف من واتساب.'));
        }
        if ((int) $info->json('file_size') > self::MAX_BYTES) {
            throw new AssistantException(__('الملف أكبر من 15 ميجابايت.'));
        }
        $response = $this->http($company, 60)->get($url);
        if (! $response->successful() || strlen($response->body()) > self::MAX_BYTES) {
            throw new AssistantException(__('تعذّر تنزيل الملف من واتساب.'));
        }

        return ['contents' => $response->body(), 'mime' => $mime, 'name' => (string) ($file['name'] ?? 'file')];
    }

    public function send(Company $company, string $to, string $text): bool
    {
        $phoneId = $this->settings->get($company, 'assistant_whatsapp_phone_id');
        if ($phoneId === '') {
            return false;
        }
        try {
            return $this->http($company)->post(self::BASE.'/'.$phoneId.'/messages', ['messaging_product' => 'whatsapp', 'to' => $to, 'type' => 'text', 'text' => ['body' => mb_substr($text, 0, 4000)]])->successful();
        } catch (\Throwable) {
            return false;
        }
    }

    public function test(Company $company): array
    {
        $phoneId = $this->settings->get($company, 'assistant_whatsapp_phone_id');
        if ($phoneId === '') {
            return ['ok' => false, 'message' => __('أدخل معرّف رقم الهاتف (Phone number ID).')];
        }
        try {
            $response = $this->http($company)->get(self::BASE.'/'.$phoneId, ['fields' => 'display_phone_number,verified_name']);
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => mb_substr($e->getMessage(), 0, 200)];
        }

        return $response->successful()
            ? ['ok' => true, 'message' => trim($response->json('verified_name').' '.$response->json('display_phone_number'))]
            : ['ok' => false, 'message' => (string) ($response->json('error.message') ?: 'HTTP '.$response->status())];
    }
}
