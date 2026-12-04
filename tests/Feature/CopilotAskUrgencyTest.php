<?php

namespace Tests\Feature;

use App\Models\AiProfile;
use App\Models\Chat;
use App\Models\ChatMessage;
use App\Models\Contact;
use App\Models\CopilotSetting;
use App\Models\CrmQuestion;
use App\Models\CsatSurvey;
use App\Models\Instance;
use App\Models\Task;
use App\Models\UrgencyAlert;
use App\Models\User;
use App\Services\AI\Llm\LlmException;
use App\Services\Copilot\CrmAsk;
use App\Services\Copilot\CrmQueries;
use App\Services\Copilot\CustomerBriefing;
use App\Services\Copilot\UrgencyWatch;
use App\Services\Pipeline\SalesPipeline;
use App\Services\Team\TeamRoles;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

/** Urgency alerts, customer briefing and "Ask the CRM" (services, screens, REST and MCP tools). */
class CopilotAskUrgencyTest extends TestCase
{
    use CreatesTestSchema;

    private User $owner;
    private Instance $inst;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTestSchema();
        Redis::spy();
        Queue::fake();
        Cache::flush();
        $this->owner = User::create(['name' => 'Dono', 'email' => 'd@t.dev', 'username' => 'd', 'password' => 'x', 'role' => 'admin'])->fresh();
        $this->inst = Instance::create(['user_id' => $this->owner->id, 'name' => 'n', 'instance_name' => 'i', 'status' => 'connected']);
    }

    private function agent(): void
    {
        AiProfile::create(['user_id' => $this->owner->id, 'name' => 'A', 'enabled' => true, 'provider' => 'groq', 'model' => 'm', 'temperature' => 0.5, 'max_tokens' => 300, 'api_key' => 'k']);
    }

    private function reply(string $text): array
    {
        return ['choices' => [['message' => ['content' => $text]]], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1]];
    }

    private function chat(string $name = 'Ana', ?User $owner = null): Chat
    {
        $owner ??= $this->owner;
        $c = Contact::create(['user_id' => $owner->id, 'name' => $name, 'contact' => '55959999' . random_int(10000, 99999)]);

        return Chat::create(['user_id' => $owner->id, 'instance_id' => $this->inst->id, 'contact_id' => $c->id, 'remote_jid' => $c->contact . '@s.whatsapp.net', 'name' => $name]);
    }

    private function msg(Chat $chat, string $body, bool $fromMe = false): ChatMessage
    {
        return ChatMessage::create(['chat_id' => $chat->id, 'instance_id' => $this->inst->id, 'user_id' => $chat->user_id, 'message_id' => uniqid(), 'from_me' => $fromMe, 'type' => 'text', 'body' => $body, 'message_timestamp' => now()]);
    }

    private function on(): void
    {
        CopilotSetting::updateOrCreate(['user_id' => $this->owner->id], ['urgency_alerts' => true]);
    }

    private function tool(string $name, array $args = [])
    {
        Sanctum::actingAs($this->owner);

        return $this->postJson('/api/v1/tools/call', ['name' => $name, 'arguments' => $args]);
    }

    // ---- urgency alerts ---------------------------------------------------------------------------------------------------

    public function test_rules_score_anger_legal_cancel_and_shouting(): void
    {
        $this->assertSame('none', UrgencyWatch::analyze('Oi, bom dia! Qual o horário de funcionamento?')['level']);
        $this->assertSame(0, UrgencyWatch::analyze('')['score']);

        $legal = UrgencyWatch::analyze('Vou procurar o Procon e meu advogado, isso é um absurdo');
        $this->assertSame('high', $legal['level']);
        $this->assertEqualsCanonicalizing(['legal', 'anger'], $legal['reasons']);
        $this->assertSame(80, $legal['score']);

        $this->assertContains('cancel', UrgencyWatch::analyze('Quero cancelar o pedido')['reasons']);
        $this->assertContains('cancel', UrgencyWatch::analyze('I want a refund')['reasons']);
        $this->assertContains('anger', UrgencyWatch::analyze('Esto es una estafa')['reasons']);
        $this->assertContains('urgent', UrgencyWatch::analyze('Preciso disso urgente!')['reasons']);
        $this->assertContains('shouting', UrgencyWatch::analyze('ME RESPONDAM AGORA POR FAVOR')['reasons']);
        $this->assertContains('shouting', UrgencyWatch::analyze('Cadê meu pedido???')['reasons']);
        $this->assertSame(['legal'], UrgencyWatch::analyze('Falei com o advogado')['reasons'], 'one hit per category');
        $this->assertNotContains('legal', UrgencyWatch::analyze('Qual o processo de compra?')['reasons'], 'ordinary word is not a threat');
    }

    public function test_alert_flags_the_chat_once_and_only_when_turned_on(): void
    {
        $chat = $this->chat();
        $m = $this->msg($chat, 'Vou no Procon, isso é um absurdo!');
        $svc = app(UrgencyWatch::class);

        $this->assertNull($svc->onInbound($chat, $this->owner, $m), 'off by default');
        $this->assertNull($chat->fresh()->needs_human_at);

        $this->on();
        $a = $svc->onInbound($chat->fresh(), $this->owner, $m);
        $this->assertNotNull($a);
        $this->assertSame('high', $a->level);
        $this->assertNotNull($chat->fresh()->needs_human_at);
        $this->assertStringContainsString('Urgent', (string) $chat->fresh()->needs_human_reason);

        $this->assertNull($svc->onInbound($chat->fresh(), $this->owner, $this->msg($chat, 'Vou processar vocês, absurdo')), 'cooldown: one alert per chat per period');
        $this->assertSame(1, UrgencyAlert::count());
    }

    public function test_calm_messages_and_closed_chats_do_not_alert(): void
    {
        $this->on();
        $svc = app(UrgencyWatch::class);
        $chat = $this->chat();
        $this->assertNull($svc->onInbound($chat, $this->owner, $this->msg($chat, 'Obrigado, até logo')));
        $closed = $this->chat('Bia');
        $cm = $this->msg($closed, 'quero cancelar'); // an inbound message reopens a chat, so close it afterwards
        UrgencyAlert::query()->delete();
        $closed->forceFill(['closed_at' => now()])->save();
        $this->assertNull($svc->onInbound($closed->fresh(), $this->owner, $cm));
        $this->assertSame(0, UrgencyAlert::count());
    }

    public function test_list_shows_only_open_alerts_and_handle_closes_one(): void
    {
        $this->on();
        $svc = app(UrgencyWatch::class);
        $chat = $this->chat();
        $this->msg($chat, 'Quero cancelar, é um golpe!'); // the inbound hook raises the alert itself
        $a = UrgencyAlert::where('chat_id', $chat->id)->firstOrFail();
        $rows = $svc->list($this->owner->id);
        $this->assertCount(1, $rows);
        $this->assertSame($chat->id, $rows[0]['chat_id']);
        $this->assertTrue($rows[0]['open']);

        $svc->handle($a);
        $this->assertSame([], $svc->list($this->owner->id));
        $this->assertCount(1, $svc->list($this->owner->id, 7, false), 'history keeps it');

        // answered by a person: needs_human cleared, the alert is no longer open
        $other = $this->chat('Bia');
        $this->msg($other, 'Vou processar vocês, advogado!');
        $other->fresh()->forceFill(['needs_human_at' => null])->save();
        $this->assertSame([], $svc->list($this->owner->id));
    }

    // ---- customer briefing ------------------------------------------------------------------------------------------------

    private function briefable(): Chat
    {
        $chat = $this->chat('Ana');
        $funnel = app(SalesPipeline::class);
        $won = $funnel->open($funnel->defaultFor($this->owner), ['title' => 'Plano anual', 'value' => 1200, 'chat_id' => $chat->id, 'contact_id' => $chat->contact_id]);
        $won->update(['status' => 'won', 'closed_at' => now()->subMonth()]);
        $funnel->open($funnel->defaultFor($this->owner), ['title' => 'Upgrade', 'value' => 300, 'chat_id' => $chat->id, 'contact_id' => $chat->contact_id]);
        Task::create(['user_id' => $this->owner->id, 'title' => 'Ligar', 'created_by' => $this->owner->id, 'assigned_to' => $this->owner->id, 'contact_id' => $chat->contact_id, 'due_at' => now()->subDay()]);
        Contact::whereKey($chat->contact_id)->update(['churn_risk' => 75, 'churn_reasons' => json_encode([['text' => 'silent']])]);
        CsatSurvey::create(['user_id' => $this->owner->id, 'chat_id' => $chat->id, 'scale' => 'csat', 'status' => 'answered', 'score' => 1, 'sent_at' => now(), 'answered_at' => now()]);
        $this->msg($chat, 'Oi, preciso de ajuda');
        $this->msg($chat, 'Claro, já vejo', true);

        return $chat->fresh();
    }

    public function test_briefing_gathers_the_customer_story(): void
    {
        $chat = $this->briefable();
        $b = app(CustomerBriefing::class)->forChat($chat);

        $this->assertSame('Ana', $b['contact']['name']);
        $this->assertSame(1, $b['deals']['won_count']);
        $this->assertSame(1200.0, $b['deals']['won_total']);
        $this->assertSame('Upgrade', $b['deals']['open'][0]['title']);
        $this->assertTrue($b['tasks'][0]['overdue']);
        $this->assertSame(75, $b['churn']['risk']);
        $this->assertSame(1, $b['csat']['score']);
        $this->assertCount(2, $b['recent_messages']);
        $this->assertSame('customer', $b['recent_messages'][0]['from']);

        $text = implode(' | ', $b['highlights']);
        $this->assertStringContainsString('Risk of leaving: 75/100', $text);
        $this->assertStringContainsString('Bought 1 time(s)', $text);
        $this->assertStringContainsString('Open deal "Upgrade"', $text);
        $this->assertStringContainsString('Last satisfaction answer was low', $text);
        $this->assertStringContainsString('overdue task', $text);
    }

    public function test_briefing_flags_opt_out_and_urgency_and_handles_no_contact(): void
    {
        $this->on();
        $chat = $this->chat('Caio');
        Contact::whereKey($chat->contact_id)->update(['consent_status' => 'revoked']);
        app(UrgencyWatch::class)->onInbound($chat->fresh(), $this->owner, $this->msg($chat, 'Quero cancelar já!!!'));
        $b = app(CustomerBriefing::class)->forChat($chat->fresh());
        $this->assertTrue($b['contact']['opted_out']);
        $this->assertStringContainsString('opted out', $b['highlights'][0]);
        $this->assertStringContainsString('Urgent', $b['highlights'][1]);
        $this->assertStringContainsString('No purchases yet', implode('|', $b['highlights']));

        $orphan = Chat::create(['user_id' => $this->owner->id, 'instance_id' => $this->inst->id, 'remote_jid' => 'x@s.whatsapp.net', 'name' => 'x']);
        $this->assertNull(app(CustomerBriefing::class)->forChat($orphan));
    }

    public function test_briefing_screen_and_ownership(): void
    {
        $chat = $this->briefable();
        $this->actingAs($this->owner)->getJson(route('chat.api.copilot.briefing', $chat->id))->assertOk()->assertJsonPath('contact.name', 'Ana')->assertJsonStructure(['highlights']);
        $other = User::create(['name' => 'O', 'email' => 'o@t.dev', 'username' => 'o', 'password' => 'x'])->fresh();
        $this->actingAs($other)->getJson(route('chat.api.copilot.briefing', $chat->id))->assertForbidden();
    }

    // ---- ask the CRM ------------------------------------------------------------------------------------------------------

    public function test_plan_parser_keeps_only_listed_queries(): void
    {
        $p = CrmAsk::parsePlan("```json\n{\"queries\":[{\"name\":\"deals_won\",\"params\":{\"days\":7}},{\"name\":\"drop_table\"},{\"name\":\"deals_won\"},\"top_leads\",{\"name\":\"overdue_tasks\"},{\"name\":\"new_contacts\"}]}\n```", 3);
        $this->assertSame(['deals_won', 'top_leads', 'overdue_tasks'], array_column($p, 'name'));
        $this->assertSame(['days' => 7], $p[0]['params']);
        $this->assertSame([], CrmAsk::parsePlan('sem json'));
        $this->assertSame([], CrmAsk::parsePlan('{"queries":"x"}'));
    }

    public function test_params_are_clamped_and_unknown_ones_dropped(): void
    {
        $this->assertSame(['days' => 365], CrmQueries::cleanParams('deals_won', ['days' => 99999, 'evil' => 1]));
        $this->assertSame(['days' => 1], CrmQueries::cleanParams('deals_won', ['days' => -5]));
        $this->assertSame(['days' => 30], CrmQueries::cleanParams('deals_won', ['days' => 'abc']));
        $this->assertSame([], CrmQueries::cleanParams('open_deals_summary', ['days' => 3]));
        $this->expectException(\InvalidArgumentException::class);
        app(CrmQueries::class)->run('delete_everything', $this->owner->id);
    }

    public function test_queries_are_scoped_to_the_account(): void
    {
        $funnel = app(SalesPipeline::class);
        $mine = $funnel->open($funnel->defaultFor($this->owner), ['title' => 'Meu', 'value' => 100]);
        $mine->update(['status' => 'won', 'closed_at' => now()]);
        $other = User::create(['name' => 'O', 'email' => 'o@t.dev', 'username' => 'o', 'password' => 'x'])->fresh();
        $theirs = $funnel->open($funnel->defaultFor($other), ['title' => 'Deles', 'value' => 9999]);
        $theirs->update(['status' => 'won', 'closed_at' => now()]);

        $r = app(CrmQueries::class)->run('deals_won', $this->owner->id, ['days' => 30]);
        $this->assertSame(1, $r['count']);
        $this->assertSame(100.0, $r['total_value']);
        $this->assertSame(0, app(CrmQueries::class)->run('open_deals_summary', $this->owner->id)['count']);
    }

    public function test_waiting_conversations_and_overdue_tasks(): void
    {
        $chat = $this->chat('Ana');
        $chat->forceFill(['last_message_from_me' => false, 'unread_count' => 2, 'last_message_at' => now()->subHour()])->save();
        Task::create(['user_id' => $this->owner->id, 'title' => 'Atrasada', 'created_by' => $this->owner->id, 'assigned_to' => $this->owner->id, 'due_at' => now()->subDay()]);
        $q = app(CrmQueries::class);
        $this->assertSame(1, $q->run('unanswered_conversations', $this->owner->id)['count']);
        $this->assertSame('Atrasada', $q->run('overdue_tasks', $this->owner->id)['tasks'][0]['title']);
        $this->assertSame(1, $q->run('new_contacts', $this->owner->id, ['days' => 7])['new_contacts']);
    }

    public function test_ask_chooses_runs_and_phrases_then_logs(): void
    {
        $this->agent();
        $funnel = app(SalesPipeline::class);
        $funnel->open($funnel->defaultFor($this->owner), ['title' => 'Proposta', 'value' => 250]);
        Http::fake(['*' => Http::sequence()->push($this->reply('{"queries":[{"name":"open_deals_summary"}]}'))->push($this->reply('Você tem 1 negócio aberto, de 250.'))]);

        $r = app(CrmAsk::class)->ask($this->owner, 'Quantos negócios abertos eu tenho?');
        $this->assertSame('Você tem 1 negócio aberto, de 250.', $r['answer']);
        $this->assertSame(['open_deals_summary'], $r['queries']);
        $this->assertSame(1, $r['data']['open_deals_summary']['result']['count']);
        Http::assertSentCount(2);
        $row = CrmQuestion::first();
        $this->assertSame(['open_deals_summary'], $row->queries);
        $this->assertSame($this->owner->id, (int) $row->asked_by);
    }

    public function test_ask_without_a_matching_query_does_not_call_the_ai_twice(): void
    {
        $this->agent();
        Http::fake(['*' => Http::response($this->reply('{"queries":[]}'))]);
        $r = app(CrmAsk::class)->ask($this->owner, 'Qual a capital da França?');
        $this->assertSame([], $r['queries']);
        $this->assertStringContainsString('cannot answer', $r['answer']);
        Http::assertSentCount(1);
    }

    public function test_ask_needs_an_agent_and_a_question(): void
    {
        try {
            app(CrmAsk::class)->ask($this->owner, 'oi?');
            $this->fail('no agent');
        } catch (LlmException $e) {
            $this->assertStringContainsString('AI agent', $e->getMessage());
        }
        $this->agent();
        $this->expectException(LlmException::class);
        app(CrmAsk::class)->ask($this->owner, '   ');
    }

    public function test_ask_masks_personal_identifiers_before_the_second_call(): void
    {
        $this->agent();
        $ana = $this->chat('Ana 11999998888');
        $ana->forceFill(['last_message_from_me' => false, 'unread_count' => 1, 'last_message_at' => now()])->save();
        Http::fake(['*' => Http::sequence()->push($this->reply('{"queries":[{"name":"unanswered_conversations"}]}'))->push($this->reply('Uma pessoa espera.'))]);
        app(CrmAsk::class)->ask($this->owner, 'Quem espera resposta?');
        $sent = Http::recorded()->map(fn ($p) => json_encode($p[0]->data()))->last();
        $this->assertStringNotContainsString('11999998888', $sent);
    }

    // ---- settings, screens, REST and MCP ----------------------------------------------------------------------------------

    public function test_settings_screens_and_roles(): void
    {
        $this->actingAs($this->owner)->put(route('copilot.update'), ['max_per_day' => 5, 'max_per_contact' => 1, 'min_silence_hours' => 24, 'quiet_start' => 20, 'quiet_end' => 8, 'max_discount_pct' => 0,
            'min_chance' => 0, 'urgency_alerts' => 1])->assertSessionHasNoErrors();
        $this->assertTrue(CopilotSetting::for($this->owner->id)->urgency_alerts);

        $this->actingAs($this->owner)->get(route('copilot.tools'))->assertOk()->assertSee('Ask your CRM');
        $this->agent();
        Http::fake(['*' => Http::sequence()->push($this->reply('{"queries":[{"name":"overdue_tasks"}]}'))->push($this->reply('Nenhuma tarefa atrasada.'))]);
        $this->actingAs($this->owner)->post(route('copilot.tools.ask'), ['question' => 'Tem tarefa atrasada?'])->assertRedirect()->assertSessionHas('ask_answer', 'Nenhuma tarefa atrasada.');

        foreach (['get_customer_briefing' => 'chat', 'list_urgent_conversations' => 'chat', 'resolve_urgent_alert' => 'chat', 'ask_crm' => 'reports'] as $t => $perm) {
            $this->assertSame($perm, TeamRoles::requiredForTool($t));
        }
    }

    public function test_rest_and_mcp_tools(): void
    {
        $names = collect(\App\Services\Api\ToolRegistry::definitions(true))->pluck('function.name')->all();
        foreach (['get_customer_briefing', 'list_urgent_conversations', 'resolve_urgent_alert', 'ask_crm'] as $t) {
            $this->assertContains($t, $names);
            $this->assertArrayHasKey($t, \App\Services\Api\ToolRegistry::handlers());
        }
        $this->on();
        $chat = $this->briefable();
        $this->msg($chat, 'Vou no Procon, absurdo!');
        $a = UrgencyAlert::where('chat_id', $chat->id)->firstOrFail();

        $this->tool('get_customer_briefing', ['chat_id' => $chat->id])->assertOk()->assertJsonPath('result.data.contact.name', 'Ana');
        $this->tool('get_customer_briefing', ['contact_id' => $chat->contact_id])->assertOk()->assertJsonPath('result.data.deals.won_count', 1);
        $this->tool('get_customer_briefing', [])->assertStatus(422);
        $this->getJson('/api/v1/copilot/briefing?chat_id=999999')->assertNotFound();

        $this->tool('list_urgent_conversations')->assertOk()->assertJsonPath('result.data.0.chat_id', $chat->id);
        $this->getJson('/api/v1/copilot/urgent')->assertOk();
        $this->tool('resolve_urgent_alert', ['alert_id' => $a->id])->assertOk()->assertJsonPath('result.data.handled', true);
        $this->tool('list_urgent_conversations')->assertOk()->assertJsonCount(0, 'result.data');

        $this->agent();
        Http::fake(['*' => Http::sequence()->push($this->reply('{"queries":[{"name":"open_deals_summary"}]}'))->push($this->reply('Há 1 negócio.'))]);
        $this->tool('ask_crm', ['question' => 'Quantos negócios?'])->assertOk()->assertJsonPath('result.data.answer', 'Há 1 negócio.');
        $this->postJson('/api/v1/copilot/ask', [])->assertStatus(422);
    }
}
