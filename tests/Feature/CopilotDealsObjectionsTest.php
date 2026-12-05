<?php

namespace Tests\Feature;

use App\Models\AiProfile;
use App\Models\Chat;
use App\Models\ChatMessage;
use App\Models\Contact;
use App\Models\CopilotSetting;
use App\Models\Instance;
use App\Models\User;
use App\Services\AI\Llm\LlmException;
use App\Models\Objection;
use App\Services\Copilot\CloseForecast;
use App\Services\Copilot\ObjectionWatch;
use App\Services\Pipeline\SalesPipeline;
use App\Services\Team\TeamRoles;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

/** Objection tracking and the close-date forecast of open deals (services, REST and MCP tools). */
class CopilotDealsObjectionsTest extends TestCase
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

    // ---- objections -------------------------------------------------------------------------------------------------------

    public function test_objections_are_classified_in_three_languages_by_whole_phrase(): void
    {
        $this->assertSame(['price'], ObjectionWatch::classify('Achei muito CARO!'));
        $this->assertSame(['price', 'think'], ObjectionWatch::classify('It is too expensive, let me think'));
        $this->assertSame(['timing'], ObjectionWatch::classify('Ahora no, quizá el próximo mes'));
        $this->assertSame(['authority'], ObjectionWatch::classify('Preciso falar com meu sócio'));
        $this->assertSame(['trust'], ObjectionWatch::classify('Isso não é golpe?'));
        $this->assertSame(['budget'], ObjectionWatch::classify('Estou sem verba agora'));
        $this->assertSame(['no_interest'], ObjectionWatch::classify('No me interesa, gracias'));
        $this->assertSame([], ObjectionWatch::classify('Qual o preço do plano? Carolina quer saber'), 'a question or part of a word is not an objection');
    }

    public function test_objection_is_recorded_once_masked_and_only_when_turned_on(): void
    {
        $chat = $this->chat();
        $m = $this->msg($chat, 'Achei caro, me liga no 11 99999-1234');
        $svc = app(ObjectionWatch::class);
        $this->assertSame(0, Objection::count(), 'off by default');

        CopilotSetting::updateOrCreate(['user_id' => $this->owner->id], ['track_objections' => true]);
        $this->assertSame(1, $svc->onInbound($chat, $this->owner, $m));
        $this->assertSame(0, $svc->onInbound($chat, $this->owner, $m));
        $this->assertStringNotContainsString('99999-1234', Objection::first()->snippet);
        $this->assertSame(0, $svc->onInbound($chat, $this->owner, $this->msg($chat, 'Sei que está caro', true)), 'our own messages are ignored');
    }

    public function test_the_inbound_hook_records_and_the_report_joins_the_deals(): void
    {
        CopilotSetting::updateOrCreate(['user_id' => $this->owner->id], ['track_objections' => true]);
        $chat = $this->chat();
        $this->msg($chat, 'Está muito caro, vou pensar');
        $this->assertSame(2, Objection::count());

        $funnel = app(SalesPipeline::class);
        $lost = $funnel->open($funnel->defaultFor($this->owner), ['title' => 'X', 'value' => 100, 'chat_id' => $chat->id, 'contact_id' => $chat->contact_id]);
        $lost->update(['status' => 'lost', 'closed_at' => now()]);
        $r = app(ObjectionWatch::class)->report($this->owner->id);

        $this->assertSame(2, $r['total']);
        $this->assertContains('price', array_column($r['objections'], 'category'));
        $price = collect($r['objections'])->firstWhere('category', 'price');
        $this->assertSame(1, $price['deals_lost']);
        $this->assertSame(0, $price['deals_won']);
        $this->assertNotSame('', $price['label']);
    }

    public function test_reply_is_drafted_for_the_latest_objection_and_never_sent(): void
    {
        $chat = $this->chat();
        try {
            app(ObjectionWatch::class)->suggestReply($chat, $this->owner);
            $this->fail('no objection yet');
        } catch (LlmException $e) {
            $this->assertStringContainsString('No objection', $e->getMessage());
        }
        CopilotSetting::updateOrCreate(['user_id' => $this->owner->id], ['track_objections' => true]);
        $this->msg($chat, 'Achei caro');
        try {
            app(ObjectionWatch::class)->suggestReply($chat, $this->owner);
            $this->fail('no agent');
        } catch (LlmException $e) {
            $this->assertStringContainsString('AI agent', $e->getMessage());
        }
        $this->agent();
        $this->llm('Entendo! Posso mostrar o que está incluso para você comparar?');
        $r = app(ObjectionWatch::class)->suggestReply($chat, $this->owner);
        $this->assertSame('price', $r['category']);
        $this->assertStringContainsString('Posso mostrar', $r['draft']);
        $this->assertSame(1, ChatMessage::where('chat_id', $chat->id)->count(), 'nothing was sent');
    }

    // ---- close forecast ---------------------------------------------------------------------------------------------------

    private function won(int $days): void
    {
        $f = app(SalesPipeline::class);
        $d = $f->open($f->defaultFor($this->owner), ['title' => 'W', 'value' => 100]);
        $d->forceFill(['status' => 'won', 'created_at' => now()->subDays($days + 5), 'closed_at' => now()->subDays(5)])->save();
    }

    public function test_date_comes_from_the_deal_or_the_history_or_nothing(): void
    {
        $f = app(SalesPipeline::class);
        $pipe = $f->defaultFor($this->owner);
        $none = $f->open($pipe, ['title' => 'Sem histórico', 'value' => 10]);
        $r = app(CloseForecast::class)->forecast($this->owner->id);
        $this->assertSame('none', $r[0]['basis']);
        $this->assertNull($r[0]['estimated_close']);
        $this->assertNull($r[0]['cycle_days']);

        foreach ([10, 20, 30] as $d) {
            $this->won($d);
        }
        Cache::flush();
        $this->assertSame(20, app(CloseForecast::class)->typicalCycleDays($this->owner->id));

        $fresh = $f->open($pipe, ['title' => 'Novo', 'value' => 50]);
        $typed = $f->open($pipe, ['title' => 'Com data', 'value' => 70, 'expected_close_date' => now()->addDays(3)->toDateString()]);
        $old = $f->open($pipe, ['title' => 'Antigo', 'value' => 60]);
        $old->forceFill(['created_at' => now()->subDays(90)])->save();
        $by = collect(app(CloseForecast::class)->forecast($this->owner->id))->keyBy('title');

        $this->assertSame('history', $by['Novo']['basis']);
        $this->assertSame(now()->addDays(20)->toDateString(), $by['Novo']['estimated_close']);
        $this->assertSame('expected_date', $by['Com data']['basis']);
        $this->assertSame(now()->addDays(3)->toDateString(), $by['Com data']['estimated_close']);
        $this->assertSame(now()->addDays(5)->toDateString(), $by['Antigo']['estimated_close'], 'older than a typical cycle: close to today');
        $this->assertSame(90, $by['Antigo']['days_open']);
        $this->assertFalse($by['Com data']['overdue']);
        $this->assertSame('Com data', array_values(app(CloseForecast::class)->forecast($this->owner->id))[0]['title'], 'soonest first');
    }

    public function test_an_overdue_expected_date_is_flagged_and_one_deal_can_be_asked(): void
    {
        $f = app(SalesPipeline::class);
        $d = $f->open($f->defaultFor($this->owner), ['title' => 'Atrasado', 'value' => 10, 'expected_close_date' => now()->subDays(4)->toDateString()]);
        $f->open($f->defaultFor($this->owner), ['title' => 'Outro', 'value' => 20]);
        $r = app(CloseForecast::class)->forecast($this->owner->id, 50, $d->id);

        $this->assertCount(1, $r);
        $this->assertTrue($r[0]['overdue']);
        $this->assertArrayHasKey('chance', $r[0]);
    }

    // ---- REST and MCP -----------------------------------------------------------------------------------------------------

    public function test_tools_roles_and_rest(): void
    {
        $names = collect(\App\Services\Api\ToolRegistry::definitions(true))->pluck('function.name')->all();
        foreach (['get_objection_report', 'suggest_objection_reply', 'get_deal_close_forecast'] as $t) {
            $this->assertContains($t, $names);
            $this->assertArrayHasKey($t, \App\Services\Api\ToolRegistry::handlers());
        }
        $this->assertSame('chat', TeamRoles::requiredForTool('suggest_objection_reply'));
        $this->assertSame('reports', TeamRoles::requiredForTool('get_objection_report'));
        $this->assertSame('reports', TeamRoles::requiredForTool('get_deal_close_forecast'));

        Sanctum::actingAs($this->owner);
        $this->putJson('/api/v1/copilot/settings', ['track_objections' => true])->assertOk();
        $this->assertTrue(CopilotSetting::first()->track_objections);

        $this->agent();
        $chat = $this->chat();
        $this->msg($chat, 'Está caro');
        $this->tool('get_objection_report')->assertOk()->assertJsonPath('result.data.objections.0.category', 'price');
        $this->getJson('/api/v1/copilot/objections')->assertOk()->assertJsonPath('data.total', 1);
        $this->llm('Claro, posso ver uma condição?');
        $this->tool('suggest_objection_reply', ['chat_id' => $chat->id])->assertOk()->assertJsonPath('result.data.category', 'price');
        $this->postJson('/api/v1/copilot/conversations/' . $chat->id . '/objection-reply')->assertOk();

        $f = app(SalesPipeline::class);
        $d = $f->open($f->defaultFor($this->owner), ['title' => 'Plano', 'value' => 300, 'expected_close_date' => now()->addWeek()->toDateString()]);
        $this->tool('get_deal_close_forecast')->assertOk()->assertJsonPath('result.data.0.title', 'Plano');
        $this->tool('get_deal_close_forecast', ['deal_id' => $d->id])->assertOk()->assertJsonPath('result.data.basis', 'expected_date');
        $this->getJson('/api/v1/copilot/deals/forecast?deal_id=' . $d->id)->assertOk()->assertJsonPath('data.deal_id', $d->id);
        $this->getJson('/api/v1/copilot/deals/forecast?deal_id=999999')->assertNotFound();
    }
}
