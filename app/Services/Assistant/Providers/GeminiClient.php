<?php

namespace App\Services\Assistant\Providers;

use App\Services\Assistant\AssistantException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/** Google Gemini (generateContent with function declarations; photos and PDF files as inline data). */
class GeminiClient implements ProviderClient
{
    public const BASE = 'https://generativelanguage.googleapis.com/v1beta';

    protected function http(string $apiKey, int $timeout = 150)
    {
        return Http::withHeaders(['x-goog-api-key' => $apiKey])->acceptJson()->timeout($timeout)->connectTimeout(15);
    }

    public function messages(string $apiKey, array $body): array
    {
        $payload = [
            'systemInstruction' => ['parts' => [['text' => (string) $body['system']]]],
            'contents' => $this->toContents($body['messages']),
            'generationConfig' => ['maxOutputTokens' => $body['max_tokens'] ?? 16000],
        ];
        if (! empty($body['tools'])) {
            $payload['tools'] = [['functionDeclarations' => array_map(fn ($t) => ['name' => $t['name'], 'description' => $t['description'], 'parameters' => $this->schema($t['input_schema'])], $body['tools'])]];
        }
        $response = $this->http($apiKey)->post(self::BASE.'/models/'.rawurlencode($body['model']).':generateContent', $payload);
        if (! $response->successful()) {
            throw new AssistantException($this->describe($response));
        }

        $content = [];
        foreach ((array) $response->json('candidates.0.content.parts') as $i => $part) {
            // The part goes back to Gemini exactly as it came (it may carry a thought signature the next turn needs).
            if (isset($part['functionCall'])) {
                $content[] = ['type' => 'tool_use', 'id' => 'call_'.$i.'_'.substr(md5(json_encode($part)), 0, 8), 'name' => $part['functionCall']['name'] ?? '', 'input' => (array) ($part['functionCall']['args'] ?? []), '_part' => $part];
            } elseif (isset($part['text']) && empty($part['thought'])) {
                $content[] = ['type' => 'text', 'text' => $part['text'], '_part' => $part];
            }
        }
        $calls = array_filter($content, fn ($b) => $b['type'] === 'tool_use');
        $blocked = $response->json('promptFeedback.blockReason') || in_array($response->json('candidates.0.finishReason'), ['SAFETY', 'PROHIBITED_CONTENT', 'BLOCKLIST'], true);

        return [
            'content' => $content,
            'stop_reason' => $blocked && ! $content ? 'refusal' : ($calls ? 'tool_use' : 'end_turn'),
            'usage' => ['input_tokens' => (int) $response->json('usageMetadata.promptTokenCount'), 'output_tokens' => (int) $response->json('usageMetadata.candidatesTokenCount')],
        ];
    }

    /** The agent's turns as Gemini contents; a tool result names its function, found from the call that asked for it. */
    protected function toContents(array $messages): array
    {
        $names = [];
        $out = [];
        foreach ($messages as $message) {
            $role = $message['role'] === 'assistant' ? 'model' : 'user';
            if (is_string($message['content'])) {
                $out[] = ['role' => $role, 'parts' => [['text' => $message['content']]]];

                continue;
            }
            $parts = [];
            foreach ($message['content'] as $block) {
                switch ($block['type'] ?? '') {
                    case 'text':
                        $parts[] = $block['_part'] ?? ['text' => $block['text']];
                        break;
                    case 'image':
                    case 'document':
                        $parts[] = ['inlineData' => ['mimeType' => $block['source']['media_type'], 'data' => $block['source']['data']]];
                        break;
                    case 'tool_use':
                        $names[$block['id']] = $block['name'];
                        $parts[] = $block['_part'] ?? ['functionCall' => ['name' => $block['name'], 'args' => (object) $block['input']]];
                        break;
                    case 'tool_result':
                        $parts[] = ['functionResponse' => ['name' => $names[$block['tool_use_id']] ?? 'unknown', 'response' => ['result' => json_decode((string) $block['content'], true) ?? (string) $block['content']]]];
                        break;
                }
            }
            if ($parts) {
                $out[] = ['role' => $role, 'parts' => $parts];
            }
        }

        return $out;
    }

    /** JSON Schema as Gemini's function parameters take it: one upper-case type, `nullable` instead of a null type. */
    protected function schema(array $schema): array
    {
        $out = [];
        $type = $schema['type'] ?? null;
        if (is_array($type)) {
            $out['nullable'] = in_array('null', $type, true);
            $type = collect($type)->first(fn ($t) => $t !== 'null');
        }
        if ($type) {
            $out['type'] = strtoupper($type);
        }
        foreach (['description', 'required'] as $key) {
            if (isset($schema[$key])) {
                $out[$key] = $schema[$key];
            }
        }
        if (isset($schema['enum'])) {
            $out['enum'] = array_values(array_filter($schema['enum'], fn ($v) => $v !== null));
        }
        if (isset($schema['properties'])) {
            $out['properties'] = array_map(fn ($p) => $this->schema($p), $schema['properties']);
        }
        if (isset($schema['items'])) {
            $out['items'] = $this->schema($schema['items']);
        }

        return $out;
    }

    public function test(string $apiKey, string $model): array
    {
        try {
            $response = $this->http($apiKey, 20)->get(self::BASE.'/models/'.rawurlencode($model));
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => mb_substr($e->getMessage(), 0, 200)];
        }

        return $response->successful() ? ['ok' => true, 'message' => (string) ($response->json('displayName') ?: $model)] : ['ok' => false, 'message' => $this->describe($response)];
    }

    protected function describe(Response $response): string
    {
        $message = (string) ($response->json('error.message') ?: mb_substr($response->body(), 0, 200));

        return match (true) {
            in_array($response->status(), [401, 403], true) || str_contains($message, 'API key not valid') => __('مفتاح API غير صحيح.'),
            $response->status() === 404 => __('النموذج غير موجود.'),
            $response->status() === 429 => __('تجاوزت حد الطلبات لدى المزوّد؛ حاول بعد قليل.'),
            default => 'HTTP '.$response->status().': '.$message,
        };
    }
}
