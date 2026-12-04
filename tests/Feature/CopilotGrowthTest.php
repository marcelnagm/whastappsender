<?php

namespace Tests\Feature;

use App\Models\AiProfile;
use App\Models\Campaign;
use App\Models\Chat;
use App\Models\ChatMessage;
use App\Models\CommerceSetting;
use App\Models\Contact;
use App\Models\CopilotSetting;
use App\Models\Deal;
use App\Models\Instance;
use App\Models\PrivacySetting;
use App\Models\Product;
use App\Models\User;
use App\Models\WhatsappJob;
use App\Services\AI\Llm\LlmClient;
use App\Services\Copilot\CampaignRoi;
use App\Services\Copilot\ChatCheckout;
use App\Services\Copilot\IdentityResolver;
use App\Services\Copilot\OutcomeMeter;
use App\Services\Copilot\PaymentReminders;
use App\Services\Copilot\PiiMasker;
use App\Services\Copilot\RetentionRunner;
use App\Services\Copilot\SalesCoach;
use App\Services\Copilot\VerticalPacks;
use App\Services\Pipeline\SalesPipeline;
use App\Services\Team\TeamRoles;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

/** Copilot phase two: payment reminders, checkout in the chat, identities, privacy, campaign return, coaching, packs, outcomes, REST + MCP. */
class CopilotGrowthTest extends TestCase
{
    use CreatesTestSchema;

