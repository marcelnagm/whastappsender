<?php

namespace Tests\Feature;

use App\Jobs\SendChatMessageJob;
use App\Models\AiProfile;
use App\Models\Chat;
use App\Models\ChatMessage;
use App\Models\Contact;
use App\Models\CopilotAction;
use App\Models\CopilotSetting;
use App\Models\Deal;
use App\Models\Instance;
use App\Models\User;
use App\Services\Copilot\AutoFollowup;
use App\Services\Copilot\ChatSummarizer;
use App\Services\Copilot\ChurnRisk;
use App\Services\Copilot\HistoricalWinRate;
use App\Services\Forecast\DealForecast;
use App\Services\Pipeline\SalesPipeline;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

/** Sales copilot: autonomous follow-up with guard-rails, predictive lead score, churn risk, summary, REST and MCP tools. */
class CopilotTest extends TestCase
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
        AiProfile::create(['user_id' => $this->owner->id, 'name' => 'A', 'enabled' => true, 'provider' => 'groq', 'model' => 'm', 'temperature' => 0.5, 'max_tokens' => 200, 'api_key' => 'k']);
    }

    private function llm(string $text): void
    {
        Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => $text]]], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1]])]);
    }

    private function cfg(array $o = []): CopilotSetting
    {
        return CopilotSetting::updateOrCreate(['user_id' => $this->owner->id], $o + ['followup_enabled' => true, 'require_approval' => true, 'quiet_start' => 0, 'quiet_end' => 0,
            'min_silence_hours' => 24, 'max_per_contact' => 2, 'max_per_day' => 20, 'min_chance' => 0, 'max_discount_pct' => 0]);
    }

    private function say(Chat $chat, bool $fromMe, $at, string $body = 'x'): ChatMessage
    {
        return ChatMessage::create(['chat_id' => $chat->id, 'instance_id' => $this->inst->id, 'user_id' => $this->owner->id, 'message_id' => uniqid(), 'from_me' => $fromMe, 'type' => 'text', 'body' => $body, 'message_timestamp' => $at]);
    }

    /** An open deal whose chat ended with OUR message $hours ago. */
    private function quietDeal(int $hours = 48, string $phone = '5595999990001'): array
    {
        $c = Contact::create(['user_id' => $this->owner->id, 'name' => 'Ana Souza', 'contact' => $phone]);
        $chat = Chat::create(['user_id' => $this->owner->id, 'instance_id' => $this->inst->id, 'contact_id' => $c->id, 'remote_jid' => $phone . '@s.whatsapp.net', 'name' => 'Ana']);
        $this->say($chat, false, now()->subHours($hours + 5), 'Quero saber o preço');
        $this->say($chat, true, now()->subHours($hours), 'Segue a proposta');
        $deal = $this->funnel->open($this->funnel->defaultFor($this->owner), ['title' => 'Proposta Ana', 'value' => 500, 'chat_id' => $chat->id, 'contact_id' => $c->id]);

        return [$deal, $chat, $c];
    }

    // ---- 1. autonomous follow-up ----------------------------------------------------------------------------------------

    public function test_default_is_off_and_needs_approval(): void
    {
        $s = CopilotSetting::for($this->owner->id);
        $this->assertFalse($s->followup_enabled);
        $this->assertTrue($s->require_approval);
        $this->quietDeal();
        $this->assertSame(0, app(AutoFollowup::class)->run()['drafted']);
    }

    public function test_drafts_for_approval_and_sends_only_after_a_person_approves(): void
    {
        [$deal, $chat] = $this->quietDeal();
        $this->cfg();
        $this->llm('Oi Ana, conseguiu ver a proposta?');

        $r = app(AutoFollowup::class)->run();
        $this->assertSame(['drafted' => 1, 'sent' => 0, 'blocked' => 0, 'skipped' => 0], $r);
        $a = CopilotAction::firstOrFail();
        $this->assertSame('pending', $a->status);
        Queue::assertNothingPushed();

        // running again does not pile up a second draft for the same chat
        app(AutoFollowup::class)->run();
        $this->assertSame(1, CopilotAction::count());

        $this->actingAs($this->owner)->post(route('copilot.approve', $a->id))->assertRedirect();
        $this->assertSame('sent', $a->fresh()->status);
        Queue::assertPushed(SendChatMessageJob::class);
        $this->assertDatabaseHas('chat_messages', ['chat_id' => $chat->id, 'source' => 'copilot', 'from_me' => true, 'body' => 'Oi Ana, conseguiu ver a proposta?']);
    }

    public function test_sends_directly_when_approval_is_turned_off(): void
    {
        $this->quietDeal();
        $this->cfg(['require_approval' => false]);
        $this->llm('Oi Ana, posso ajudar?');

        $this->assertSame(1, app(AutoFollowup::class)->run()['sent']);
        Queue::assertPushed(SendChatMessageJob::class);
    }

    public function test_guard_rails_skip_the_chat(): void
    {
        [$deal, $chat, $c] = $this->quietDeal(48);
        $this->cfg();
        $this->llm('Oi');
        $svc = app(AutoFollowup::class);
        $cfg = CopilotSetting::for($this->owner->id);

        $this->assertTrue($svc->eligible($this->owner, $cfg, $chat->fresh(['instance']), $deal, 50));
        $this->assertFalse($svc->eligible($this->owner, $cfg->replicate()->fill(['min_chance' => 60]), $chat->fresh(['instance']), $deal, 50), 'chance below the minimum');
        $this->assertFalse($svc->eligible($this->owner, $cfg->replicate()->fill(['min_silence_hours' => 100]), $chat->fresh(['instance']), $deal, 50), 'not silent long enough');

        Contact::whereKey($c->id)->update(['consent_status' => 'revoked']);
        $this->assertFalse($svc->eligible($this->owner, $cfg, $chat->fresh(['instance']), $deal, 50), 'opted out');
        Contact::whereKey($c->id)->update(['consent_status' => 'unknown', 'ignore_me' => 1]);
        $this->assertFalse($svc->eligible($this->owner, $cfg, $chat->fresh(['instance']), $deal, 50), 'ignored contact');
        Contact::whereKey($c->id)->update(['ignore_me' => null]);

        Chat::whereKey($chat->id)->update(['closed_at' => now()]);
        $this->assertFalse($svc->eligible($this->owner, $cfg, $chat->fresh(['instance']), $deal, 50), 'closed chat');
    }

    public function test_never_writes_while_the_customer_is_waiting_for_us(): void
    {
        [$deal, $chat] = $this->quietDeal(48);
        $this->say($chat, false, now()->subHours(2), 'E aí?');
        $this->cfg();
        $this->llm('Oi');
        $this->assertSame(0, app(AutoFollowup::class)->run()['drafted']);
    }

    public function test_quiet_hours_and_daily_cap_and_attempts_in_a_row(): void
    {
        [$deal, $chat] = $this->quietDeal(48);
        $this->llm('Oi');
        $cfg = $this->cfg(['quiet_start' => 0, 'quiet_end' => 24 - 1]);
        $this->assertTrue($cfg->isQuietHour(now()->setTime(5, 0)));
        $this->assertFalse(CopilotSetting::for(0)->fill(['quiet_start' => 20, 'quiet_end' => 8])->isQuietHour(now()->setTime(12, 0)));
        $this->assertTrue(CopilotSetting::for(0)->fill(['quiet_start' => 20, 'quiet_end' => 8])->isQuietHour(now()->setTime(23, 0)));
        $this->assertTrue(CopilotSetting::for(0)->fill(['quiet_start' => 20, 'quiet_end' => 8])->isQuietHour(now()->setTime(7, 0)));

        $cfg = $this->cfg(['quiet_start' => 0, 'quiet_end' => 0, 'max_per_day' => 1]);
        CopilotAction::create(['user_id' => $this->owner->id, 'chat_id' => 999, 'body' => 'x', 'status' => 'sent']);
        $this->assertSame(0, app(AutoFollowup::class)->dailyLeft($this->owner, $cfg));
        $this->assertSame(0, app(AutoFollowup::class)->run()['drafted']);

        // two sent follow-ups since the customer's last message: no third one
        CopilotAction::query()->delete();
        $cfg = $this->cfg(['max_per_day' => 20, 'max_per_contact' => 2]);
        foreach ([1, 2] as $i) {
            CopilotAction::create(['user_id' => $this->owner->id, 'chat_id' => $chat->id, 'body' => 'x', 'status' => 'sent', 'decided_at' => now()->subHour()]);
        }
        $this->assertFalse(app(AutoFollowup::class)->eligible($this->owner, $cfg, $chat->fresh(['instance']), $deal, 50));
    }

    public function test_violations_block_forbidden_words_and_discounts(): void
    {
        $cfg = CopilotSetting::for($this->owner->id)->fill(['forbidden_words' => 'garantido, grátis', 'max_discount_pct' => 0]);
        $this->assertNull(AutoFollowup::violation('Oi, posso ajudar?', $cfg));
        $this->assertStringContainsString('garantido', AutoFollowup::violation('Resultado Garantido!', $cfg));
        $this->assertNotNull(AutoFollowup::violation('Tenho 10% de desconto', $cfg));
        $this->assertNotNull(AutoFollowup::violation('Temos uma promoção', $cfg));
        $this->assertNotNull(AutoFollowup::violation('', $cfg));
        $this->assertNotNull(AutoFollowup::violation(str_repeat('a', 800), $cfg));

        $cfg->max_discount_pct = 10;
        $this->assertNull(AutoFollowup::violation('Consigo 10% de desconto', $cfg));
        $this->assertStringContainsString('10%', AutoFollowup::violation('Consigo 25% de desconto', $cfg));
    }

    public function test_a_draft_that_breaks_a_rule_is_stored_blocked_and_never_sent(): void
    {
        $this->quietDeal();
        $this->cfg(['require_approval' => false]);
        $this->llm('Só hoje: 50% de desconto!');

        $r = app(AutoFollowup::class)->run();
        $this->assertSame(1, $r['blocked']);
        $this->assertSame(0, $r['sent']);
        $this->assertSame('blocked', CopilotAction::firstOrFail()->status);
        Queue::assertNothingPushed();
    }

    public function test_approval_expires_when_the_customer_answered_meanwhile_and_edits_are_checked(): void
    {
        [$deal, $chat] = $this->quietDeal();
        $this->cfg();
        $a = CopilotAction::create(['user_id' => $this->owner->id, 'chat_id' => $chat->id, 'body' => 'Oi', 'status' => 'pending']);
        $this->say($chat, false, now()->addMinute(), 'Oi, vi sim!');
        $this->actingAs($this->owner)->post(route('copilot.approve', $a->id));
        $this->assertSame('expired', $a->fresh()->status);
        Queue::assertNothingPushed();

        $b = CopilotAction::create(['user_id' => $this->owner->id, 'chat_id' => $chat->id, 'body' => 'Oi', 'status' => 'pending']);
        $this->actingAs($this->owner)->post(route('copilot.approve', $b->id), ['body' => 'Desconto de 90%'])->assertSessionHas('error');
        $this->assertSame('pending', $b->fresh()->status);
    }

    public function test_settings_screen_keeps_approval_unless_autonomy_is_ticked(): void
    {
        $payload = ['followup_enabled' => 1, 'max_per_day' => 10, 'max_per_contact' => 2, 'min_silence_hours' => 24, 'quiet_start' => 20, 'quiet_end' => 8, 'max_discount_pct' => 0, 'min_chance' => 20];
        $this->actingAs($this->owner)->put(route('copilot.update'), $payload)->assertSessionHasNoErrors();
        $this->assertTrue(CopilotSetting::for($this->owner->id)->require_approval);
        $this->actingAs($this->owner)->put(route('copilot.update'), $payload + ['autonomous' => 1]);
        $this->assertFalse(CopilotSetting::for($this->owner->id)->require_approval);
        $this->actingAs($this->owner)->get(route('copilot.index'))->assertOk()->assertSee(__('Sales copilot'));
    }

    public function test_command_runs(): void
    {
        $this->quietDeal();
        $this->cfg();
        $this->llm('Oi Ana');
        $this->artisan('copilot:run')->assertSuccessful();
        $this->assertSame(1, CopilotAction::count());
    }

    // ---- 2. predictive lead score and churn -----------------------------------------------------------------------------

    public function test_lead_score_learns_from_closed_deals_of_the_same_origin(): void
    {
        $pl = $this->funnel->defaultFor($this->owner);
        $open = $this->funnel->open($pl, ['title' => 'Novo', 'origin' => 'Indicação', 'expected_close_date' => now()->addDays(3)]);
        $base = app(DealForecast::class)->scoreMany(collect([$open]))[$open->id]['score'];

        foreach (range(1, 8) as $i) {
            $d = $this->funnel->open($pl, ['title' => "W$i", 'origin' => 'Indicação']);
            Deal::whereKey($d->id)->update(['status' => 'won']);
        }
        Cache::flush();
        $f = app(DealForecast::class)->scoreMany(collect([$open->fresh()]))[$open->id];
        $this->assertGreaterThan($base, $f['score']);
        $this->assertStringContainsString('Indicação', collect($f['reasons'])->last()['text']);

        // lost history pulls it down; too few deals change nothing
        Deal::where('origin', 'Indicação')->where('status', 'won')->update(['status' => 'lost']);
        Cache::flush();
        $this->assertLessThan($base, app(DealForecast::class)->scoreMany(collect([$open->fresh()]))[$open->id]['score']);

        Deal::where('status', 'lost')->limit(5)->delete();
        Cache::flush();
        $this->assertSame($base, app(DealForecast::class)->scoreMany(collect([$open->fresh()]))[$open->id]['score']);
        $this->assertSame([], app(HistoricalWinRate::class)->model($this->owner->id)['origin']);
    }

    public function test_churn_risk_compares_silence_with_the_persons_own_rhythm(): void
    {
        $c = Contact::create(['user_id' => $this->owner->id, 'name' => 'Beto', 'contact' => '5595999990002']);
        $chat = Chat::create(['user_id' => $this->owner->id, 'instance_id' => $this->inst->id, 'contact_id' => $c->id, 'remote_jid' => '5595999990002@s.whatsapp.net']);
        $svc = app(ChurnRisk::class);
        $this->say($chat, false, now()->subDays(60));
        $this->assertNull($svc->calculate($c)['risk'], 'not enough history is not guessed');

        // writes every ~2 days, then 40 days of silence
        foreach ([60, 58, 56, 54, 52, 50] as $d) {
            $this->say($chat, false, now()->subDays($d + 0));
        }
        $this->say($chat, true, now()->subDays(30));
        $this->say($chat, true, now()->subDays(20));
        $r = $svc->refresh($c->fresh());
        $this->assertGreaterThanOrEqual(60, $r['risk']);
        $this->assertSame('high', $r['level']);
        $this->assertSame($r['risk'], (int) $c->fresh()->churn_risk);

        // an active customer is low risk
        $a = Contact::create(['user_id' => $this->owner->id, 'name' => 'Ana', 'contact' => '5595999990003']);
        $ch = Chat::create(['user_id' => $this->owner->id, 'instance_id' => $this->inst->id, 'contact_id' => $a->id, 'remote_jid' => '5595999990003@s.whatsapp.net']);
        foreach ([6, 4, 2, 0] as $d) {
            $this->say($ch, false, now()->subDays($d));
        }
        $this->assertSame('low', $svc->calculate($a)['level']);

        // opted out: never scored
        Contact::whereKey($c->id)->update(['consent_status' => 'revoked']);
        $this->assertNull($svc->calculate($c->fresh())['risk']);
    }

    public function test_churn_refresh_command_batches(): void
    {
        $c = Contact::create(['user_id' => $this->owner->id, 'name' => 'Beto', 'contact' => '5595999990002']);
        $chat = Chat::create(['user_id' => $this->owner->id, 'instance_id' => $this->inst->id, 'contact_id' => $c->id, 'remote_jid' => 'x@s.whatsapp.net']);
        foreach ([9, 7, 5, 3] as $d) {
            $this->say($chat, false, now()->subDays($d));
        }
        $this->assertSame(1, app(ChurnRisk::class)->refreshDue($this->owner->id));
        $this->assertNotNull($c->fresh()->churn_updated_at);
        $this->assertSame(0, app(ChurnRisk::class)->refreshDue($this->owner->id), 'fresh ones are skipped');
    }

    // ---- 3. summary and next best action --------------------------------------------------------------------------------

    public function test_summary_is_cached_until_a_new_message_arrives(): void
    {
        [$deal, $chat] = $this->quietDeal();
        $this->llm('```json {"summary":"Ana pediu o preço e recebeu a proposta.","sentiment":"positive","objections":["prazo"],"next_action":"Ligar amanhã","suggested_reply":"Oi Ana, alguma dúvida?"} ```');
        $svc = app(ChatSummarizer::class);

        $before = $svc->forChat($chat, $this->owner);
        $this->assertNull($before['summary']);
        $this->assertNotSame('', (string) $before['next_action'], 'rule-based action works without the AI');

        $s = $svc->forChat($chat, $this->owner, true);
        $this->assertSame('positive', $s['sentiment']);
        $this->assertSame(['prazo'], $s['objections']);
        $this->assertSame('Ligar amanhã', $s['next_action']);
        Http::assertSentCount(1);

        $this->assertFalse($svc->forChat($chat, $this->owner)['stale']);
        Http::assertSentCount(1);

        $this->say($chat, false, now(), 'Fechado!');
        $this->assertTrue($svc->forChat($chat, $this->owner)['stale']);
        Http::assertSentCount(1);
    }

    public function test_summary_parser_is_tolerant(): void
    {
        $p = ChatSummarizer::parse('Claro! {"summary":"ok","sentiment":"ANGRY","objections":"x"} fim');
        $this->assertSame('ok', $p['summary']);
        $this->assertNull($p['sentiment']);
        $this->assertSame([], $p['objections']);
        $this->assertSame('texto livre', ChatSummarizer::parse('texto livre')['summary']);
    }

    public function test_chat_panel_endpoints_and_ownership(): void
    {
        [$deal, $chat] = $this->quietDeal();
        $this->llm('{"summary":"Resumo","sentiment":"neutral","objections":[],"next_action":"Responder","suggested_reply":"Oi"}');
        $this->actingAs($this->owner);
        $this->getJson(route('chat.api.copilot.show', $chat->id))->assertOk()->assertJsonStructure(['summary', 'next_action', 'churn']);
        $this->postJson(route('chat.api.copilot.summarize', $chat->id))->assertOk()->assertJson(['summary' => 'Resumo']);

        $other = User::create(['name' => 'O', 'email' => 'o@t.dev', 'username' => 'o', 'password' => 'x'])->fresh();
        $this->actingAs($other)->getJson(route('chat.api.copilot.show', $chat->id))->assertForbidden();
    }

    // ---- REST and MCP tools -----------------------------------------------------------------------------------------------

    private function tool(string $name, array $args = [])
    {
        Sanctum::actingAs($this->owner);

        return $this->postJson('/api/v1/tools/call', ['name' => $name, 'arguments' => $args]);
    }

    public function test_mcp_tools_cover_settings_drafts_leads_churn_and_summary(): void
    {
        $names = collect(\App\Services\Api\ToolRegistry::definitions(true))->pluck('function.name')->all();
        foreach (['get_copilot_settings', 'update_copilot_settings', 'list_copilot_drafts', 'approve_copilot_draft', 'reject_copilot_draft', 'run_copilot_followup',
            'get_lead_scores', 'get_churn_risk', 'refresh_churn_risk', 'summarize_conversation'] as $t) {
            $this->assertContains($t, $names, $t);
            $this->assertArrayHasKey($t, \App\Services\Api\ToolRegistry::handlers());
        }

        [$deal, $chat, $c] = $this->quietDeal();
        $this->tool('update_copilot_settings', ['followup_enabled' => true, 'max_discount_pct' => 5, 'quiet_start' => 0, 'quiet_end' => 0, 'min_chance' => 0])->assertOk();
        $this->assertTrue(CopilotSetting::for($this->owner->id)->followup_enabled);
        $this->assertTrue(CopilotSetting::for($this->owner->id)->require_approval, 'autonomy is never switched on by accident');
        $this->tool('get_copilot_settings')->assertOk()->assertJsonPath('result.data.max_discount_pct', 5);
        $this->tool('update_copilot_settings', ['max_per_contact' => 99])->assertStatus(422);

        $this->llm('Oi Ana, tudo bem?');
        $this->tool('run_copilot_followup')->assertOk()->assertJsonPath('result.data.drafted', 1);
        $id = $this->tool('list_copilot_drafts')->assertOk()->json('result.data.0.id');
        $this->tool('approve_copilot_draft', ['action_id' => $id, 'body' => 'Desconto de 40%'])->assertStatus(422);
        $this->tool('approve_copilot_draft', ['action_id' => $id])->assertOk()->assertJsonPath('result.data.sent', true);
        Queue::assertPushed(SendChatMessageJob::class);

        $d2 = CopilotAction::create(['user_id' => $this->owner->id, 'chat_id' => $chat->id, 'body' => 'x', 'status' => 'pending']);
        $this->tool('reject_copilot_draft', ['action_id' => $d2->id])->assertOk();
        $this->assertSame('rejected', $d2->fresh()->status);

        $this->tool('get_lead_scores')->assertOk()->assertJsonPath('result.data.0.title', 'Proposta Ana');
        $this->tool('refresh_churn_risk', ['contact_id' => $c->id])->assertOk();
        $this->tool('get_churn_risk', ['min_risk' => 0])->assertOk();
        $this->tool('summarize_conversation', ['chat_id' => $chat->id])->assertOk()->assertJsonStructure(['result' => ['data' => ['next_action']]]);

        // REST twins
        Sanctum::actingAs($this->owner);
        $this->getJson('/api/v1/copilot/leads')->assertOk();
        $this->getJson('/api/v1/copilot/conversations/' . $chat->id . '/summary')->assertOk();
    }

    public function test_team_roles_and_other_accounts(): void
    {
        $agent = User::create(['name' => 'Ag', 'email' => 'a@t.dev', 'username' => 'ag', 'password' => 'x'])->fresh();
        $agent->forceFill(['parent_user_id' => $this->owner->id, 'team_role' => \App\Services\Team\TeamRoles::AGENT, 'active' => true])->save();
        $this->assertSame('automations', \App\Services\Team\TeamRoles::requiredForTool('approve_copilot_draft'));
        $this->assertSame('chat', \App\Services\Team\TeamRoles::requiredForTool('summarize_conversation'));

        [$deal, $chat] = $this->quietDeal();
        $a = CopilotAction::create(['user_id' => $this->owner->id, 'chat_id' => $chat->id, 'body' => 'x', 'status' => 'pending']);
        $other = User::create(['name' => 'O', 'email' => 'o@t.dev', 'username' => 'o', 'password' => 'x', 'role' => 'admin'])->fresh();
        $this->actingAs($other)->post(route('copilot.approve', $a->id))->assertNotFound();
        $this->assertSame('pending', $a->fresh()->status);
    }
}
