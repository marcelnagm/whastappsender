<?php

namespace Tests\Feature;

use App\Models\AiProfile;
use App\Models\Chat;
use App\Models\ChatMessage;
use App\Models\ChatSentiment;
use App\Models\CompetitorMention;
use App\Models\Contact;
use App\Models\CopilotSetting;
use App\Models\Deal;
use App\Models\Digest as DigestRow;
use App\Models\Instance;
use App\Models\TeamGoal;
use App\Models\User;
use App\Services\AI\Llm\LlmException;
use App\Services\Copilot\CompetitorWatch;
use App\Services\Copilot\Digest;
use App\Services\Copilot\RevenueForecast;
use App\Services\Copilot\SentimentTrend;
use App\Services\Pipeline\SalesPipeline;
use App\Services\Team\TeamRoles;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

/** Sentiment trend, competitor mentions, business digest and revenue forecast (services, REST and MCP tools). */
class CopilotSignalsTest extends TestCase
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

    private function llm(string $text): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => $text]]], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1]])]);
    }

    private function chat(string $name = 'Ana'): Chat
    {
        $c = Contact::create(['user_id' => $this->owner->id, 'name' => $name, 'contact' => '55959999' . random_int(10000, 99999)]);

        return Chat::create(['user_id' => $this->owner->id, 'instance_id' => $this->inst->id, 'contact_id' => $c->id, 'remote_jid' => $c->contact . '@s.whatsapp.net', 'name' => $name]);
    }

    private function msg(Chat $chat, string $body, bool $fromMe = false): ChatMessage
    {
        return ChatMessage::create(['chat_id' => $chat->id, 'instance_id' => $this->inst->id, 'user_id' => $chat->user_id, 'message_id' => uniqid(), 'from_me' => $fromMe, 'type' => 'text', 'body' => $body, 'message_timestamp' => now()]);
    }

    private function tool(string $name, array $args = [])
    {
        Sanctum::actingAs($this->owner);

        return $this->postJson('/api/v1/tools/call', ['name' => $name, 'arguments' => $args]);
    }

    // ---- sentiment --------------------------------------------------------------------------------------------------------

    public function test_sentiment_is_parsed_clamped_and_trend_is_known(): void
    {
        $this->assertSame(['score' => -2, 'summary' => 'Bravo'], SentimentTrend::parse('ok {"score":-9,"summary":"Bravo"}'));
        $this->assertSame(2, SentimentTrend::parse('{"score":"5"}')['score']);
        $this->assertNull(SentimentTrend::parse('sem json'));
        $this->assertNull(SentimentTrend::parse('{"summary":"x"}'));
        $this->assertSame('down', SentimentTrend::trend(1, -1));
        $this->assertSame('up', SentimentTrend::trend(-1, 0));
        $this->assertSame('flat', SentimentTrend::trend(null, 1));
    }

    public function test_sentiment_is_read_cached_and_re_read_when_the_customer_writes_again(): void
    {
        $this->agent();
        $chat = $this->chat();
        $this->msg($chat, 'Oi, tudo bem?');
        $this->msg($chat, 'Adorei o atendimento');
        $this->llm('{"score":2,"summary":"Encantado"}');
        $svc = app(SentimentTrend::class);

        $r = $svc->read($chat, $this->owner);
        $this->assertSame(2, $r['score']);
        $this->assertSame('very_positive', $r['label']);
        $this->assertFalse($r['cached']);

        $this->llm('{"score":-1,"summary":"nope"}');
        $this->assertTrue($svc->read($chat, $this->owner)['cached']);
        Http::assertNothingSent();

        $this->msg($chat, 'Mas o pedido atrasou, estou chateado');
        $this->llm('{"score":-1,"summary":"Frustrado com o atraso"}');
        $r = $svc->read($chat, $this->owner);
        $this->assertSame(-1, $r['score']);
        $this->assertSame(2, $r['previous_score']);
        $this->assertSame('down', $r['trend']);
        $this->assertSame(1, ChatSentiment::count());
    }

    public function test_sentiment_needs_messages_and_an_agent(): void
    {
        $chat = $this->chat();
        $this->msg($chat, 'oi');
        try {
            app(SentimentTrend::class)->read($chat, $this->owner);
            $this->fail('too short');
        } catch (LlmException $e) {
            $this->assertStringContainsString('2 messages', $e->getMessage());
        }
        $this->msg($chat, 'alguém aí?');
        $this->expectException(LlmException::class);
        app(SentimentTrend::class)->read($chat, $this->owner);
    }

    public function test_daily_run_warns_only_when_turned_on_and_only_once(): void
    {
        $this->agent();
        $chat = $this->chat();
        $this->msg($chat, 'Isso é um absurdo');
        $this->msg($chat, 'Ninguém responde');
        $this->llm('{"score":-2,"summary":"Irritado"}');
        $svc = app(SentimentTrend::class);

        $this->assertSame(0, $svc->runAll(), 'off by default');
        CopilotSetting::updateOrCreate(['user_id' => $this->owner->id], ['sentiment_alerts' => true]);
        $this->assertSame(1, $svc->runAll());
        $this->assertSame(1, $this->owner->notifications()->count());
        $this->assertNotNull(ChatSentiment::first()->alerted_at);

        $this->msg($chat, 'E agora?');
        $this->assertSame(0, $svc->runAll(), 'one warning per chat per day');
    }

    public function test_sentiment_report_lists_negative_and_worsening(): void
    {
        $a = $this->chat('Ana');
        $b = $this->chat('Bia');
        ChatSentiment::create(['user_id' => $this->owner->id, 'chat_id' => $a->id, 'score' => -2, 'previous_score' => 0, 'trend' => 'down', 'summary' => 'Bravo']);
        ChatSentiment::create(['user_id' => $this->owner->id, 'chat_id' => $b->id, 'score' => 1, 'previous_score' => -1, 'trend' => 'up']);
        $r = app(SentimentTrend::class)->report($this->owner->id);

        $this->assertSame(2, $r['read']);
        $this->assertSame(-0.5, $r['average']);
        $this->assertSame($a->id, $r['negative'][0]['chat_id']);
        $this->assertSame('very_negative', $r['negative'][0]['label']);
        $this->assertCount(1, $r['worsening']);
        $this->assertSame($b->id, $r['improving'][0]['chat_id']);
    }

    // ---- competitors ------------------------------------------------------------------------------------------------------

    public function test_names_are_cleaned_and_matched_by_whole_word_without_accents_or_case(): void
    {
        $names = CompetitorWatch::names("Acme, Zênite Corp\nacme ;x");
        $this->assertSame(['Acme', 'Zênite Corp'], $names);
        $this->assertSame(['Zênite Corp'], CompetitorWatch::find('vi que a zenite corp tem preço menor', $names));
        $this->assertSame(['Acme'], CompetitorWatch::find('ACME cobra menos!', $names));
        $this->assertSame([], CompetitorWatch::find('academia e acmeria', $names), 'part of another word is not a mention');
    }

    public function test_mention_is_recorded_once_masked_and_only_with_names_configured(): void
    {
        $chat = $this->chat();
        $m = $this->msg($chat, 'A Acme faz por menos, meu email é joao@x.com');
        $svc = app(CompetitorWatch::class);
        $this->assertSame(0, $svc->onInbound($chat, $this->owner, $m), 'no competitor configured');

        CopilotSetting::updateOrCreate(['user_id' => $this->owner->id], ['competitors' => "Acme\nZenite"]);
        $this->assertSame(1, $svc->onInbound($chat, $this->owner, $m));
        $this->assertSame(0, $svc->onInbound($chat, $this->owner, $m), 'same message, same competitor: once');
        $this->assertStringNotContainsString('joao@x.com', CompetitorMention::first()->snippet);
        $this->assertSame(0, $svc->onInbound($chat, $this->owner, $this->msg($chat, 'A Acme?', true)), 'our own messages are ignored');
    }

    public function test_the_inbound_hook_records_mentions_and_the_report_joins_the_deals(): void
    {
        CopilotSetting::updateOrCreate(['user_id' => $this->owner->id], ['competitors' => 'Acme']);
        $chat = $this->chat();
        $this->msg($chat, 'Na Acme é mais barato');
        $this->assertSame(1, CompetitorMention::count());

        $funnel = app(SalesPipeline::class);
        $lost = $funnel->open($funnel->defaultFor($this->owner), ['title' => 'X', 'value' => 500, 'chat_id' => $chat->id, 'contact_id' => $chat->contact_id]);
        $lost->update(['status' => 'lost', 'closed_at' => now()]);
        $r = app(CompetitorWatch::class)->report($this->owner->id);

        $this->assertSame(1, $r['total_mentions']);
        $this->assertSame('Acme', $r['competitors'][0]['competitor']);
        $this->assertSame(1, $r['competitors'][0]['deals_lost']);
        $this->assertSame(500.0, $r['competitors'][0]['lost_value']);
        $this->assertSame(0, $r['competitors'][0]['deals_won']);
    }

    // ---- revenue forecast and goals ---------------------------------------------------------------------------------------

    public function test_status_rules(): void
    {
        $this->assertSame('no_goal', RevenueForecast::status(10, 20, null, 5)['status']);
        $this->assertSame('reached', RevenueForecast::status(100, 100, 100, 5)['status']);
        $this->assertSame('on_track', RevenueForecast::status(50, 95, 100, 5)['status']);
        $b = RevenueForecast::status(20, 40, 100, 4);
        $this->assertSame('behind', $b['status']);
        $this->assertSame(80.0, $b['missing']);
        $this->assertSame(20.0, $b['needed_per_day']);
        $this->assertSame(20, $b['pct']);
    }

    public function test_forecast_uses_pace_and_the_weighted_pipeline_of_the_month(): void
    {
        $at = now()->startOfMonth()->addDays(9)->setTime(12, 0); // day 10
        $funnel = app(SalesPipeline::class);
        $pipe = $funnel->defaultFor($this->owner);
        $d = $funnel->open($pipe, ['title' => 'Ganho', 'value' => 1000]);
        $d->update(['status' => 'won', 'closed_at' => $at->copy()->subDay(), 'assigned_to' => $this->owner->id]);
        $old = $funnel->open($pipe, ['title' => 'Mês passado', 'value' => 9999]);
        $old->update(['status' => 'won', 'closed_at' => $at->copy()->subMonths(2)]);
        $svc = app(RevenueForecast::class);
        $svc->setGoal($this->owner, 5000);
        $svc->setGoal($this->owner, 2000, $this->owner->id);

        $f = $svc->forecast($this->owner, $at);
        $days = $at->daysInMonth;
        $this->assertSame($at->format('Y-m'), $f['month']);
        $this->assertSame(10, $f['days_elapsed']);
        $this->assertSame(1000.0, $f['team']['won']);
        $this->assertSame(1, $f['team']['deals_won']);
        $this->assertSame(round(1000 / 10 * $days, 2), $f['team']['pace']);
        $this->assertSame(5000.0, $f['team']['target']);
        $this->assertSame($f['team']['pace'] >= 4500 ? 'on_track' : 'behind', $f['team']['status']);
        $this->assertSame(4000.0, $f['team']['missing']);
        $this->assertSame($this->owner->id, $f['people'][0]['member_id']);
        $this->assertSame(2000.0, $f['people'][0]['target']);
    }

    public function test_goal_is_updated_not_duplicated(): void
    {
        $svc = app(RevenueForecast::class);
        $svc->setGoal($this->owner, 100);
        $svc->setGoal($this->owner, 300);
        $this->assertSame(1, TeamGoal::count());
        $this->assertEquals(300, TeamGoal::first()->target);
    }

    // ---- digest -----------------------------------------------------------------------------------------------------------

    public function test_digest_gathers_the_numbers_keeps_history_and_notifies(): void
    {
        $chat = $this->chat();
        $this->msg($chat, 'Alguém?');
        $chat->forceFill(['last_message_from_me' => false, 'unread_count' => 1, 'last_message_at' => now()])->save();
        $funnel = app(SalesPipeline::class);
        $d = $funnel->open($funnel->defaultFor($this->owner), ['title' => 'Ganho', 'value' => 700]);
        $d->update(['status' => 'won', 'closed_at' => now()]);

        $row = app(Digest::class)->generate($this->owner, 'daily');
        $this->assertSame(1, $row->data['won']['count']);
        $this->assertEquals(700, $row->data['won']['total_value']);
        $this->assertSame(1, $row->data['waiting']['count']);
        $this->assertArrayHasKey('month', $row->data);
        $this->assertSame(1, $this->owner->notifications()->count());
        $this->assertStringContainsString('1 won', $this->owner->notifications()->first()->data['message']);
        $this->assertCount(1, app(Digest::class)->history($this->owner->id));

        app(Digest::class)->generate($this->owner, 'weekly', false);
        $this->assertSame(1, $this->owner->notifications()->count(), 'notify=false stays quiet');
        $this->assertSame(7, DigestRow::where('period', 'weekly')->first()->data['days']);
    }

    public function test_scheduled_run_follows_the_frequency(): void
    {
        $other = User::create(['name' => 'B', 'email' => 'b@t.dev', 'username' => 'b', 'password' => 'x', 'role' => 'admin']);
        CopilotSetting::updateOrCreate(['user_id' => $this->owner->id], ['digest_frequency' => 'daily']);
        CopilotSetting::updateOrCreate(['user_id' => $other->id], ['digest_frequency' => 'weekly']);
        $svc = app(Digest::class);

        $this->assertSame(1, $svc->runAll(now()->next('Wednesday')));
        $this->assertSame(2, $svc->runAll(now()->next('Monday')));
        $this->assertSame(3, DigestRow::count());
        $this->artisan('copilot:insights')->assertSuccessful();
    }

    // ---- REST and MCP -----------------------------------------------------------------------------------------------------

    public function test_tools_roles_and_rest(): void
    {
        $names = collect(\App\Services\Api\ToolRegistry::definitions(true))->pluck('function.name')->all();
        $tools = ['analyze_sentiment', 'get_sentiment_report', 'get_competitor_report', 'get_digest', 'generate_digest', 'get_revenue_forecast', 'get_sales_goals', 'set_sales_goal', 'delete_sales_goal'];
        foreach ($tools as $t) {
            $this->assertContains($t, $names);
            $this->assertArrayHasKey($t, \App\Services\Api\ToolRegistry::handlers());
        }
        $this->assertSame('chat', TeamRoles::requiredForTool('analyze_sentiment'));
        foreach (['get_sentiment_report', 'get_competitor_report', 'get_digest', 'get_revenue_forecast', 'get_sales_goals'] as $t) {
            $this->assertSame('reports', TeamRoles::requiredForTool($t));
        }
        foreach (['generate_digest', 'set_sales_goal', 'delete_sales_goal'] as $t) {
            $this->assertSame('automations', TeamRoles::requiredForTool($t));
        }

        $this->agent();
        $chat = $this->chat();
        $this->msg($chat, 'Estou bravo');
        $this->msg($chat, 'Péssimo');
        $this->llm('{"score":-2,"summary":"Bravo"}');
        $this->tool('analyze_sentiment', ['chat_id' => $chat->id])->assertOk()->assertJsonPath('result.data.score', -2);
        $this->tool('get_sentiment_report')->assertOk()->assertJsonPath('result.data.negative.0.chat_id', $chat->id);
        $this->postJson('/api/v1/copilot/conversations/' . $chat->id . '/sentiment')->assertOk()->assertJsonPath('data.cached', true);
        $this->getJson('/api/v1/copilot/sentiment')->assertOk();

        CopilotSetting::updateOrCreate(['user_id' => $this->owner->id], ['competitors' => 'Acme']);
        $this->msg($chat, 'A Acme é melhor');
        $this->tool('get_competitor_report')->assertOk()->assertJsonPath('result.data.competitors.0.competitor', 'Acme');
        $this->getJson('/api/v1/copilot/competitors')->assertOk()->assertJsonPath('data.total_mentions', 1);

        $r = $this->tool('set_sales_goal', ['target' => 8000])->assertOk();
        $this->tool('set_sales_goal', ['target' => 0])->assertStatus(422);
        $this->tool('set_sales_goal', ['target' => 100, 'member_id' => 99999])->assertStatus(422);
        $this->tool('get_sales_goals')->assertOk()->assertJsonPath('result.data.0.target', 8000);
        $this->tool('get_revenue_forecast')->assertOk()->assertJsonPath('result.data.team.target', 8000);
        $this->getJson('/api/v1/copilot/forecast?month=' . now()->format('Y-m'))->assertOk();
        $this->getJson('/api/v1/copilot/goals')->assertOk();

        $this->tool('generate_digest', ['period' => 'weekly'])->assertOk()->assertJsonPath('result.data.period', 'weekly');
        $this->tool('get_digest')->assertOk()->assertJsonCount(1, 'result.data');
        $this->postJson('/api/v1/copilot/digest', ['generate' => true])->assertOk();
        $this->getJson('/api/v1/copilot/digest')->assertOk()->assertJsonCount(2, 'data');

        $id = TeamGoal::first()->id;
        $this->tool('delete_sales_goal', ['goal_id' => $id])->assertOk();
        $this->assertSame(0, TeamGoal::count());
    }

    public function test_settings_accept_the_new_fields_and_an_analyst_cannot_write(): void
    {
        Sanctum::actingAs($this->owner);
        $this->putJson('/api/v1/copilot/settings', ['sentiment_alerts' => true, 'competitors' => "Acme\nZenite", 'digest_frequency' => 'weekly'])->assertOk();
        $cfg = CopilotSetting::first();
        $this->assertTrue($cfg->sentiment_alerts);
        $this->assertSame('weekly', $cfg->digest_frequency);
        $this->putJson('/api/v1/copilot/settings', ['digest_frequency' => 'hourly'])->assertStatus(422);

        $w = \Illuminate\Http\Request::create('/api/v1/copilot/goals', 'POST');
        $r = \Illuminate\Http\Request::create('/api/v1/copilot/goals', 'GET');
        $this->assertSame('automations', TeamRoles::requiredFor($w));
        $this->assertSame('reports', TeamRoles::requiredFor($r));
    }
}