    private User $owner;
    private Instance $inst;
    private SalesPipeline $funnel;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTestSchema();
        Redis::spy();
        Queue::fake();
        Cache::flush();
        $this->owner = User::create(['name' => 'Dono', 'email' => 'd@t.dev', 'username' => 'd', 'password' => 'x', 'role' => 'admin'])->fresh();
        $this->inst = Instance::create(['user_id' => $this->owner->id, 'name' => 'n', 'instance_name' => 'i', 'status' => 'connected']);
        $this->funnel = app(SalesPipeline::class);
        CopilotSetting::create(['user_id' => $this->owner->id, 'quiet_start' => 0, 'quiet_end' => 0]); // no quiet hours in tests
    }

    private function contact(string $name, string $phone, array $extra = []): Contact
    {
        return Contact::create(['user_id' => $this->owner->id, 'name' => $name, 'contact' => $phone] + $extra);
    }

    private function chatFor(Contact $c): Chat
    {
        return Chat::create(['user_id' => $this->owner->id, 'instance_id' => $this->inst->id, 'contact_id' => $c->id, 'remote_jid' => $c->contact . '@s.whatsapp.net', 'name' => $c->name]);
    }

    private function say(Chat $chat, bool $fromMe, $at, string $body = 'x', array $extra = []): ChatMessage
    {
        return ChatMessage::create(['chat_id' => $chat->id, 'instance_id' => $this->inst->id, 'user_id' => $this->owner->id, 'message_id' => uniqid(), 'from_me' => $fromMe, 'type' => 'text', 'body' => $body, 'message_timestamp' => $at] + $extra);
    }

    private function subscription(Chat $chat, Contact $c, string $renews): Deal
    {
        $d = $this->funnel->open($this->funnel->defaultFor($this->owner), ['title' => 'Plano Mensal', 'value' => 199.9, 'chat_id' => $chat->id, 'contact_id' => $c->id]);
        Deal::whereKey($d->id)->update(['status' => 'won', 'billing_cycle' => 'monthly', 'renews_at' => $renews, 'closed_at' => now()->subMonth()]);

        return $d->fresh();
    }

    // ---- 4. payment reminders ---------------------------------------------------------------------------------------------

    public function test_payment_reminder_goes_to_the_chat_once_per_step_and_stops_when_paid(): void
    {
        $c = $this->contact('Ana Souza', '5595999990001');
        $chat = $this->chatFor($c);
        $deal = $this->subscription($chat, $c, now()->subDays(3)->toDateString());
        $cfg = CommerceSetting::create(['user_id' => $this->owner->id, 'dunning_enabled' => true, 'dunning_days' => '-2,0,3,7', 'payment_instructions' => 'Pix: 123.abc']);
        $svc = app(PaymentReminders::class);

        $r = $svc->runFor($cfg, now());
        $this->assertSame(['sent' => 1, 'skipped' => 2], $r, 'only the latest due step is sent, older ones are skipped');
        $body = ChatMessage::where('chat_id', $chat->id)->where('source', 'reminder')->firstOrFail()->body;
        $this->assertStringContainsString('Pix: 123.abc', $body);
        $this->assertStringContainsString('Ana', $body);
        $this->assertSame(['sent' => 0, 'skipped' => 0], $svc->runFor($cfg, now()), 'not repeated');

        // a week later the next step goes out
        $this->assertSame(1, $svc->runFor($cfg, now()->addDays(4))['sent']);

        $paid = $svc->markPaid($deal);
        $this->assertGreaterThan(now()->addDays(20)->toDateString(), $paid->renews_at->toDateString());
        $this->assertSame(0, $svc->runFor($cfg, now()->addDays(5))['sent'], 'a paid cycle is not reminded');
    }

    public function test_reminder_respects_opt_out_and_the_switch(): void
    {
        $c = $this->contact('Beto Lima', '5595999990002', ['consent_status' => 'revoked']);
        $chat = $this->chatFor($c);
        $this->subscription($chat, $c, now()->subDay()->toDateString());
        $cfg = CommerceSetting::create(['user_id' => $this->owner->id, 'dunning_enabled' => true, 'dunning_days' => '0']);
        $this->assertSame(0, app(PaymentReminders::class)->runFor($cfg, now())['sent']);
        Queue::assertNothingPushed();

        $cfg->update(['dunning_enabled' => false]);
        $this->assertSame(['sent' => 0, 'skipped' => 0], app(PaymentReminders::class)->run(now()));
    }

    // ---- 5. checkout in the chat ------------------------------------------------------------------------------------------

    public function test_cart_becomes_deal_items_proposal_and_message_then_payment_wins_the_deal(): void
    {
        $c = $this->contact('Ana Souza', '5595999990001');
        $chat = $this->chatFor($c);
        $p = Product::create(['user_id' => $this->owner->id, 'name' => 'Corte', 'price' => 50, 'active' => true]);
        CommerceSetting::create(['user_id' => $this->owner->id, 'payment_instructions' => 'Pix: chave@loja']);
        $svc = app(ChatCheckout::class);

        $this->assertSame('Corte', $svc->catalog($this->owner)[0]['name']);
        $this->assertTrue($svc->sendCatalog($chat, $this->owner)['sent']);

        $r = $svc->cart($chat, $this->owner, [['product_id' => $p->id, 'quantity' => 2], ['name' => 'Taxa', 'unit_price' => 10, 'quantity' => 1]]);
        $this->assertEquals(110.0, $r['total']);
        $this->assertTrue($r['sent']);
        $msg = ChatMessage::where('chat_id', $chat->id)->where('source', 'checkout')->latest('id')->firstOrFail()->body;
        $this->assertStringContainsString($r['url'], $msg);
        $this->assertStringContainsString('Pix: chave@loja', $msg);

        // changing the cart updates the same proposal instead of piling up new ones
        $r2 = $svc->cart($chat, $this->owner, [['product_id' => $p->id, 'quantity' => 1]], null, false);
        $this->assertSame($r['proposal_id'], $r2['proposal_id']);
        $this->assertEquals(50.0, $r2['total']);

        $deal = $svc->confirmPayment(Deal::findOrFail($r['deal_id']));
        $this->assertSame('won', $deal->status);
    }

    public function test_checkout_is_blocked_for_opted_out_customers(): void
    {
        $c = $this->contact('Ana Souza', '5595999990001', ['ignore_me' => 1]);
        $chat = $this->chatFor($c);
        Product::create(['user_id' => $this->owner->id, 'name' => 'Corte', 'price' => 50, 'active' => true]);
        $r = app(ChatCheckout::class)->sendCatalog($chat, $this->owner);
        $this->assertFalse($r['sent']);
        Queue::assertNothingPushed();
    }

    // ---- 6. one identity across channels ----------------------------------------------------------------------------------

    public function test_same_email_links_a_channel_contact_to_the_whatsapp_one(): void
    {
        $w = $this->contact('Ana Souza', '5595999990001', ['email' => 'ana@x.com']);
        $i = $this->contact('ana_souza', 'ig:12345', ['email' => 'ANA@x.com']);
        $other = $this->contact('Carlos Dias', 'tg:777');
        $svc = app(IdentityResolver::class);

        $s = $svc->suggestions($this->owner->id);
        $this->assertCount(1, $s);
        $this->assertSame('high', $s[0]['confidence']);
        $this->assertSame($i->id, $s[0]['channel_contact_id']);

        $this->assertSame(1, $svc->autoLink($this->owner->id));
        $this->assertSame($w->id, (int) $i->fresh()->linked_contact_id);
        $this->assertSame([], $svc->suggestions($this->owner->id));
        $this->assertNull($other->fresh()->linked_contact_id);
    }

    public function test_same_name_alone_is_only_a_suggestion(): void
    {
        $this->contact('Maria Clara Dias', '5595999990003');
        $t = $this->contact('Maria Clara Dias', 'tg:55');
        $svc = app(IdentityResolver::class);
        $this->assertSame('medium', $svc->suggestions($this->owner->id)[0]['confidence']);
        $this->assertSame(0, $svc->autoLink($this->owner->id));
        $this->assertNull($t->fresh()->linked_contact_id);
    }

    // ---- 7. active privacy ------------------------------------------------------------------------------------------------

    public function test_pii_masker(): void
    {
        [$t, $n] = PiiMasker::mask('Fale com ana@x.com ou (95) 99999-0001, CPF 123.456.789-09, cartão 4111 1111 1111 1111.');
        $this->assertStringNotContainsString('ana@x.com', $t);
        $this->assertStringNotContainsString('99999-0001', $t);
        $this->assertStringNotContainsString('123.456.789-09', $t);
        $this->assertStringNotContainsString('4111', $t);
        $this->assertGreaterThanOrEqual(4, $n);
        $this->assertSame(['Olá, tudo bem?', 0], PiiMasker::mask('Olá, tudo bem?'));
    }

    public function test_ai_calls_are_logged_and_masked_when_the_account_asks(): void
    {
        $profile = AiProfile::create(['user_id' => $this->owner->id, 'name' => 'A', 'enabled' => true, 'provider' => 'groq', 'model' => 'm', 'temperature' => 0.5, 'max_tokens' => 100, 'api_key' => 'k']);
        Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => 'ok']]], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1]])]);

        app(LlmClient::class)->chat($profile, 'sys', [['role' => 'user', 'content' => 'meu email é ana@x.com']]);
        Http::assertSent(fn ($r) => str_contains(json_encode($r->data()), 'ana@x.com'));
        $this->assertDatabaseHas('ai_disclosures', ['user_id' => $this->owner->id, 'masked' => 0]);

        PrivacySetting::create(['user_id' => $this->owner->id, 'mask_pii_for_ai' => true]);
        app(LlmClient::class)->chat($profile, 'sys', [['role' => 'user', 'content' => 'meu email é ana@x.com']]);
        Http::assertSent(fn ($r) => str_contains(json_encode($r->data()), '[email]'));
        $this->assertDatabaseHas('ai_disclosures', ['user_id' => $this->owner->id, 'masked' => 1]);
    }

    public function test_retention_wipes_old_texts_and_anonymises_inactive_contacts_but_spares_active_ones(): void
    {
        $old = $this->contact('Antigo Silva', '5595999990009');
        $chat = $this->chatFor($old);
        $this->say($chat, false, now()->subMonths(30), 'texto antigo');
        Contact::whereKey($old->id)->update(['created_at' => now()->subMonths(40)]);

        $busy = $this->contact('Cliente Ativo', '5595999990010');
        $this->say($this->chatFor($busy), false, now()->subDays(2), 'texto recente');
        Contact::whereKey($busy->id)->update(['created_at' => now()->subMonths(40)]);
        $this->funnel->open($this->funnel->defaultFor($this->owner), ['title' => 'Aberto', 'contact_id' => $busy->id]);

        $cfg = PrivacySetting::create(['user_id' => $this->owner->id, 'message_retention_months' => 24, 'inactive_contact_months' => 24]);
        $svc = app(RetentionRunner::class);

        $dry = $svc->run($cfg, true);
        $this->assertSame(1, $dry['messages']);
        $this->assertSame(1, $dry['contacts']);
        $this->assertSame('texto antigo', ChatMessage::where('body', 'texto antigo')->value('body'), 'a dry run changes nothing');

        $svc->run($cfg, false);
        $this->assertSame(0, ChatMessage::where('body', 'texto antigo')->count());
        $this->assertSame(1, ChatMessage::where('body', 'texto recente')->count());
        $this->assertSame('erased', $old->fresh()->deactivated_reason);
        $this->assertNull($busy->fresh()->deactivated_reason);
    }

    // ---- 8. campaign return -----------------------------------------------------------------------------------------------

    public function test_campaign_roi_counts_replies_and_wins_inside_the_window(): void
    {
        $c = $this->contact('Ana Souza', '5595999990001');
        $chat = $this->chatFor($c);
        $camp = Campaign::create(['name' => 'Black Friday', 'user_id' => $this->owner->id]);
        WhatsappJob::create(['endpoint' => 'x', 'status' => 'processado', 'payload' => [], 'instance_id' => $this->inst->id, 'campaign_id' => $camp->id, 'user_id' => $this->owner->id, 'contact_id' => $c->id]);
        $this->say($chat, false, now()->addHour(), 'quero!');
        $d = $this->funnel->open($this->funnel->defaultFor($this->owner), ['title' => 'Venda', 'value' => 300, 'contact_id' => $c->id]);
        Deal::whereKey($d->id)->update(['status' => 'won', 'closed_at' => now()->addHours(2)]);

        $other = $this->contact('Sem Resposta', '5595999990002');
        WhatsappJob::create(['endpoint' => 'x', 'status' => 'processado', 'payload' => [], 'instance_id' => $this->inst->id, 'campaign_id' => $camp->id, 'user_id' => $this->owner->id, 'contact_id' => $other->id]);

        $r = app(CampaignRoi::class)->report($this->owner->id, 30, 7, 0.5);
        $row = $r['campaigns'][0];
        $this->assertSame('Black Friday', $row['name']);
        $this->assertSame(2, $row['sent']);
        $this->assertSame(1, $row['replied']);
        $this->assertSame(50.0, $row['reply_rate']);
        $this->assertSame(1, $row['won_deals']);
        $this->assertEquals(300.0, $row['revenue']);
        $this->assertEquals(1.0, $row['cost']);
        $this->assertEquals(29900.0, $row['roi_pct']);
    }

    // ---- 9. coaching ------------------------------------------------------------------------------------------------------

    public function test_coaching_numbers_and_tips(): void
    {
        $agent = User::create(['name' => 'Vendedora', 'email' => 'v@t.dev', 'username' => 'v', 'password' => 'x'])->fresh();
        $c = $this->contact('Ana Souza', '5595999990001');
        $chat = $this->chatFor($c);
        Chat::whereKey($chat->id)->update(['assigned_to' => $agent->id]);
        $this->say($chat, false, now()->subHours(5), 'oi');
        $this->say($chat, true, now()->subHours(3), 'olá', ['sent_by' => $agent->id]); // 120 min
        $pl = $this->funnel->defaultFor($this->owner);
        foreach ([1, 2] as $i) {
            $d = $this->funnel->open($pl, ['title' => "L$i", 'value' => 10]);
            Deal::whereKey($d->id)->update(['status' => 'lost', 'assigned_to' => $agent->id, 'closed_at' => now()->subDay(), 'lost_reason' => 'Preço']);
        }
        $w = $this->funnel->open($pl, ['title' => 'W', 'value' => 10]);
        Deal::whereKey($w->id)->update(['status' => 'won', 'assigned_to' => $agent->id, 'closed_at' => now()->subDay()]);

        $m = app(SalesCoach::class)->metrics($this->owner, $agent->id, 30);
        $this->assertSame(1, $m['won']);
        $this->assertSame(2, $m['lost']);
        $this->assertEquals(33.3, $m['win_rate']);
        $this->assertSame(120, $m['median_reply_minutes']);
        $this->assertSame(2, $m['lost_without_followup']);
        $this->assertSame(['Preço' => 2], $m['top_lost_reasons']);
        $this->assertGreaterThanOrEqual(3, count($m['tips']));
        $this->assertCount(1, app(SalesCoach::class)->team($this->owner, 30));
    }

    public function test_coach_note_uses_masked_excerpts(): void
    {
        AiProfile::create(['user_id' => $this->owner->id, 'name' => 'A', 'enabled' => true, 'provider' => 'groq', 'model' => 'm', 'temperature' => 0.5, 'max_tokens' => 100, 'api_key' => 'k']);
        Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => '- Responda mais rápido']]], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1]])]);
        $agent = User::create(['name' => 'V', 'email' => 'v@t.dev', 'username' => 'v', 'password' => 'x'])->fresh();
        $chat = $this->chatFor($this->contact('Ana', '5595999990001'));
        $this->say($chat, false, now()->subHour(), 'meu email ana@x.com');
        $d = $this->funnel->open($this->funnel->defaultFor($this->owner), ['title' => 'W', 'chat_id' => $chat->id]);
        Deal::whereKey($d->id)->update(['status' => 'won', 'assigned_to' => $agent->id, 'closed_at' => now()]);

        $r = app(SalesCoach::class)->coach($this->owner, $agent->id, 30);
        $this->assertSame('- Responda mais rápido', $r->ai_text);
        Http::assertSent(fn ($req) => !str_contains(json_encode($req->data()), 'ana@x.com') && str_contains(json_encode($req->data()), '[email]'));
    }

    // ---- 10. packs and outcomes -------------------------------------------------------------------------------------------

    public function test_industry_pack_adds_once_and_in_the_users_language(): void
    {
        $svc = app(VerticalPacks::class);
        $this->assertCount(4, $svc->all());

        app()->setLocale('pt_BR');
        $r = $svc->apply($this->owner, 'clinic');
        $this->assertTrue($r['pipeline']);
        $this->assertSame(3, $r['fields']);
        $this->assertTrue($r['sequence']);
        $this->assertDatabaseHas('pipelines', ['user_id' => $this->owner->id, 'name' => 'Agendamentos']);
        $this->assertDatabaseHas('pipeline_stages', ['user_id' => $this->owner->id, 'kind' => 'won', 'name' => 'Em tratamento']);
        $this->assertDatabaseHas('sequences', ['user_id' => $this->owner->id, 'name' => 'Lembrete de consulta', 'active' => 0]);

        $again = $svc->apply($this->owner, 'clinic');
        $this->assertSame(['pipeline' => false, 'fields' => 0, 'lost_reasons' => 0, 'quick_replies' => 0, 'sequence' => false], $again);

        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $svc->apply($this->owner, 'nope');
    }

    public function test_every_pack_text_has_three_languages(): void
    {
        $walk = function ($v) use (&$walk) {
            foreach ((array) $v as $x) {
                if (is_array($x)) {
                    $walk($x);
                } elseif (is_string($x) && str_contains($x, '|')) {
                    $this->assertCount(3, explode('|', $x), $x);
                }
            }
        };
        $walk(config('verticals'));
    }

    public function test_outcome_meter_counts_only_conversations_the_ai_closed_alone(): void
    {
        config(['copilot.outcomes.per_resolved_cents' => 100, 'copilot.outcomes.per_ai_message_cents' => 5]);
        $a = $this->chatFor($this->contact('A', '5595999990001'));
        $b = $this->chatFor($this->contact('B', '5595999990002'));
        $this->say($a, true, now(), 'resposta ia', ['source' => 'ai']);
        $this->say($b, true, now(), 'ia', ['source' => 'ai']);
        $this->say($b, true, now(), 'humano', ['sent_by' => $this->owner->id]);
        Chat::whereIn('id', [$a->id, $b->id])->update(['closed_at' => now()]);

        $u = app(OutcomeMeter::class)->usage($this->owner);
        $this->assertSame(1, $u['resolved_by_ai']);
        $this->assertSame(2, $u['ai_messages']);
        $this->assertSame(110, $u['estimate_cents']);
    }

    // ---- screen, REST and MCP ---------------------------------------------------------------------------------------------

    public function test_screen_and_settings_forms(): void
    {
        $this->actingAs($this->owner)->get(route('copilot.tools'))->assertOk()->assertSee(__('Copilot tools'));
        $this->post(route('copilot.tools.payments'), ['payment_instructions' => 'Pix: x', 'dunning_days' => '0,3', 'dunning_enabled' => 1])->assertSessionHasNoErrors();
        $this->assertTrue(CommerceSetting::for($this->owner->id)->dunning_enabled);
        $this->post(route('copilot.tools.payments'), ['dunning_days' => 'abc'])->assertSessionHasErrors('dunning_days');
        $this->post(route('copilot.tools.privacy'), ['message_retention_months' => 12, 'mask_pii_for_ai' => 1])->assertSessionHasNoErrors();
        $this->assertTrue(PrivacySetting::for($this->owner->id)->mask_pii_for_ai);
        $this->post(route('copilot.tools.retention'))->assertRedirect();
        $this->post(route('copilot.tools.pack', 'law'))->assertRedirect();
        $this->assertDatabaseHas('contact_fields', ['user_id' => $this->owner->id, 'key' => 'area']);
    }

    private function tool(string $name, array $args = [])
    {
        Sanctum::actingAs($this->owner);

        return $this->postJson('/api/v1/tools/call', ['name' => $name, 'arguments' => $args]);
    }

    public function test_every_phase_two_capability_is_an_mcp_tool_and_a_rest_route(): void
    {
        $names = collect(\App\Services\Api\ToolRegistry::definitions(true))->pluck('function.name')->all();
        $tools = ['get_payment_settings', 'update_payment_settings', 'list_payment_reminders', 'run_payment_reminders', 'mark_renewal_paid', 'send_catalog', 'create_chat_cart', 'confirm_order_payment',
            'get_identity_suggestions', 'link_identities', 'auto_link_identities', 'get_privacy_settings', 'update_privacy_settings', 'get_ai_disclosure_log', 'run_data_retention',
            'get_campaign_roi', 'get_coaching', 'coach_agent', 'list_industry_packs', 'apply_industry_pack', 'get_outcome_usage'];
        foreach ($tools as $t) {
            $this->assertContains($t, $names, $t);
            $this->assertArrayHasKey($t, \App\Services\Api\ToolRegistry::handlers());
            $this->assertNotNull(TeamRoles::requiredForTool($t), "$t needs a team permission");
        }
        $this->assertSame('chat', TeamRoles::requiredForTool('create_chat_cart'));
        $this->assertSame('reports', TeamRoles::requiredForTool('get_campaign_roi'));
        $this->assertSame('automations', TeamRoles::requiredForTool('run_data_retention'));
    }

    public function test_tools_end_to_end(): void
    {
        $this->tool('update_payment_settings', ['payment_instructions' => 'Pix: abc', 'dunning_enabled' => true, 'dunning_days' => '0,3'])->assertOk();
        $this->tool('get_payment_settings')->assertOk()->assertJsonPath('result.data.payment_instructions', 'Pix: abc');
        $this->tool('update_payment_settings', ['dunning_days' => 'x'])->assertStatus(422);
        $this->tool('list_payment_reminders')->assertOk();
        $this->tool('run_payment_reminders')->assertOk();

        $this->tool('list_industry_packs')->assertOk()->assertJsonCount(4, 'result.data');
        $this->tool('apply_industry_pack', ['key' => 'ecommerce'])->assertOk()->assertJsonPath('result.data.pipeline', true);

        $this->tool('update_privacy_settings', ['message_retention_months' => 6, 'mask_pii_for_ai' => true])->assertOk();
        $this->tool('update_privacy_settings', ['message_retention_months' => 0])->assertStatus(422);
        $this->tool('run_data_retention')->assertOk()->assertJsonPath('result.data.dry_run', true);
        $this->tool('get_ai_disclosure_log')->assertOk()->assertJsonPath('result.data.masking_on', true);
        $this->tool('get_campaign_roi')->assertOk()->assertJsonStructure(['result' => ['data' => ['campaigns', 'totals']]]);
        $this->tool('get_coaching')->assertOk();
        $this->tool('get_outcome_usage', ['month' => now()->format('Y-m')])->assertOk()->assertJsonPath('result.data.month', now()->format('Y-m'));
        $this->tool('get_identity_suggestions')->assertOk();
        $this->tool('auto_link_identities')->assertOk()->assertJsonPath('result.data.linked', 0);

        $c = $this->contact('Ana Souza', '5595999990001');
        $chat = $this->chatFor($c);
        $p = Product::create(['user_id' => $this->owner->id, 'name' => 'Corte', 'price' => 50, 'active' => true]);
        $this->tool('send_catalog', ['chat_id' => $chat->id])->assertOk()->assertJsonPath('result.data.sent', true);
        $r = $this->tool('create_chat_cart', ['chat_id' => $chat->id, 'items' => [['product_id' => $p->id, 'quantity' => 2]]])->assertOk();
        $this->assertEquals(100, $r->json('result.data.total'));
        $this->tool('confirm_order_payment', ['deal_id' => $r->json('result.data.deal_id')])->assertOk()->assertJsonPath('result.data.status', 'won');

        $deal = $this->subscription($chat, $c, now()->addDay()->toDateString());
        $this->tool('mark_renewal_paid', ['deal_id' => $deal->id])->assertOk();

        // another account's data is never reachable
        $other = User::create(['name' => 'O', 'email' => 'o@t.dev', 'username' => 'o', 'password' => 'x', 'role' => 'admin'])->fresh();
        Sanctum::actingAs($other);
        $a = $this->postJson('/api/v1/tools/call', ['name' => 'confirm_order_payment', 'arguments' => ['deal_id' => $deal->id]]);
        $b = $this->postJson('/api/v1/tools/call', ['name' => 'send_catalog', 'arguments' => ['chat_id' => $chat->id]]);
        $this->assertGreaterThanOrEqual(400, $a->status());
        $this->assertGreaterThanOrEqual(400, $b->status());
        $this->assertSame(2, \App\Models\ChatMessage::where('chat_id', $chat->id)->where('source', 'checkout')->count(), 'catalog + cart only: the other account sent nothing');
    }
}
