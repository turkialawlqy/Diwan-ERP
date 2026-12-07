<?php

namespace App\Jobs;

use App\Services\Assistant\AssistantInbox;
use Illuminate\Foundation\Bus\Dispatchable;

/**
 * Processes a received message right after the webhook has answered the provider (dispatchAfterResponse), so the
 * provider is never kept waiting for the AI model. A message left behind is picked up by `erp:assistant`.
 */
class ProcessAssistantMessage
{
    use Dispatchable;

    public function __construct(public int $messageId) {}

    public function handle(AssistantInbox $inbox): void
    {
        ignore_user_abort(true);
        $inbox->process($this->messageId);
    }
}
