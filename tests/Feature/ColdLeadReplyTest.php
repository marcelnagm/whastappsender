<?php

namespace Tests\Feature;

use App\Models\AiProfile;
use App\Models\Chat;
use App\Models\ChatMessage;
use App\Models\Contact;
use App\Models\CopilotAction;
use App\Models\Instance;
use App\Models\User;
use App\Services\AI\Llm\LlmException;
use App\Services\Copilot\ColdLeadReply;
use App\Services\Team\TeamRoles;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

/** One click on a lead nobody answered: the AI drafts the reply and it waits for approval. */
class ColdLeadReplyTest extends TestCase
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
        Http::swap(new Factory());
        Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => $text]]], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1]])]);
    }

    /** a chat whose last message is the customer's, hours ago */
    private function cold(string $name, int $hours = 30, ?User $u = null): Chat
    {
        $u ??= $this->owner;
        $c = Contact::create(['user_id' => $u->id, 'name' => $name, 'contact' => '55959' . random_int(10000000, 99999999)]);
        $at = now()->subHours($hours);
        $chat = Chat::create(['user_id' => $u->id, 'instance_id' => $this->inst->id, 'contact_id' => $c->id, 'remote_jid' => $c->contact . '@s.whatsapp.net', 'name' => $name,
            'last_message_from_me' => false, 'last_message_at' => $at, 'last_message_preview' => 'Qual o preço?']);
        $m = ChatMessage::create(['chat_id' => $chat->id, 'instance_id' => $this->inst->id, 'user_id' => $u->id, 'message_id' => uniqid(), 'from_me' => false, 'type' => 'text', 'body' => 'Qual o preço?']);
        $m->forceFill(['created_at' => $at])->save();

        return $chat;
    }

    public function test_drafts_wait_as_pending_and_nothing_is_sent(): void
    {
        $this->agent();
        $this->llm('Olá! Já te passo o valor.');
        $a = $this->cold('Ana', 50);
        $b = $this->cold('Bia', 30);
        $this->cold('Recente', 2); // under 24 h: not a cold lead
        $r = app(ColdLeadReply::class)->draft($this->owner);
        $this->assertSame([2, 0, 0, 0], [$r['drafted'], $r['blocked'], $r['skipped'], $r['existing']]);
        $this->assertSame([$a->id, $b->id], array_column($r['drafts'], 'chat_id'), 'longest waiting first');
        $this->assertSame(2, CopilotAction::where('kind', 'cold_reply')->where('status', 'pending')->count());
        $this->assertSame(0, ChatMessage::where('from_me', true)->count(), 'nothing is sent');
        $this->assertSame('Olá! Já te passo o valor.', CopilotAction::first()->body);
    }

    public function test_a_second_click_does_not_pile_up_drafts(): void
    {
        $this->agent();
        $this->llm('Oi!');
        $this->cold('Ana');
        app(ColdLeadReply::class)->draft($this->owner);
        $r = app(ColdLeadReply::class)->draft($this->owner);
        $this->assertSame([0, 1], [$r['drafted'], $r['existing']]);
        $this->assertSame(1, CopilotAction::count());
    }

    public function test_one_chat_only_and_the_limit(): void
    {
        $this->agent();
        $this->llm('Oi!');
        $chats = [$this->cold('A', 60), $this->cold('B', 50), $this->cold('C', 40)];
        $r = app(ColdLeadReply::class)->draft($this->owner, $chats[1]->id);
        $this->assertSame([$chats[1]->id], array_column($r['drafts'], 'chat_id'));
        $this->assertSame(1, app(ColdLeadReply::class)->draft($this->owner, null, 1)['drafted'], 'limit 1 takes the longest waiting not already drafted... or the existing one');
        $this->assertCount(3, app(ColdLeadReply::class)->draft($this->owner, null, 99)['drafts'], 'the limit never goes past what is waiting');
    }

    public function test_a_draft_that_breaks_the_guard_rails_is_blocked(): void
    {
        $this->agent();
        $this->llm('Aproveite 50% de desconto hoje!');
        $this->cold('Ana');
        \App\Models\CopilotSetting::for($this->owner->id)->forceFill(['forbidden_words' => 'desconto'])->save();
        $r = app(ColdLeadReply::class)->draft($this->owner);
        $this->assertSame([0, 1], [$r['drafted'], $r['blocked']]);
        $this->assertSame('blocked', CopilotAction::first()->status);
        $this->assertNotNull(CopilotAction::first()->reason);
    }

    public function test_without_an_ai_agent_or_a_waiting_chat_it_explains(): void
    {
        $this->cold('Ana');
        $this->expectException(LlmException::class);
        app(ColdLeadReply::class)->draft($this->owner, null, 5);
    }

    public function test_a_chat_that_is_not_waiting_is_refused(): void
    {
        $this->agent();
        $c = $this->cold('Nova', 1);
        $this->expectException(LlmException::class);
        app(ColdLeadReply::class)->draft($this->owner, $c->id);
    }

    public function test_other_accounts_chats_are_never_drafted(): void
    {
        $this->agent();
        $this->llm('Oi');
        $o = User::create(['name' => 'O', 'email' => 'o@t.dev', 'username' => 'o', 'password' => 'x'])->fresh();
        $theirs = $this->cold('Deles', 40, $o);
        $this->assertSame(0, app(ColdLeadReply::class)->draft($this->owner)['drafted']);
        $this->expectException(LlmException::class);
        app(ColdLeadReply::class)->draft($this->owner, $theirs->id);
    }

    public function test_rest_mcp_page_and_permissions(): void
    {
        $this->agent();
        $this->llm('Oi!');
        $c = $this->cold('Ana');
        Sanctum::actingAs($this->owner);
        $this->postJson('/api/v1/copilot/cold-leads/draft', ['chat_id' => $c->id])->assertOk()->assertJsonPath('data.drafted', 1);
        $this->postJson('/api/v1/copilot/cold-leads/draft', ['limit' => 50])->assertStatus(422);
        $this->assertContains('draft_cold_lead_replies', array_column(array_column(\App\Services\Api\ToolRegistry::definitions(true), 'function'), 'name'));
        $this->assertSame('automations', TeamRoles::requiredForTool('draft_cold_lead_replies'));
        $this->actingAs($this->owner)->get('/')->assertOk()->assertSee('Draft replies with AI');
    }

    public function test_an_attendant_cannot_use_the_button(): void
    {
        $this->agent();
        $m = User::create(['name' => 'A', 'email' => 'a@t.dev', 'username' => 'a', 'password' => 'x'])->fresh();
        $m->forceFill(['parent_user_id' => $this->owner->id, 'team_role' => 'agent', 'active' => true])->save();
        $this->actingAs($m->fresh())->post('/cold-leads/draft')->assertForbidden();
    }

    public function test_the_page_button_creates_the_drafts_and_says_so(): void
    {
        $this->agent();
        $this->llm('Oi!');
        $this->cold('Ana');
        $this->actingAs($this->owner)->post('/cold-leads/draft')->assertRedirect(route('home.index'))->assertSessionHas('status');
        $this->assertSame(1, CopilotAction::where('status', 'pending')->count());
    }
}
