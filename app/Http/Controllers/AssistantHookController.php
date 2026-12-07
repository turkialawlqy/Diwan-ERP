<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessAssistantMessage;
use App\Models\Company;
use App\Services\Assistant\AssistantInbox;
use App\Services\Assistant\AssistantSettings;
use App\Services\TenantManager;
use Illuminate\Http\Request;

/**
 * Where Telegram and WhatsApp deliver messages. No session or login: the address carries the company's unguessable key,
 * and each provider proves itself — Telegram with the secret we registered, WhatsApp with an HMAC of the body made with
 * the app secret. The message is stored and answered at once; the AI work happens after the response.
 */
class AssistantHookController extends Controller
{
    public function __construct(protected AssistantSettings $settings, protected AssistantInbox $inbox, protected TenantManager $tenants) {}

    protected function company(string $key, string $channel): Company
    {
        $company = $this->settings->companyByHookKey($key);
        abort_unless($company && $this->settings->on($company, "assistant_{$channel}_enabled"), 404);

        return $company;
    }

    public function telegram(Request $request, string $key)
    {
        $company = $this->company($key, 'telegram');
        $secret = $this->settings->get($company, 'assistant_telegram_secret');
        abort_unless($secret !== '' && hash_equals($secret, (string) $request->header('X-Telegram-Bot-Api-Secret-Token')), 403);

        return $this->accept($company, 'telegram', (array) $request->json()->all());
    }

    /** Meta's one-time check of the address when the webhook is saved in the app dashboard. */
    public function whatsappVerify(Request $request, string $key)
    {
        $company = $this->company($key, 'whatsapp');
        $token = $this->settings->get($company, 'assistant_whatsapp_verify_token');
        abort_unless($request->query('hub_mode') === 'subscribe' && $token !== '' && hash_equals($token, (string) $request->query('hub_verify_token')), 403);

        return response((string) $request->query('hub_challenge'), 200)->header('Content-Type', 'text/plain');
    }

    public function whatsapp(Request $request, string $key)
    {
        $company = $this->company($key, 'whatsapp');
        $secret = $this->settings->get($company, 'assistant_whatsapp_app_secret');
        $signature = (string) $request->header('X-Hub-Signature-256');
        abort_unless($secret !== '' && hash_equals('sha256='.hash_hmac('sha256', $request->getContent(), $secret), $signature), 403);

        return $this->accept($company, 'whatsapp', (array) $request->json()->all());
    }

    protected function accept(Company $company, string $channel, array $payload)
    {
        $new = $this->tenants->runAs($company, fn () => $this->inbox->receive($channel, $payload));
        foreach ($new as $message) {
            ProcessAssistantMessage::dispatchAfterResponse($message->id);
        }

        // A complete, closed response: the provider has its answer while the message is processed after it.
        return response('ok', 200)->header('Content-Type', 'text/plain')->header('Content-Length', '2')->header('Connection', 'close');
    }
}
