<?php

namespace Tests\Feature;

use App\Models\AiProfile;
use App\Models\Chat;
use App\Models\ChatMessage;
use App\Models\ChatQa;
use App\Models\Contact;
use App\Models\CopilotSetting;
use App\Models\Instance;
use App\Models\MessageTranslation;
use App\Models\User;
use App\Services\AI\Llm\LlmException;
use App\Services\Copilot\ChatTranslator;
use App\Services\Copilot\ConversationQa;
use App\Services\Copilot\SendTime;
use App\Services\Team\TeamRoles;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

/** Chat translation, best send time and conversation quality (services, web button, REST and MCP tools). */
class CopilotInsightsTest extends TestCase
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

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function agent(): void
    {
        AiProfile::create(['user_id' => $this->owner->id, 'name' => 'A', 'enabled' => true, 'provider' => 'groq', 'model' => 'm', 'temperature' => 0.5, 'max_tokens' => 200, 'api_key' => 'k']);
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

    private function msg(Chat $chat, string $body, bool $fromMe = false, $at = null, ?string $source = null): ChatMessage
    {
        return ChatMessage::create(['chat_id' => $chat->id, 'instance_id' => $this->inst->id, 'user_id' => $this->owner->id, 'message_id' => uniqid(), 'from_me' => $fromMe, 'source' => $source,
            'type' => 'text', 'body' => $body, 'message_timestamp' => $at ?? now()]);
    }

    private function tool(string $name, array $args = [])
    {
        Sanctum::actingAs($this->owner);

        return $this->postJson('/api/v1/tools/call', ['name' => $name, 'arguments' => $args]);
    }

    // ---- translation ------------------------------------------------------------------------------------------------------

    public function test_message_is_translated_and_cached_per_language(): void
    {
        $this->agent();
        $this->llm('{"source":"en","translation":"Olá, quanto custa?"}');
        $m = $this->msg($this->chat(), 'Hello, how much is it?');
        $svc = app(ChatTranslator::class);

        $r = $svc->message($m, $this->owner, 'pt-BR');
        $this->assertSame(['text' => 'Olá, quanto custa?', 'source' => 'en', 'to' => 'pt-BR', 'cached' => false, 'same_language' => false], $r);
        $this->assertDatabaseHas('message_translations', ['message_id' => $m->id, 'lang' => 'pt-BR', 'source_lang' => 'en']);

        Http::fake(['*' => Http::response([], 500)]); // a second call must not reach the provider
        $again = $svc->message($m, $this->owner, 'pt-BR');
        $this->assertTrue($again['cached']);
        $this->assertSame('Olá, quanto custa?', $again['text']);
        Http::assertNothingSent();
    }

    public function test_translation_uses_the_team_language_and_flags_same_language(): void
    {
        $this->agent();
        CopilotSetting::updateOrCreate(['user_id' => $this->owner->id], ['agent_language' => 'es']);
        $this->llm('{"source":"es","translation":"Hola"}');
        $r = app(ChatTranslator::class)->message($this->msg($this->chat(), 'Hola'), $this->owner);
        $this->assertSame('es', $r['to']);
        $this->assertTrue($r['same_language']);
    }

    public function test_translation_refusals_and_tolerant_parser(): void
    {
        $svc = app(ChatTranslator::class);
        $m = $this->msg($this->chat(), 'Hi');
        try {
            $svc->message($m, $this->owner, 'pt');
            $this->fail('no agent');
        } catch (LlmException $e) {
            $this->assertStringContainsString('AI agent', $e->getMessage());
        }
        $this->agent();
        try {
            $svc->text('oi', 'português do Brasil!!', $this->owner);
            $this->fail('bad code');
        } catch (LlmException $e) {
            $this->assertStringContainsString('language code', $e->getMessage());
        }
        $empty = $this->msg($this->chat(), '');
        $this->expectException(LlmException::class);
        $svc->message($empty, $this->owner, 'en');
    }

    public function test_parser_accepts_plain_text_and_normalizes_codes(): void
    {
        $this->assertSame(['Bom dia', null], ChatTranslator::parse('Bom dia', 'Good morning'));
        $this->assertSame(['Bom dia', 'en'], ChatTranslator::parse("```json\n{\"source\":\"EN\",\"translation\":\" Bom dia \"}\n```", 'x'));
        $this->assertSame('pt-BR', ChatTranslator::normalize('pt_BR'));
        $this->assertNull(ChatTranslator::normalize('portuguese'));
        $this->assertNull(ChatTranslator::normalize(''));
    }

    public function test_chat_button_endpoint_settings_and_ownership(): void
    {
        $this->agent();
        $this->llm('{"source":"en","translation":"Oi"}');
        $m = $this->msg($this->chat(), 'Hi');
        $this->actingAs($this->owner)->postJson(route('chat.api.translate', $m->id), ['to' => 'pt'])->assertOk()->assertJsonPath('text', 'Oi')->assertJsonPath('to', 'pt');

        $other = User::create(['name' => 'O', 'email' => 'o@t.dev', 'username' => 'o', 'password' => 'x'])->fresh();
        $this->actingAs($other)->postJson(route('chat.api.translate', $m->id))->assertForbidden();

        $this->actingAs($this->owner)->put(route('copilot.update'), ['max_per_day' => 5, 'max_per_contact' => 1, 'min_silence_hours' => 24, 'quiet_start' => 20, 'quiet_end' => 8, 'max_discount_pct' => 0,
            'min_chance' => 0, 'smart_timing' => 1, 'agent_language' => 'pt_BR'])->assertSessionHasNoErrors();
        $s = CopilotSetting::for($this->owner->id);
        $this->assertTrue($s->smart_timing);
        $this->assertSame('pt-BR', $s->agent_language);
    }

    // ---- best send time ---------------------------------------------------------------------------------------------------

    private function writesAt(Chat $chat, int $hour, int $days): void
    {
        for ($i = 1; $i <= $days; $i++) {
            $this->msg($chat, 'oi ' . $i . '-' . $hour, false, now()->subDays($i)->setTime($hour, 15));
        }
    }

    public function test_contact_pattern_beats_account_pattern(): void
    {
        $chat = $this->chat();
        $this->writesAt($chat, 10, 4);
        $this->writesAt($chat, 19, 3);
        $other = $this->chat('Bia');
        $this->writesAt($other, 3, 6);

        $r = app(SendTime::class)->forContact($this->owner->id, $chat->contact_id);
        $this->assertSame('contact', $r['source']);
        $this->assertSame([10, 19], $r['hours']);
        $this->assertSame(7, $r['samples']);
        $this->assertSame(4, $r['histogram'][10]);
    }

    public function test_a_burst_in_the_same_hour_counts_once(): void
    {
        $chat = $this->chat();
        $at = now()->subDay()->setTime(9, 5);
        foreach ([0, 1, 2, 3] as $i) {
            $this->msg($chat, 'm' . $i, false, $at->copy()->addMinutes($i));
        }
        $this->assertSame(1, app(SendTime::class)->histogram($this->owner->id, $chat->contact_id)[9]);
    }

    public function test_falls_back_to_the_account_then_to_nothing(): void
    {
        $svc = app(SendTime::class);
        $a = $this->chat('A');
        $this->assertSame('none', $svc->forContact($this->owner->id, $a->contact_id)['source']);
        $this->assertTrue($svc->isGoodNow($this->owner->id, $a->contact_id), 'no pattern, no restriction');

        for ($i = 0; $i < 4; $i++) {
            $this->writesAt($this->chat('C' . $i), 15, 6); // 24 samples at 15h in the account
        }
        $r = $svc->forContact($this->owner->id, $a->contact_id);
        $this->assertSame('account', $r['source']);
        $this->assertSame([15], $r['hours']);
    }

    public function test_good_now_is_within_one_hour_of_a_busy_hour(): void
    {
        $chat = $this->chat();
        $this->writesAt($chat, 10, 5);
        $svc = app(SendTime::class);
        $day = now()->startOfDay();
        $this->assertTrue($svc->isGoodNow($this->owner->id, $chat->contact_id, $day->copy()->setTime(10, 30)));
        $this->assertTrue($svc->isGoodNow($this->owner->id, $chat->contact_id, $day->copy()->setTime(11, 0)));
        $this->assertFalse($svc->isGoodNow($this->owner->id, $chat->contact_id, $day->copy()->setTime(15, 0)));
        $this->assertFalse($svc->isGoodNow($this->owner->id, $chat->contact_id, $day->copy()->setTime(20, 0)));
    }

    public function test_hours_wrap_around_midnight(): void
    {
        $chat = $this->chat();
        $this->writesAt($chat, 23, 5);
        $this->assertTrue(app(SendTime::class)->isGoodNow($this->owner->id, $chat->contact_id, now()->startOfDay()->setTime(0, 10)));
    }

    // ---- conversation quality ---------------------------------------------------------------------------------------------

    private function talk(): Chat
    {
        $chat = $this->chat();
        $chat->update(['assigned_to' => $this->owner->id]);
        $this->msg($chat, 'Quero saber o preço', false, now()->subMinutes(10));
        $this->msg($chat, 'Custa R$ 50.', true, now()->subMinutes(9), 'human');
        $this->msg($chat, 'E o prazo?', false, now()->subMinutes(8));
        $this->msg($chat, 'Não sei.', true, now()->subMinutes(7), 'human');

        return $chat->fresh();
    }

    public function test_conversation_is_scored_cached_and_rescored_when_it_grows(): void
    {
        $this->agent();
        $this->llm('{"courtesy":4,"clarity":2,"resolution":3,"summary":"Respostas curtas","issues":["Não respondeu o prazo"]}');
        $chat = $this->talk();
        $svc = app(ConversationQa::class);

        $r = $svc->score($chat, $this->owner);
        $this->assertSame(3.0, $r['score']);
        $this->assertFalse($r['cached']);
        $this->assertSame(['Não respondeu o prazo'], $r['issues']);

        Http::fake(['*' => Http::response([], 500)]);
        $this->assertTrue($svc->score($chat, $this->owner)['cached']);
        Http::assertNothingSent();

        $this->msg($chat, 'Obrigado', false);
        $this->llm('{"courtesy":5,"clarity":5,"resolution":5,"summary":"ok","issues":[]}');
        $this->assertSame(5.0, $svc->score($chat, $this->owner)['score']);
        $this->assertSame(1, ChatQa::count());
    }

    public function test_qa_needs_enough_messages_and_an_agent(): void
    {
        $svc = app(ConversationQa::class);
        $short = $this->chat();
        $this->msg($short, 'oi');
        try {
            $svc->score($short, $this->owner);
            $this->fail('too short');
        } catch (LlmException $e) {
            $this->assertStringContainsString('at least', $e->getMessage());
        }
        try {
            $svc->score($this->talk(), $this->owner);
            $this->fail('no agent');
        } catch (LlmException $e) {
            $this->assertStringContainsString('AI agent', $e->getMessage());
        }
    }

    public function test_qa_parser_clamps_and_rejects_garbage(): void
    {
        $p = ConversationQa::parse('{"courtesy":9,"clarity":0,"resolution":"4","issues":["a",3,""],"summary":" ok "}');
        $this->assertSame([5, 1, 4], [$p['courtesy'], $p['clarity'], $p['resolution']]);
        $this->assertSame(3.3, $p['score']);
        $this->assertSame(['a'], $p['issues']);
        $this->assertNull(ConversationQa::parse('no json here'));
        $this->assertNull(ConversationQa::parse('{"courtesy":3}'));
    }

    public function test_quality_report_groups_by_attendant_and_never_spends_ai(): void
    {
        $this->agent();
        $this->llm('{"courtesy":2,"clarity":2,"resolution":2,"summary":"fraco","issues":["x"]}');
        $svc = app(ConversationQa::class);
        $svc->score($this->talk(), $this->owner);
        Http::fake(['*' => Http::response([], 500)]);
        $r = $svc->report($this->owner->id, 30);
        Http::assertNothingSent();
        $this->assertSame(1, $r['conversations']);
        $this->assertSame(2.0, $r['average']);
        $this->assertSame('Dono', $r['by_agent'][0]['name']);
        $this->assertSame(['x'], $r['worst'][0]['issues']);
    }

    // ---- REST and MCP -----------------------------------------------------------------------------------------------------

    public function test_tools_roles_and_rest(): void
    {
        $names = collect(\App\Services\Api\ToolRegistry::definitions(true))->pluck('function.name')->all();
        foreach (['translate_message', 'translate_text', 'get_best_send_time', 'score_conversation', 'get_quality_report'] as $t) {
            $this->assertContains($t, $names);
            $this->assertArrayHasKey($t, \App\Services\Api\ToolRegistry::handlers());
        }
        $this->assertSame('chat', TeamRoles::requiredForTool('translate_message'));
        $this->assertSame('chat', TeamRoles::requiredForTool('translate_text'));
        $this->assertSame('chat', TeamRoles::requiredForTool('score_conversation'));
        $this->assertSame('reports', TeamRoles::requiredForTool('get_quality_report'));
        $this->assertSame('reports', TeamRoles::requiredForTool('get_best_send_time'));

        $this->agent();
        $chat = $this->talk();
        $m = $this->msg($chat, 'Hello');
        $this->llm('{"source":"en","translation":"Olá"}');
        $this->tool('translate_message', ['chat_id' => $chat->id, 'message_id' => $m->id, 'to' => 'pt'])->assertOk()->assertJsonPath('result.data.text', 'Olá')->assertJsonPath('result.data.cached', false);
        $this->tool('translate_message', ['chat_id' => $chat->id, 'message_id' => $m->id, 'to' => 'pt'])->assertOk()->assertJsonPath('result.data.cached', true);
        $this->tool('translate_text', ['text' => 'Bom dia', 'to' => 'english!'])->assertStatus(422);
        $this->tool('translate_text', ['text' => 'Bom dia', 'to' => 'en'])->assertOk()->assertJsonPath('result.data.to', 'en');

        $this->llm('{"courtesy":3,"clarity":3,"resolution":3,"summary":"ok","issues":[]}');
        $this->assertEquals(3, $this->tool('score_conversation', ['chat_id' => $chat->id])->assertOk()->json('result.data.score'));
        $this->postJson('/api/v1/copilot/conversations/' . $chat->id . '/qa')->assertOk()->assertJsonPath('data.cached', true);
        $this->tool('get_quality_report')->assertOk()->assertJsonPath('result.data.conversations', 1);
        $this->getJson('/api/v1/copilot/qa?days=7')->assertOk();
        $this->tool('get_best_send_time')->assertOk()->assertJsonPath('result.data.source', 'none');
        $this->getJson('/api/v1/copilot/send-time?contact_id=' . $chat->contact_id)->assertOk()->assertJsonPath('data.good_now', true);
        $this->getJson('/api/v1/copilot/send-time?contact_id=999999')->assertNotFound();
        $this->assertSame(1, MessageTranslation::count());
    }
}
