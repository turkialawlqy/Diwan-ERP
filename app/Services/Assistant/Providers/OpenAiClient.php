<?php

namespace App\Services\Assistant\Providers;

use App\Services\Assistant\AssistantException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/** OpenAI (Chat Completions with function tools; photos as image parts, PDF files as file parts). */
class OpenAiClient implements ProviderClient
{
    public const BASE = 'https://api.openai.com/v1';

    protected function http(string $apiKey, int $timeout = 150)
    {
        return Http::withToken($apiKey)->acceptJson()->timeout($timeout)->connectTimeout(15);
    }

    public function messages(string $apiKey, array $body): array
    {
        $payload = ['model' => $body['model'], 'messages' => $this->toMessages((string) $body['system'], $body['messages']), 'max_completion_tokens' => $body['max_tokens'] ?? 16000];
        if (! empty($body['tools'])) {
            $payload['tools'] = array_map(fn ($t) => ['type' => 'function', 'function' => ['name' => $t['name'], 'description' => $t['description'], 'parameters' => $t['input_schema']]], $body['tools']);
        }
        $response = $this->http($apiKey)->post(self::BASE.'/chat/completions', $payload);
        if (! $response->successful()) {
            throw new AssistantException($this->describe($response));
        }

        $choice = (array) $response->json('choices.0');
        $message = (array) ($choice['message'] ?? []);
        $content = [];
        if (is_string($message['content'] ?? null) && $message['content'] !== '') {
            $content[] = ['type' => 'text', 'text' => $message['content']];
        }
        foreach ((array) ($message['tool_calls'] ?? []) as $call) {
            $content[] = ['type' => 'tool_use', 'id' => $call['id'], 'name' => $call['function']['name'] ?? '', 'input' => json_decode((string) ($call['function']['arguments'] ?? '{}'), true) ?: []];
        }
        $refused = ! empty($message['refusal']) || ($choice['finish_reason'] ?? '') === 'content_filter';

        return [
            'content' => $content,
            'stop_reason' => $refused ? 'refusal' : (! empty($message['tool_calls']) ? 'tool_use' : 'end_turn'),
            'usage' => ['input_tokens' => (int) $response->json('usage.prompt_tokens'), 'output_tokens' => (int) $response->json('usage.completion_tokens')],
        ];
    }

    /** The agent's turns as chat messages: tool results become `tool` messages, tool calls go on the assistant message. */
    protected function toMessages(string $system, array $messages): array
    {
        $out = [['role' => 'system', 'content' => $system]];
        foreach ($messages as $message) {
            if (is_string($message['content'])) {
                $out[] = ['role' => $message['role'], 'content' => $message['content']];

                continue;
            }
            if ($message['role'] === 'assistant') {
                $text = implode("\n", array_map(fn ($b) => $b['text'], array_filter($message['content'], fn ($b) => ($b['type'] ?? '') === 'text')));
                $calls = array_values(array_map(
                    fn ($b) => ['id' => $b['id'], 'type' => 'function', 'function' => ['name' => $b['name'], 'arguments' => json_encode($b['input'], JSON_UNESCAPED_UNICODE)]],
                    array_filter($message['content'], fn ($b) => ($b['type'] ?? '') === 'tool_use'),
                ));
                $out[] = ['role' => 'assistant', 'content' => $text !== '' ? $text : null] + ($calls ? ['tool_calls' => $calls] : []);

                continue;
            }
            $parts = [];
            foreach ($message['content'] as $block) {
                switch ($block['type'] ?? '') {
                    case 'tool_result':
                        $out[] = ['role' => 'tool', 'tool_call_id' => $block['tool_use_id'], 'content' => (string) $block['content']];
                        break;
                    case 'text':
                        $parts[] = ['type' => 'text', 'text' => $block['text']];
                        break;
                    case 'image':
                        $parts[] = ['type' => 'image_url', 'image_url' => ['url' => 'data:'.$block['source']['media_type'].';base64,'.$block['source']['data']]];
                        break;
                    case 'document':
                        $parts[] = ['type' => 'file', 'file' => ['filename' => 'document.pdf', 'file_data' => 'data:application/pdf;base64,'.$block['source']['data']]];
                        break;
                }
            }
            if ($parts) {
                $out[] = ['role' => 'user', 'content' => $parts];
            }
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

        return $response->successful() ? ['ok' => true, 'message' => (string) ($response->json('id') ?: $model)] : ['ok' => false, 'message' => $this->describe($response)];
    }

    protected function describe(Response $response): string
    {
        return match ($response->status()) {
            401 => __('مفتاح API غير صحيح.'),
            403 => __('المفتاح لا يملك صلاحية استخدام هذا النموذج.'),
            404 => __('النموذج غير موجود.'),
            429 => __('تجاوزت حد الطلبات لدى المزوّد؛ حاول بعد قليل.'),
            default => 'HTTP '.$response->status().': '.(string) ($response->json('error.message') ?: mb_substr($response->body(), 0, 200)),
        };
    }
}
