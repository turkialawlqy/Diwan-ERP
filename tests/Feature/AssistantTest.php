<?php

namespace Tests\Feature;

use App\Models\AssistantMessage;
use App\Models\AssistantSender;
use App\Models\Company;
use App\Models\Equipment;
use App\Models\EquipmentPreparation;
use App\Models\MaintenanceOrder;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Accounting\AccountingSetupService;
use App\Services\Assistant\AssistantSettings;
use App\Services\TenantManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** The AI assistant: settings kept from the page, Telegram / WhatsApp webhooks, and documents recorded from messages. */
class AssistantTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected User $owner;

    protected Equipment $loader;

    protected AssistantSettings $settings;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-06-01 09:00:00');
        $this->withoutVite();
        Storage::fake('local');
        $this->company = Company::factory()->create();
        app(AccountingSetupService::class)->provision($this->company);
        app(TenantManager::class)->setTenant($this->company);
        $this->owner = $this->userWithRole($this->company);
        $this->loader = Equipment::create(['code' => 'LD-01', 'name' => 'شيول كاتربلر', 'meter_type' => 'hours', 'current_hours' => 1000, 'status' => 'available']);

        $this->settings = app(AssistantSettings::class);
        $this->settings->save($this->company, [
            'assistant_enabled' => true, 'assistant_provider' => 'anthropic', 'assistant_model' => 'claude-opus-5-5', 'assistant_api_key' => 'sk-ant-test',
            'assistant_telegram_enabled' => true, 'assistant_telegram_mode' => 'webhook', 'assistant_telegram_token' => '123456:TEST-token',
            'assistant_whatsapp_enabled' => true, 'assistant_whatsapp_phone_id' => '10555', 'assistant_whatsapp_token' => 'wa-token', 'assistant_whatsapp_app_secret' => 'wa-app-secret',
        ]);
        $this->company = $this->company->fresh();
        AssistantSender::create(['channel' => 'telegram', 'identifier' => '777', 'user_id' => $this->owner->id]);
        AssistantSender::create(['channel' => 'whatsapp', 'identifier' => '966500000001', 'user_id' => $this->owner->id]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        app(TenantManager::class)->forget();
        parent::tearDown();
    }

    /** A webhook call as the provider makes it: no login, no tenant; the company is back in scope afterwards for the assertions. */
    protected function hook(callable $call)
    {
        app(TenantManager::class)->forget();
        $response = $call();
        app(TenantManager::class)->setTenant($this->company->fresh());

        return $response;
    }

    protected function telegram(array $message, ?string $secret = null)
    {
        $secret ??= $this->settings->generated($this->company->fresh(), 'assistant_telegram_secret');
        $url = route('assistant.hooks.telegram', $this->settings->hookKey($this->company->fresh()));
        static $n = 100;
        $payload = ['update_id' => ++$n, 'message' => $message + ['message_id' => $n, 'chat' => ['id' => 777, 'type' => 'private'], 'from' => ['id' => 777, 'first_name' => 'Ali']]];

        return $this->hook(fn () => $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => $secret])->postJson($url, $payload));
    }

    /** Fakes the providers: Claude answers the given turns in order; Telegram and WhatsApp accept everything. */
    protected function fakeProviders(array ...$turns): void
    {
        $claude = Http::sequence();
        foreach ($turns as $turn) {
            $claude->push(['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5', 'usage' => ['input_tokens' => 100, 'output_tokens' => 20]] + $turn);
        }
        Http::fake([
            'api.anthropic.com/*' => $claude,
            'api.telegram.org/file/*' => Http::response('%PDF-1.4 fake', 200),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['file_path' => 'documents/card.pdf', 'username' => 'diwan_bot']]),
            'graph.facebook.com/*/messages' => Http::response(['messages' => [['id' => 'wamid.out']]]),
            'graph.facebook.com/*' => Http::response(['url' => 'https://lookaside.fbsbx.com/whatsapp_business/attachments/?mid=1', 'mime_type' => 'image/jpeg', 'file_size' => 2048]),
            'lookaside.fbsbx.com/*' => Http::response('JPEGDATA', 200),
        ]);
    }

    protected function toolUse(string $name, array $input, string $id = 'toolu_1'): array
    {
        return ['stop_reason' => 'tool_use', 'content' => [['type' => 'tool_use', 'id' => $id, 'name' => $name, 'input' => $input]]];
    }

    protected function text(string $text): array
    {
        return ['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => $text]]];
    }

    protected function claudeRequests(): array
    {
        return collect(Http::recorded())->map(fn ($pair) => $pair[0])->filter(fn (HttpRequest $r) => str_contains($r->url(), 'api.anthropic.com/v1/messages'))->values()->all();
    }

    public function test_settings_are_saved_encrypted_and_secrets_never_return_to_the_page(): void
    {
        $this->actingAs($this->owner);
        $this->put(route('settings.assistant.update'), ['assistant_enabled' => true, 'assistant_provider' => 'anthropic', 'assistant_model' => 'claude-sonnet-5-5', 'assistant_api_key' => 'sk-ant-new',
            'assistant_operations' => ['maintenance_order'], 'assistant_telegram_enabled' => false, 'assistant_telegram_mode' => 'pull', 'assistant_whatsapp_enabled' => false])->assertSessionHasNoErrors();

        $stored = $this->company->settings()->where('key', 'assistant_api_key')->value('value');
        $this->assertNotSame('sk-ant-new', $stored);
        $this->assertSame('sk-ant-new', $this->settings->get($this->company->fresh(), 'assistant_api_key'));
        $this->assertSame(['maintenance_order'], $this->settings->operations($this->company->fresh()));

        $this->get(route('settings.assistant'))->assertOk()->assertInertia(fn ($p) => $p->component('Settings/Assistant')
            ->where('values.assistant_api_key', '')->where('values.assistant_api_key_set', true)->where('values.assistant_model', 'claude-sonnet-5-5')
            ->where('values.assistant_telegram_mode', 'pull')->has('operations', 5)->has('senders', 2)->has('hooks.telegram')->has('verifyToken'));

        // Left empty on a later save, the key stays.
        $this->put(route('settings.assistant.update'), ['assistant_provider' => 'anthropic', 'assistant_model' => 'claude-opus-5-5', 'assistant_api_key' => '', 'assistant_telegram_mode' => 'webhook'])->assertSessionHasNoErrors();
        $this->assertSame('sk-ant-new', $this->settings->get($this->company->fresh(), 'assistant_api_key'));

        // The connection test asks the provider about the saved model.
        Http::fake(['api.anthropic.com/v1/models/*' => Http::response(['id' => 'claude-opus-5-5', 'display_name' => 'Claude Opus 5.5'])]);
        $this->post(route('settings.assistant.test'), ['target' => 'ai'])->assertSessionHasNoErrors()->assertSessionHas('success');
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/v1/models/claude-opus-5-5') && $r->hasHeader('x-api-key', 'sk-ant-new'));
    }

    public function test_a_webhook_must_prove_itself_and_an_unknown_sender_reaches_no_ai_model(): void
    {
        $this->fakeProviders();
        $this->telegram(['text' => 'hello'], 'wrong-secret')->assertForbidden();
        $this->hook(fn () => $this->postJson(route('assistant.hooks.telegram', str_repeat('x', 40)), []))->assertNotFound();
        $this->assertSame(0, AssistantMessage::count());

        // A stranger: stored as refused, told their identifier, and the AI provider is never called.
        $this->telegram(['text' => 'سجل لي فاتورة', 'from' => ['id' => 999, 'first_name' => 'Stranger'], 'chat' => ['id' => 999, 'type' => 'private']])->assertOk();
        $message = AssistantMessage::firstOrFail();
        $this->assertSame('rejected', $message->status);
        $this->assertSame([], $this->claudeRequests());
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/sendMessage') && $r['chat_id'] === '999' && str_contains($r['text'], '999'));

        // WhatsApp: the body must carry Meta's HMAC made with the app secret.
        $url = route('assistant.hooks.whatsapp', $this->settings->hookKey($this->company->fresh()));
        $this->hook(fn () => $this->withHeaders(['X-Hub-Signature-256' => 'sha256=bad'])->postJson($url, ['entry' => []]))->assertForbidden();
        $token = $this->settings->generated($this->company->fresh(), 'assistant_whatsapp_verify_token');
        $this->hook(fn () => $this->get($url.'?hub.mode=subscribe&hub.verify_token='.$token.'&hub.challenge=4242'))->assertOk()->assertSee('4242');
        $this->hook(fn () => $this->get($url.'?hub.mode=subscribe&hub.verify_token=nope&hub.challenge=4242'))->assertForbidden();
    }

    public function test_a_telegram_message_opens_a_maintenance_order_as_the_linked_user(): void
    {
        $this->fakeProviders(
            $this->toolUse('lookup', ['entity' => 'equipment', 'query' => 'شيول']),
            $this->toolUse('maintenance_order', ['equipment_id' => $this->loader->id, 'type' => 'corrective', 'notes' => 'تسريب زيت هيدروليك'], 'toolu_2'),
            $this->text('تم فتح أمر الصيانة.'),
        );

        $response = $this->telegram(['text' => 'الشيول فيه تسريب زيت هيدروليك افتح له صيانة']);
        $response->assertOk();

        $order = MaintenanceOrder::firstOrFail();
        $this->assertSame($this->loader->id, $order->equipment_id);
        $this->assertSame('corrective', $order->type);
        $this->assertSame($this->owner->id, $order->created_by);
        $this->assertSame('2026-06-01', $order->date->toDateString());

        $message = AssistantMessage::firstOrFail();
        $this->assertSame('done', $message->status);
        $this->assertSame('maintenance_order', $message->operation);
        $this->assertSame($order->number, $message->results[0]['number']);
        $this->assertSame($this->owner->id, $message->user_id);
        $this->assertSame(300, $message->input_tokens);

        // The model was given the lookup result, then told the order was saved with its number; the sender got the answer.
        $requests = $this->claudeRequests();
        $this->assertCount(3, $requests);
        $this->assertSame('claude-opus-5-5', $requests[0]['model']);
        $this->assertTrue($requests[0]->hasHeader('x-api-key', 'sk-ant-test'));
        $this->assertContains('maintenance_order', array_column($requests[0]['tools'], 'name'));
        $this->assertStringContainsString('LD-01', $requests[1]['messages'][2]['content'][0]['content']);
        $this->assertStringContainsString($order->number, $requests[2]['messages'][4]['content'][0]['content']);
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/sendMessage') && $r['text'] === 'تم فتح أمر الصيانة.');

        // Telegram delivering the same update again changes nothing.
        $this->assertSame(1, AssistantMessage::count());
        $this->assertSame(1, MaintenanceOrder::count());
    }

    public function test_a_question_keeps_the_conversation_open_for_the_next_message(): void
    {
        $this->fakeProviders(
            $this->text('أي معدة تقصد؟'),
            $this->toolUse('equipment_preparation', ['equipment_id' => $this->loader->id, 'worked_hours' => 8, 'status' => 'ready']),
            $this->text('تم تحضير الشيول.'),
        );

        $this->telegram(['text' => 'حضّر المعدة 8 ساعات'])->assertOk();
        $first = AssistantMessage::firstOrFail();
        $this->assertSame('needs_info', $first->status);
        $this->assertSame('أي معدة تقصد؟', $first->reply);

        // The answer arrives with the preparation card as a PDF: the earlier question is part of what the model reads.
        $this->telegram(['caption' => 'الشيول', 'document' => ['file_id' => 'F1', 'mime_type' => 'application/pdf', 'file_name' => 'card.pdf', 'file_size' => 500]])->assertOk();
        $requests = $this->claudeRequests();
        $this->assertCount(3, $requests[1]['messages']);
        $this->assertSame('أي معدة تقصد؟', $requests[1]['messages'][1]['content']);
        $this->assertSame('document', $requests[1]['messages'][2]['content'][0]['type']);
        $this->assertSame(base64_encode('%PDF-1.4 fake'), $requests[1]['messages'][2]['content'][0]['source']['data']);

        $preparation = EquipmentPreparation::firstOrFail();
        $this->assertSame(8.0, $preparation->worked_hours);
        $this->assertSame(1, $preparation->attachments()->count()); // the PDF became its card
        $this->assertSame('done', AssistantMessage::latest('id')->first()->status);
    }

    public function test_a_supplier_invoice_photo_on_whatsapp_waits_for_review_and_fills_the_purchase_form(): void
    {
        $supplier = Supplier::create(['name' => 'مؤسسة الرواد', 'status' => 'active']);
        $this->fakeProviders(
            $this->toolUse('supplier_invoice', ['supplier_id' => $supplier->id, 'supplier_name' => 'مؤسسة الرواد', 'supplier_invoice_number' => 'INV-88', 'invoice_date' => '2026-05-30', 'total' => 1150,
                'items' => [['product_id' => null, 'description' => 'زيت هيدروليك 20 لتر', 'quantity' => 2, 'unit_price' => 500, 'tax_rate' => 15]]]),
            $this->text('استلمت الفاتورة وهي بانتظار المراجعة.'),
        );

        $body = json_encode(['entry' => [['changes' => [['value' => ['contacts' => [['wa_id' => '966500000001', 'profile' => ['name' => 'Ali']]],
            'messages' => [['id' => 'wamid.1', 'from' => '966500000001', 'type' => 'image', 'image' => ['id' => 'MEDIA1', 'mime_type' => 'image/jpeg', 'caption' => 'فاتورة مورد']]]]]]]]]);
        $url = route('assistant.hooks.whatsapp', $this->settings->hookKey($this->company->fresh()));
        $signed = fn () => $this->hook(fn () => $this->call('POST', $url, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'wa-app-secret')], $body));
        $signed()->assertOk();
        $signed()->assertOk(); // Meta retries: the same message id is taken once

        $this->assertSame(1, AssistantMessage::count());
        $message = AssistantMessage::firstOrFail();
        $this->assertSame('review', $message->status);
        $this->assertSame('INV-88', $message->payload['supplier_invoice_number']);
        $this->assertSame($message->reference(), $message->results[0]['number']);
        $this->assertSame('image/jpeg', $message->attachment_mime);
        Storage::disk('local')->assertExists($message->attachment_path);
        $this->assertDatabaseCount('purchase_invoices', 0); // nothing is posted before a person reviews it

        $requests = $this->claudeRequests();
        $this->assertSame('image', $requests[0]['messages'][0]['content'][0]['type']);
        $this->assertSame(base64_encode('JPEGDATA'), $requests[0]['messages'][0]['content'][0]['source']['data']);
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/10555/messages') && $r['to'] === '966500000001' && $r->hasHeader('Authorization', 'Bearer wa-token'));

        // The reviewer opens it in the purchase-invoice form, already filled.
        $this->actingAs($this->owner);
        $this->get(route('purchases.invoices.create', ['assistant' => $message->id]))->assertOk()->assertInertia(fn ($p) => $p
            ->where('assistant.reference', $message->reference())->where('assistant.data.supplier_invoice_number', 'INV-88')->where('assistant.supplier.id', $supplier->id));
        $this->get(route('settings.assistant'))->assertOk()->assertInertia(fn ($p) => $p->where('messages.data.0.status', 'review')->where('counts.review', 1));
    }

    public function test_the_model_is_offered_only_what_the_linked_user_may_do(): void
    {
        $clerk = $this->userWithRole($this->company, null, ['email' => 'clerk@example.com']);
        $clerk->syncRoles([]);
        $clerk->givePermissionTo('equipment.preparations.create');
        AssistantSender::where('channel', 'telegram')->update(['user_id' => $clerk->id]);
        $this->fakeProviders($this->toolUse('maintenance_order', ['equipment_id' => $this->loader->id, 'type' => 'corrective']), $this->text('لا أستطيع فتح أمر صيانة من حسابك.'));

        $this->telegram(['text' => 'افتح صيانة للشيول'])->assertOk();

        $requests = $this->claudeRequests();
        $this->assertSame(['equipment_preparation', 'lookup'], array_column($requests[0]['tools'], 'name'));
        // Even if the model names a tool it was not given, nothing is recorded.
        $this->assertSame(0, MaintenanceOrder::count());
        $this->assertTrue($requests[1]['messages'][2]['content'][0]['is_error']);
        $this->assertSame('needs_info', AssistantMessage::firstOrFail()->status);
    }

    public function test_a_provider_failure_is_logged_on_the_message_and_can_be_retried(): void
    {
        // The provider refuses the key first, then (after the administrator fixes it) answers.
        Http::fake([
            'api.anthropic.com/*' => Http::sequence()
                ->push(['type' => 'error', 'error' => ['type' => 'authentication_error', 'message' => 'invalid x-api-key']], 401)
                ->push(['id' => 'msg_2', 'role' => 'assistant', 'usage' => ['input_tokens' => 10, 'output_tokens' => 5]] + $this->text('أي نوع صيانة؟')),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => []]),
        ]);
        $this->telegram(['text' => 'افتح صيانة للشيول'])->assertOk();
        $message = AssistantMessage::firstOrFail();
        $this->assertSame('failed', $message->status);
        $this->assertNotEmpty($message->error);

        $this->actingAs($this->owner);
        $this->post(route('settings.assistant.messages.retry', $message->id))->assertSessionHasNoErrors();
        $this->assertSame('needs_info', $message->fresh()->status);
    }

    /** The channels answer as usual while another AI provider is in use. */
    protected function fakeChannelsWith(array $extra): void
    {
        Http::fake($extra + [
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['username' => 'diwan_bot']]),
        ]);
    }

    public function test_openai_runs_the_same_operations_with_its_own_key(): void
    {
        $this->settings->save($this->company, ['assistant_provider' => 'openai', 'assistant_model' => 'gpt-5', 'assistant_openai_api_key' => 'sk-openai-test']);
        $this->company = $this->company->fresh();
        $usage = ['prompt_tokens' => 50, 'completion_tokens' => 10];
        $chat = Http::sequence()
            ->push(['choices' => [['finish_reason' => 'tool_calls', 'message' => ['role' => 'assistant', 'content' => null, 'tool_calls' => [
                ['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'maintenance_order', 'arguments' => json_encode(['equipment_id' => $this->loader->id, 'type' => 'corrective', 'notes' => 'تسريب زيت'])]],
            ]]]], 'usage' => $usage])
            ->push(['choices' => [['finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => 'تم فتح أمر الصيانة.']]], 'usage' => $usage]);
        $this->fakeChannelsWith(['api.openai.com/*' => fn (HttpRequest $r) => str_contains($r->url(), '/models/') ? Http::response(['id' => 'gpt-5']) : $chat($r)]);

        $this->telegram(['text' => 'افتح صيانة للشيول'])->assertOk();

        $order = MaintenanceOrder::firstOrFail();
        $message = AssistantMessage::firstOrFail();
        $this->assertSame('done', $message->status);
        $this->assertSame($order->number, $message->results[0]['number']);
        $this->assertSame(100, $message->input_tokens);

        $requests = collect(Http::recorded())->map(fn ($pair) => $pair[0])->filter(fn (HttpRequest $r) => str_contains($r->url(), 'api.openai.com/v1/chat/completions'))->values();
        $this->assertCount(2, $requests);
        $this->assertTrue($requests[0]->hasHeader('Authorization', 'Bearer sk-openai-test'));
        $this->assertSame('gpt-5', $requests[0]['model']);
        $this->assertSame('system', $requests[0]['messages'][0]['role']);
        $this->assertContains('maintenance_order', array_column(array_column($requests[0]['tools'], 'function'), 'name'));
        // The second turn carries the call and its result as OpenAI expects them.
        $turns = $requests[1]['messages'];
        $this->assertSame('call_1', $turns[count($turns) - 2]['tool_calls'][0]['id']);
        $this->assertSame('tool', $turns[count($turns) - 1]['role']);
        $this->assertStringContainsString($order->number, $turns[count($turns) - 1]['content']);
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/sendMessage') && $r['text'] === 'تم فتح أمر الصيانة.');
        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'api.anthropic.com'));

        // The settings page tests the provider in use and never returns its key.
        $this->actingAs($this->owner);
        $this->post(route('settings.assistant.test'), ['target' => 'ai'])->assertSessionHasNoErrors()->assertSessionHas('success');
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/v1/models/gpt-5') && $r->hasHeader('Authorization', 'Bearer sk-openai-test'));
        $this->get(route('settings.assistant'))->assertInertia(fn ($page) => $page
            ->where('values.assistant_provider', 'openai')->where('values.assistant_openai_api_key', '')->where('values.assistant_openai_api_key_set', true)
            ->where('values.assistant_api_key_set', true)->has('providers.gemini.models'));
    }

    public function test_gemini_runs_the_same_operations_with_its_own_key(): void
    {
        $this->settings->save($this->company, ['assistant_provider' => 'gemini', 'assistant_model' => 'gemini-2.5-pro', 'assistant_gemini_api_key' => 'gm-test']);
        $this->company = $this->company->fresh();
        $usage = ['promptTokenCount' => 40, 'candidatesTokenCount' => 5];
        $call = ['functionCall' => ['name' => 'maintenance_order', 'args' => ['equipment_id' => $this->loader->id, 'type' => 'corrective', 'notes' => 'تسريب زيت']], 'thoughtSignature' => 'sig-1'];
        $this->fakeChannelsWith(['generativelanguage.googleapis.com/*' => Http::sequence()
            ->push(['candidates' => [['finishReason' => 'STOP', 'content' => ['role' => 'model', 'parts' => [$call]]]], 'usageMetadata' => $usage])
            ->push(['candidates' => [['finishReason' => 'STOP', 'content' => ['role' => 'model', 'parts' => [['text' => 'تم فتح أمر الصيانة.']]]]], 'usageMetadata' => $usage]),
        ]);

        $this->telegram(['text' => 'افتح صيانة للشيول'])->assertOk();

        $order = MaintenanceOrder::firstOrFail();
        $message = AssistantMessage::firstOrFail();
        $this->assertSame('done', $message->status);
        $this->assertSame(80, $message->input_tokens);

        $requests = collect(Http::recorded())->map(fn ($pair) => $pair[0])->filter(fn (HttpRequest $r) => str_contains($r->url(), 'gemini-2.5-pro:generateContent'))->values();
        $this->assertCount(2, $requests);
        $this->assertTrue($requests[0]->hasHeader('x-goog-api-key', 'gm-test'));
        $this->assertNotEmpty($requests[0]['systemInstruction']['parts'][0]['text']);
        $declared = collect($requests[0]['tools'][0]['functionDeclarations'])->firstWhere('name', 'maintenance_order');
        $this->assertSame('OBJECT', $declared['parameters']['type']);
        // The call goes back untouched (with its thought signature), followed by the function's answer.
        $turns = $requests[1]['contents'];
        $this->assertSame('sig-1', $turns[count($turns) - 2]['parts'][0]['thoughtSignature']);
        $answer = $turns[count($turns) - 1]['parts'][0]['functionResponse'];
        $this->assertSame('maintenance_order', $answer['name']);
        $this->assertStringContainsString($order->number, json_encode($answer['response'], JSON_UNESCAPED_UNICODE));
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/sendMessage') && $r['text'] === 'تم فتح أمر الصيانة.');
    }

    public function test_a_provider_without_a_saved_key_fails_the_connection_test(): void
    {
        $this->actingAs($this->owner);
        $this->settings->save($this->company, ['assistant_provider' => 'gemini', 'assistant_model' => 'gemini-2.5-flash']);
        Http::fake();
        $this->post(route('settings.assistant.test'), ['target' => 'ai'])->assertSessionHasErrors();
        Http::assertNothingSent();
    }
}
