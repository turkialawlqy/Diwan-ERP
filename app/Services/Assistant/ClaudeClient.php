<?php

namespace App\Services\Assistant;

use App\Services\Assistant\Providers\ProviderClient;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * The Anthropic Messages API over HTTP, with the key the company saved. Requests for the current Opus / Sonnet / Fable
 * models ask the API to continue on its default fallback model when a safety classifier declines one; if the API
 * refuses that option the request is sent once more without it.
 */
class ClaudeClient implements ProviderClient
{
    public const BASE = 'https://api.anthropic.com/v1';

    public const VERSION = '2023-06-01';

    public const FALLBACK_BETA = 'server-side-fallback-2026-07-01';

    public const FALLBACK_MODELS = ['claude-opus-5-5', 'claude-sonnet-5-5', 'claude-fable-5-2'];

    protected function http(string $apiKey, int $timeout = 150)
    {
        return Http::withHeaders(['x-api-key' => $apiKey, 'anthropic-version' => self::VERSION])->acceptJson()->timeout($timeout)->connectTimeout(15);
    }

    /**
     * @param  array{model: string, system: mixed, messages: array, tools?: array, max_tokens?: int}  $body
     *
     * @throws AssistantException
     */
    public function messages(string $apiKey, array $body): array
    {
        $body += ['max_tokens' => 16000];
        $fallback = in_array($body['model'], self::FALLBACK_MODELS, true);

        $response = $fallback
            ? $this->http($apiKey)->withHeaders(['anthropic-beta' => self::FALLBACK_BETA])->post(self::BASE.'/messages', $body + ['fallbacks' => 'default'])
            : $this->http($apiKey)->post(self::BASE.'/messages', $body);
        if ($fallback && $response->status() === 400 && str_contains(strtolower($response->body()), 'fallback')) {
            $response = $this->http($apiKey)->post(self::BASE.'/messages', $body);
        }
        if (! $response->successful()) {
            throw new AssistantException($this->describe($response));
        }

        return (array) $response->json();
    }

    /** Checks the key and the model without spending tokens. @return array{ok: bool, message: string} */
    public function test(string $apiKey, string $model): array
    {
        try {
            $response = $this->http($apiKey, 20)->get(self::BASE.'/models/'.rawurlencode($model));
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => mb_substr($e->getMessage(), 0, 200)];
        }

        return $response->successful()
            ? ['ok' => true, 'message' => (string) ($response->json('display_name') ?: $model)]
            : ['ok' => false, 'message' => $this->describe($response)];
    }

    protected function describe(Response $response): string
    {
        $message = (string) ($response->json('error.message') ?: mb_substr($response->body(), 0, 200));

        return match ($response->status()) {
            401 => __('مفتاح API غير صحيح.'),
            403 => __('المفتاح لا يملك صلاحية استخدام هذا النموذج.'),
            404 => __('النموذج غير موجود.'),
            429 => __('تجاوزت حد الطلبات لدى المزوّد؛ حاول بعد قليل.'),
            default => 'HTTP '.$response->status().': '.$message,
        };
    }
}
