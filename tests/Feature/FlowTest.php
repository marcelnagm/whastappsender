<?php

namespace Tests\Feature;

use App\Jobs\SendChatMessageJob;
use App\Models\BotFlow;
use App\Models\BotFlowSession;
use App\Models\Chat;
use App\Models\ChatMessage;
use App\Models\ChatTag;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Instance;
use App\Models\User;
use App\Services\Flows\FlowEngine;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

/** Native chatbot flows: engine, validation, REST/MCP and the editor page. */
class FlowTest extends TestCase
{
    use CreatesTestSchema;

    private User $owner;
    private Chat $chat;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTestSchema();
        Redis::spy();
        Queue::fake();
        Cache::flush();
        $this->owner = User::create(['name' => 'Dono', 'email' => 'd@t.dev', 'username' => 'd', 'password' => 'x', 'role' => 'admin'])->fresh();
        $inst = Instance::create(['user_id' => $this->owner->id, 'name' => 'n', 'instance_name' => 'i', 'status' => 'connected']);
        $c = Contact::create(['user_id' => $this->owner->id, 'name' => 'Ana', 'contact' => '5595999990000']);
        $this->chat = Chat::create(['user_id' => $this->owner->id, 'instance_id' => $inst->id, 'contact_id' => $c->id, 'remote_jid' => '5595999990000@s.whatsapp.net', 'name' => 'Ana']);
        Sanctum::actingAs($this->owner);
    }

    private function nodes(): array
    {
        return [
            'hi' => ['type' => 'message', 'text' => 'Olá {{name}}!', 'next' => 'q'],
            'q' => ['type' => 'question', 'text' => 'O que precisa?', 'var' => 'topic', 'options' => ['Vendas', 'Suporte'], 'next' => 'c'],
            'c' => ['type' => 'condition', 'var' => 'topic', 'op' => 'equals', 'value' => 'suporte', 'yes' => 'h', 'no' => 't'],
            't' => ['type' => 'tag', 'tag' => 'Vendas', 'next' => 'd'],
            'd' => ['type' => 'deal', 'title' => 'Lead do bot', 'next' => 'e'],
            'e' => ['type' => 'message', 'text' => 'Registrado: {{topic}}.', 'next' => 'x'],
            'x' => ['type' => 'end'],
            'h' => ['type' => 'handoff', 'text' => 'Chamando uma pessoa.', 'note' => 'Suporte'],
        ];
    }

    private function make(array $extra = []): BotFlow
    {
        return BotFlow::create($extra + ['user_id' => $this->owner->id, 'name' => 'Triagem', 'active' => true, 'trigger' => 'keyword', 'keywords' => 'oi, ajuda', 'start' => 'hi', 'nodes' => $this->nodes()]);
    }

    private function in(string $body): void
    {
        $m = ChatMessage::create(['chat_id' => $this->chat->id, 'instance_id' => $this->chat->instance_id, 'user_id' => $this->owner->id, 'message_id' => uniqid(), 'from_me' => false,
            'type' => 'text', 'body' => $body, 'message_timestamp' => now()]);
        $this->chat->forceFill(['last_message_from_me' => false, 'last_message_at' => now()])->save();
    }

    private function sent(): array
    {
        return ChatMessage::where('chat_id', $this->chat->id)->where('from_me', true)->where('source', 'flow')->orderBy('id')->pluck('body')->all();
    }

    public function test_sales_path_asks_tags_opens_deal_and_ends(): void
    {
        $this->make();
        ChatTag::create(['user_id' => $this->owner->id, 'name' => 'Vendas']);
        $this->in('Oi, tudo bem?');
        $this->assertSame(["Olá Ana!", "O que precisa?\n1) Vendas\n2) Suporte"], $this->sent());
        $this->assertSame('q', BotFlowSession::first()->node);
        $this->assertTrue(FlowEngine::isActive($this->chat->id));

        $this->in('1');
        $this->assertSame('Registrado: Vendas.', last($this->sent()));
        $this->assertSame('done', BotFlowSession::first()->status);
        $this->assertSame('Lead do bot', Deal::first()->title);
        $this->assertSame(1, $this->chat->tags()->count());
        Queue::assertPushed(SendChatMessageJob::class);
    }

    public function test_support_path_hands_over_and_invalid_option_retries_once(): void
    {
        $this->make();
        $this->in('ajuda');
        $this->in('banana');
        $this->assertStringContainsString('Please choose', last($this->sent()));
        $this->in('Suporte');
        $this->assertSame('handoff', BotFlowSession::first()->status);
        $this->assertNotNull($this->chat->fresh()->needs_human_at);
        $this->assertSame(0, Deal::count());
    }

    public function test_second_invalid_answer_hands_over(): void
    {
        $this->make();
        $this->in('oi');
        $this->in('x');
        $this->in('y');
        $this->assertSame('handoff', BotFlowSession::first()->status);
    }

    public function test_no_start_when_off_unmatched_or_a_person_is_on_it(): void
    {
        $f = $this->make(['active' => false]);
        $this->in('oi');
        $this->assertSame(0, BotFlowSession::count());
        $f->update(['active' => true]);
        $this->in('bom dia');
        $this->assertSame(0, BotFlowSession::count());
        $this->chat->forceFill(['assigned_to' => $this->owner->id])->save();
        $this->in('oi');
        $this->assertSame(0, BotFlowSession::count());
    }

    public function test_validation_and_rest_crud_and_mcp(): void
    {
        $bad = $this->nodes();
        $bad['hi']['next'] = 'nao_existe';
        unset($bad['q']['var']);
        $this->assertCount(2, FlowEngine::validate($bad, 'hi'));
        $this->assertNotEmpty(FlowEngine::validate([], null));

        $this->postJson('/api/v1/flows', ['name' => 'F', 'nodes' => $bad, 'start' => 'hi', 'active' => true, 'keywords' => 'x'])->assertStatus(422);
        $r = $this->postJson('/api/v1/flows', ['name' => 'F', 'nodes' => $this->nodes(), 'start' => 'hi', 'active' => true, 'keywords' => 'x'])->assertCreated();
        $id = $r->json('data.flow.id');
        $this->postJson('/api/v1/flows', ['name' => 'G', 'nodes' => $this->nodes(), 'start' => 'hi', 'active' => true])->assertStatus(422); // keyword needed
        $this->putJson("/api/v1/flows/$id", ['active' => false])->assertOk();
        $this->getJson('/api/v1/flows')->assertJsonPath('data.flows.0.name', 'F');
        $this->postJson("/api/v1/flows/$id/run/{$this->chat->id}")->assertCreated()->assertJsonPath('data.waiting_at', 'q');
        $this->postJson('/api/v1/tools/call', ['name' => 'list_flows', 'arguments' => []])->assertOk();
        $this->deleteJson("/api/v1/flows/$id")->assertOk();
        $this->assertSame(0, BotFlowSession::count());
        $this->assertSame('automations', \App\Services\Team\TeamRoles::requiredForTool('create_flow'));
    }

    public function test_editor_pages_and_save(): void
    {
        $this->get('/flows')->assertOk()->assertSee('Chatbot flows');
        $this->get('/flows/new')->assertOk()->assertSee('fBlocks', false);
        $this->postJson('/flows', ['name' => 'Via editor', 'trigger' => 'manual', 'start' => 'a', 'nodes' => ['a' => ['type' => 'message', 'text' => 'Oi', 'junk' => 'x']]])->assertOk();
        $f = BotFlow::first();
        $this->assertArrayNotHasKey('junk', $f->nodes['a']);
        $this->get('/flows/' . $f->id)->assertOk()->assertSee('Via editor');
        $this->putJson('/flows/' . $f->id, ['active' => true])->assertOk();
    }

    public function test_ai_agent_waits_while_a_flow_runs(): void
    {
        $this->make();
        $this->in('oi');
        $this->assertTrue(FlowEngine::isActiveFor($this->owner->id, $this->chat->contact_id, $this->chat->instance_id));
        $this->in('1');
        $this->assertFalse(FlowEngine::isActiveFor($this->owner->id, $this->chat->contact_id, $this->chat->instance_id));
    }
}
