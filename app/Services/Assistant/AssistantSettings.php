<?php

namespace App\Services\Assistant;

use App\Models\Company;
use App\Models\CompanySetting;
use App\Services\Assistant\Providers\GeminiClient;
use App\Services\Assistant\Providers\OpenAiClient;
use App\Services\Assistant\Providers\ProviderClient;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

/**
 * Everything the assistant needs is set from «الإعدادات ← المساعد الذكي» and kept in the company's settings: the AI
 * provider with its key and model, the Telegram bot, the WhatsApp Cloud API number, and which operations are on.
 * Secrets are stored encrypted and never sent back to the page.
 */
class AssistantSettings
{
    public const GROUP = 'assistant';

    public const SECRETS = ['assistant_api_key', 'assistant_openai_api_key', 'assistant_gemini_api_key', 'assistant_telegram_token', 'assistant_telegram_secret', 'assistant_whatsapp_token', 'assistant_whatsapp_app_secret', 'assistant_whatsapp_verify_token'];

    /** Secrets the administrator types (the others are generated here). */
    public const TYPED_SECRETS = ['assistant_api_key', 'assistant_openai_api_key', 'assistant_gemini_api_key', 'assistant_telegram_token', 'assistant_whatsapp_token', 'assistant_whatsapp_app_secret'];

    public const FIELDS = ['assistant_enabled', 'assistant_provider', 'assistant_model', 'assistant_instructions', 'assistant_operations',
        'assistant_telegram_enabled', 'assistant_telegram_mode', 'assistant_whatsapp_enabled', 'assistant_whatsapp_phone_id'];

    /**
     * The AI providers to choose from. Each keeps its own key, so switching does not lose one. `models` are suggestions:
     * the model is typed freely (a provider's newer model works without a change here) and «اختبار الاتصال» checks it.
     */
    public const PROVIDERS = [
        'anthropic' => ['label' => 'Anthropic Claude', 'client' => ClaudeClient::class, 'key' => 'assistant_api_key', 'models' => ['claude-opus-5-5', 'claude-sonnet-5-5', 'claude-haiku-5-5', 'claude-fable-5-2']],
        'openai' => ['label' => 'OpenAI (ChatGPT)', 'client' => OpenAiClient::class, 'key' => 'assistant_openai_api_key', 'models' => ['gpt-5', 'gpt-5-mini', 'gpt-4.1']],
        'gemini' => ['label' => 'Google Gemini', 'client' => GeminiClient::class, 'key' => 'assistant_gemini_api_key', 'models' => ['gemini-2.5-pro', 'gemini-2.5-flash']],
    ];

    public const DEFAULT_MODEL = 'claude-opus-5-5';

    public function provider(Company $company): string
    {
        $provider = $this->get($company, 'assistant_provider', 'anthropic');

        return isset(self::PROVIDERS[$provider]) ? $provider : 'anthropic';
    }

    public function client(Company $company): ProviderClient
    {
        return app(self::PROVIDERS[$this->provider($company)]['client']);
    }

    /** The key saved for the provider in use. */
    public function apiKey(Company $company): string
    {
        return $this->get($company, self::PROVIDERS[$this->provider($company)]['key']);
    }

    public function get(Company $company, string $key, string $default = ''): string
    {
        $value = (string) $company->setting($key, '');
        if ($value !== '' && in_array($key, self::SECRETS, true)) {
            try {
                return Crypt::decryptString($value);
            } catch (DecryptException) {
                return '';
            }
        }

        return $value === '' ? $default : $value;
    }

    public function on(Company $company, string $key): bool
    {
        return $this->get($company, $key) === '1';
    }

    public function set(Company $company, string $key, string $value): void
    {
        $company->setSetting($key, $value !== '' && in_array($key, self::SECRETS, true) ? Crypt::encryptString($value) : $value, self::GROUP);
    }

    public function model(Company $company): string
    {
        return $this->get($company, 'assistant_model', self::PROVIDERS[$this->provider($company)]['models'][0]);
    }

    /** @return array<int, string> keys of the operations switched on (all of them until the administrator chooses) */
    public function operations(Company $company): array
    {
        $stored = $company->setting('assistant_operations', null);
        if ($stored === null) {
            return array_keys(OperationRegistry::all());
        }

        return array_values(array_intersect(array_filter(explode(',', (string) $stored)), array_keys(OperationRegistry::all())));
    }

    /** For the settings page: a secret is never sent back, only whether one is saved. */
    public function values(Company $company): array
    {
        $out = [
            'assistant_enabled' => $this->on($company, 'assistant_enabled'),
            'assistant_provider' => $this->provider($company),
            'assistant_model' => $this->model($company),
            'assistant_instructions' => $this->get($company, 'assistant_instructions'),
            'assistant_operations' => $this->operations($company),
            'assistant_telegram_enabled' => $this->on($company, 'assistant_telegram_enabled'),
            'assistant_telegram_mode' => $this->get($company, 'assistant_telegram_mode', 'webhook'),
            'assistant_whatsapp_enabled' => $this->on($company, 'assistant_whatsapp_enabled'),
            'assistant_whatsapp_phone_id' => $this->get($company, 'assistant_whatsapp_phone_id'),
        ];
        foreach (self::TYPED_SECRETS as $key) {
            $out[$key] = '';
            $out[$key.'_set'] = $this->get($company, $key) !== '';
        }

        return $out;
    }

    public function save(Company $company, array $data): void
    {
        foreach (self::FIELDS as $key) {
            if (! array_key_exists($key, $data)) {
                continue;
            }
            $value = $data[$key];
            $value = is_array($value) ? implode(',', $value) : (is_bool($value) ? ($value ? '1' : '0') : trim((string) ($value ?? '')));
            $this->set($company, $key, $value);
        }
        foreach (self::TYPED_SECRETS as $key) {
            $value = trim((string) ($data[$key] ?? ''));
            if ($value !== '') { // left empty: the saved secret stays
                $this->set($company, $key, $value);
            }
        }
    }

    /** The unguessable part of this company's webhook addresses, made on first use. */
    public function hookKey(Company $company): string
    {
        $key = (string) $company->setting('assistant_hook_key', '');
        if ($key === '') {
            $key = Str::lower(Str::random(40));
            $company->setSetting('assistant_hook_key', $key, self::GROUP);
        }

        return $key;
    }

    /** A generated secret (Telegram's webhook secret, WhatsApp's verify token), made on first use. */
    public function generated(Company $company, string $key): string
    {
        $value = $this->get($company, $key);
        if ($value === '') {
            $value = Str::random(48);
            $this->set($company, $key, $value);
        }

        return $value;
    }

    public function companyByHookKey(string $key): ?Company
    {
        if (strlen($key) < 32) {
            return null;
        }
        $id = CompanySetting::withoutGlobalScopes()->where('key', 'assistant_hook_key')->where('value', $key)->value('company_id');

        return $id ? Company::find($id) : null;
    }

    /** @return array{telegram: string, whatsapp: string} */
    public function hookUrls(Company $company): array
    {
        $key = $this->hookKey($company);

        return ['telegram' => route('assistant.hooks.telegram', $key), 'whatsapp' => route('assistant.hooks.whatsapp', $key)];
    }
}
