<?php

namespace Tests\Feature;

use App\Models\AiProfile;
use App\Models\Chat;
use App\Models\ChatMessage;
use App\Models\Contact;
use App\Models\Instance;
use App\Models\KbArticle;
use App\Models\Task;
use App\Models\Ticket;
use App\Models\TicketComment;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

class CrmSuggestionsHelpCenterTest extends TestCase
{
    use CreatesTestSchema;

    private User $owner;
    private Chat $chat;
    private Contact $contact;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTestSchema();
        Redis::spy();
        Queue::fake();
        Cache::flush();
        $this->owner = User::create(['name' => 'Dono', 'email' => 'd@t.dev', 'username' => 'd', 'password' => 'x', 'role' => 'admin'])->fresh();
        $inst = Instance::create(['user_id' => $this->owner->id, 'name' => 'n', 'instance_name' => 'i', 'status' => 'connected']);
        $this->contact = Contact::create(['user_id' => $this->owner->id, 'name' => 'Ana', 'contact' => '5595999990000']);
        $this->chat = Chat::create(['user_id' => $this->owner->id, 'instance_id' => $inst->id, 'contact_id' => $this->contact->id, 'remote_jid' => '5595999990000@s.whatsapp.net']);
        ChatMessage::create(['chat_id' => $this->chat->id, 'instance_id' => $inst->id, 'user_id' => $this->owner->id, 'message_id' => 'm1', 'from_me' => false, 'type' => 'text', 'body' => 'Sou Ana Souza, meu email é ana@loja.com. Mandem o orçamento.']);
        AiProfile::create(['user_id' => $this->owner->id, 'name' => 'A', 'enabled' => true, 'provider' => 'groq', 'model' => 'm', 'temperature' => 0.5, 'max_tokens' => 400, 'api_key' => 'k']);
        Sanctum::actingAs($this->owner);
    }

    private function ai(array $json): void
    {
        Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => json_encode($json)]]], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1]])]);
    }

    public function test_suggestion_is_applied_only_on_request(): void
    {
        $this->ai(['contact_name' => 'Ana Souza', 'next_task' => ['title' => 'Enviar orçamento', 'due_in_days' => 1]]);

        $data = $this->postJson('/api/v1/crm-suggestions', ['chat_id' => $this->chat->id])->assertCreated()->json('data');
        $this->assertSame(['contact.name', 'contact.email', 'task'], array_column($data['items'], 'key'));
        $this->assertSame('Ana', $this->contact->fresh()->name);
        Http::assertSent(fn ($r) => !str_contains($r->body(), 'ana@loja.com'));

        $this->postJson("/api/v1/crm-suggestions/{$data['id']}/apply", ['fields' => ['contact.email', 'task']])->assertOk();
        $this->assertSame('ana@loja.com', $this->contact->fresh()->email);
        $this->assertSame('Ana', $this->contact->fresh()->name);
        $this->assertSame(1, Task::where('user_id', $this->owner->id)->count());
        $this->postJson("/api/v1/crm-suggestions/{$data['id']}/reject")->assertStatus(422);
    }

    public function test_another_account_cannot_read_or_apply(): void
    {
        $this->ai(['contact_name' => 'Ana Souza']);
        $id = $this->postJson('/api/v1/crm-suggestions', ['chat_id' => $this->chat->id])->json('data.id');
        Sanctum::actingAs(User::create(['name' => 'X', 'email' => 'x@t.dev', 'username' => 'x', 'password' => 'x', 'role' => 'admin'])->fresh());

        $this->postJson("/api/v1/crm-suggestions/$id/apply")->assertNotFound();
        $this->postJson('/api/v1/crm-suggestions', ['chat_id' => $this->chat->id])->assertNotFound();
    }

    public function test_help_center_shows_only_active_public_articles(): void
    {
        $make = fn (string $title, bool $active, bool $public) => KbArticle::create(['user_id' => $this->owner->id, 'title' => $title, 'body' => '<script>x</script>', 'active' => $active, 'public' => $public]);
        $shown = $make('Entrega', true, true);
        $make('Interno', true, false);
        $draft = $make('Rascunho', false, true);

        $this->get('/help/loja-ana')->assertNotFound();
        $this->putJson('/api/v1/help-center', ['enabled' => true, 'slug' => 'loja-ana', 'title' => 'Ajuda'])->assertOk()->assertJsonPath('data.public_articles', 1);
        $this->get('/help/loja-ana')->assertOk()->assertSee('Entrega')->assertDontSee('Interno')->assertDontSee('Rascunho');
        $this->get("/help/loja-ana/{$shown->id}")->assertOk()->assertDontSee('<script>x</script>', false);
        $this->get("/help/loja-ana/{$draft->id}")->assertNotFound();
        $this->assertSame(1, (int) $shown->fresh()->views);
    }

    public function test_ticket_becomes_a_private_draft_without_internal_notes(): void
    {
        $ticket = Ticket::create(['user_id' => $this->owner->id, 'number' => 1, 'subject' => 'Não imprime', 'status' => 'open', 'priority' => 'normal']);
        TicketComment::create(['ticket_id' => $ticket->id, 'body' => 'Reinicie a impressora', 'internal' => false]);
        TicketComment::create(['ticket_id' => $ticket->id, 'body' => 'SEGREDO', 'internal' => true]);
        $this->ai(['title' => 'Impressora não imprime', 'body' => 'Reinicie.', 'keywords' => 'impressora']);

        $this->postJson("/api/v1/salesops/tickets/{$ticket->id}/article")->assertStatus(422);
        $ticket->update(['status' => 'solved']);
        $res = $this->postJson('/api/v1/tools/call', ['name' => 'draft_article_from_ticket', 'arguments' => ['ticket_id' => $ticket->id]])->assertSuccessful();
        $this->assertTrue($res->json('success'));
        $article = KbArticle::where('ticket_id', $ticket->id)->firstOrFail();
        $this->assertFalse($article->active);
        $this->assertFalse($article->public);
        Http::assertSent(fn ($r) => !str_contains($r->body(), 'SEGREDO'));
    }
}
