<?php

namespace App\Services\Assistant\Providers;

use App\Services\Assistant\AssistantException;

/**
 * An AI provider the assistant can think with. The agent speaks one shape — the Anthropic Messages one: `system`,
 * `messages` whose content is a string or blocks (text, image, document, tool_use, tool_result) and `tools` with
 * `input_schema` — and gets one shape back: `content` blocks (text / tool_use), `stop_reason` (tool_use, end_turn,
 * refusal) and `usage` (input_tokens, output_tokens). Each provider translates to and from its own API.
 */
interface ProviderClient
{
    /**
     * @param  array{model: string, system: string, messages: array, tools?: array, max_tokens?: int}  $body
     *
     * @throws AssistantException
     */
    public function messages(string $apiKey, array $body): array;

    /** Checks the key and the model without spending tokens. @return array{ok: bool, message: string} */
    public function test(string $apiKey, string $model): array;
}
