<?php

namespace App\Console\Commands;

use App\Models\AssistantMessage;
use App\Models\Company;
use App\Services\Assistant\AssistantInbox;
use App\Services\Assistant\AssistantSettings;
use App\Services\TenantManager;
use Illuminate\Console\Command;

class RunAssistant extends Command
{
    protected $signature = 'erp:assistant';

    protected $description = 'AI assistant: pull Telegram messages for companies in pull mode and process messages left unprocessed';

    public function handle(TenantManager $tenants, AssistantSettings $settings, AssistantInbox $inbox): int
    {
        // A message whose processing died (server restart) is reported as failed instead of staying «processing» for ever.
        AssistantMessage::withoutGlobalScopes()->where('status', 'processing')->where('updated_at', '<', now()->subMinutes(15))
            ->update(['status' => 'failed', 'error' => 'Processing was interrupted.']);

        // Received but never processed (the response ended before the work started).
        AssistantMessage::withoutGlobalScopes()->where('status', 'received')->where('created_at', '<', now()->subMinute())->orderBy('id')->limit(50)->pluck('id')
            ->each(fn ($id) => $this->guard(fn () => $inbox->process($id), "message {$id}"));

        Company::query()->where('status', '!=', 'suspended')->lazyById(100)->each(function (Company $company) use ($tenants, $settings, $inbox) {
            if (! $settings->on($company, 'assistant_telegram_enabled') || $settings->get($company, 'assistant_telegram_mode', 'webhook') !== 'pull') {
                return;
            }
            $this->guard(function () use ($tenants, $company, $inbox) {
                $n = $tenants->runAs($company, fn () => $inbox->pullTelegram($company));
                if ($n) {
                    $this->line("{$company->name}: {$n}");
                }
            }, $company->name);
        });

        return self::SUCCESS;
    }

    /** One company's or message's failure must not stop the others. */
    protected function guard(callable $work, string $what): void
    {
        try {
            $work();
        } catch (\Throwable $e) {
            report($e);
            $this->error($what.': '.$e->getMessage());
        }
    }
}
