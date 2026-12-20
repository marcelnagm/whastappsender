<?php

namespace Tests\Feature;

use App\Jobs\SendChatMessageJob;
use App\Models\Chat;
use App\Models\ChatMessage;
use App\Models\Contact;
use App\Models\PortalLink;
use App\Models\Ticket;
use App\Models\TicketComment;
use App\Models\User;
use App\Services\SalesOps\Tickets;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

/** Customer portal: magic links, the customer's own data only, tickets, REST/MCP and the Sales operations tab. */
class PortalTest extends TestCase
{
    use CreatesTestSchema;

    private User $owner;
    private Contact $ana;
    private Contact $bob;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTestSchema();
        Redis::spy();
        Queue::fake();
        Cache::flush();
        $this->owner = User::create(['name' => 'Loja', 'email' => 'd@t.dev', 'username' => 'd', 'password' => 'x', 'role' => 'admin'])->fresh();
        $this->ana = Contact::create(['user_id' => $this->owner->id, 'name' => 'Ana', 'contact' => '5595999990001']);
        $this->bob = Contact::create(['user_id' => $this->owner->id, 'name' => 'Bob', 'contact' => '5595999990002']);
        Sanctum::actingAs($this->owner);
    }

    private function link(Contact $c): string
    {
        $this->putJson('/api/v1/portal', ['enabled' => true, 'title' => 'Área Loja'])->assertOk();
        $url = $this->postJson('/api/v1/portal/links', ['contact_id' => $c->id])->assertCreated()->json('data.url');
        auth()->forgetGuards();

        return $url;
    }

    public function test_link_is_hashed_expires_and_can_be_revoked(): void
    {
        $this->postJson('/api/v1/portal/links', ['contact_id' => $this->ana->id])->assertStatus(422); // portal off
        $url = $this->link($this->ana);
        $token = basename($url);
        $this->assertSame(1, PortalLink::count());
        $this->assertNotSame($token, PortalLink::first()->token_hash);
        $this->get($url)->assertOk()->assertSee('Área Loja')->assertSee('Ana');
        $this->get('/portal/' . str_repeat('a', 48))->assertNotFound();
        $this->get('/portal/curto')->assertNotFound();

        $this->travel(31)->days();
        $this->get($url)->assertNotFound();
        $this->travelBack();

        Sanctum::actingAs($this->owner);
        $this->postJson('/api/v1/portal/revoke', ['contact_id' => $this->ana->id])->assertOk()->assertJsonPath('data.revoked', 1);
        auth()->forgetGuards();
        $this->get($url)->assertNotFound();
    }

    public function test_customer_sees_only_own_data_and_no_internal_notes(): void
    {
        $svc = app(Tickets::class);
        $mine = $svc->create($this->owner->id, $this->owner, ['subject' => 'Problema da Ana', 'contact_id' => $this->ana->id]);
        $svc->create($this->owner->id, $this->owner, ['subject' => 'Segredo do Bob', 'contact_id' => $this->bob->id]);
        $svc->comment($mine, $this->owner, 'Resposta pública', false);
        $svc->comment($mine, $this->owner, 'NOTA INTERNA', true);
        $url = $this->link($this->ana);
        $this->get($url)->assertOk()->assertSee('Problema da Ana')->assertSee('Resposta pública')->assertDontSee('Segredo do Bob')->assertDontSee('NOTA INTERNA');
    }

    public function test_customer_opens_and_answers_tickets_and_reopens_solved(): void
    {
        $url = $this->link($this->ana);
        $this->post($url . '/ticket', ['subject' => 'Preciso de ajuda', 'description' => 'Detalhes'])->assertRedirect();
        $t = Ticket::first();
        $this->assertSame($this->ana->id, $t->contact_id);
        $this->assertSame('portal', $t->category);

        app(Tickets::class)->update($t, ['status' => 'solved']);
        $this->post($url . '/ticket/' . $t->id . '/reply', ['body' => 'Ainda não resolveu'])->assertRedirect();
        $this->assertSame('open', $t->fresh()->status);
        $this->assertNull(TicketComment::first()->user_id, 'written by the customer');

        $bobT = app(Tickets::class)->create($this->owner->id, $this->owner, ['subject' => 'x', 'contact_id' => $this->bob->id]);
        $this->post($url . '/ticket/' . $bobT->id . '/reply', ['body' => 'invasão'])->assertNotFound();
        $this->assertSame(0, TicketComment::where('ticket_id', $bobT->id)->count());
    }

    public function test_tickets_can_be_turned_off_and_are_rate_limited_per_customer(): void
    {
        $url = $this->link($this->ana);
        for ($i = 0; $i < 5; $i++) {
            $this->post($url . '/ticket', ['subject' => 'Chamado ' . $i])->assertRedirect();
        }
        $this->post($url . '/ticket', ['subject' => 'Chamado 6'])->assertStatus(429);
        Sanctum::actingAs($this->owner);
        $this->putJson('/api/v1/portal', ['allow_tickets' => false])->assertOk();
        auth()->forgetGuards();
        $this->post($url . '/ticket', ['subject' => 'Outro'])->assertForbidden();
    }

    public function test_send_goes_through_the_conversation_and_mcp(): void
    {
        $this->putJson('/api/v1/portal', ['enabled' => true])->assertOk();
        $r = $this->postJson('/api/v1/portal/links', ['contact_id' => $this->bob->id, 'send' => true])->assertCreated();
        $this->assertSame('The customer has no conversation to send it to.', $r->json('data.sent'));

        $inst = \App\Models\Instance::create(['user_id' => $this->owner->id, 'name' => 'n', 'instance_name' => 'i', 'status' => 'connected']);
        $chat = Chat::create(['user_id' => $this->owner->id, 'instance_id' => $inst->id, 'contact_id' => $this->ana->id, 'remote_jid' => '5595999990001@s.whatsapp.net', 'name' => 'Ana']);
        ChatMessage::create(['chat_id' => $chat->id, 'instance_id' => $inst->id, 'user_id' => $this->owner->id, 'message_id' => 'm1', 'from_me' => false, 'type' => 'text', 'body' => 'oi', 'message_timestamp' => now()]);
        $chat->forceFill(['last_message_at' => now(), 'last_message_from_me' => false])->save();
        $r = $this->postJson('/api/v1/tools/call', ['name' => 'create_portal_link', 'arguments' => ['contact_id' => $this->ana->id, 'send' => true]])->assertSuccessful();
        $this->assertTrue($r->json('result.data.sent'));
        Queue::assertPushed(SendChatMessageJob::class);
        $this->assertStringContainsString('/portal/', ChatMessage::where('source', 'portal')->value('body'));
    }

    public function test_sales_ops_tab_and_permissions(): void
    {
        $this->get('/sales-ops/portal')->assertOk()->assertSee('Customer portal');
        $this->post('/sales-ops/do/portal.update', ['enabled' => 1, 'title' => 'X', 'link_days' => 10])->assertRedirect();
        $this->assertTrue(\App\Models\PortalSetting::first()->enabled);
        $this->post('/sales-ops/do/portal.link', ['contact_id' => $this->ana->id])->assertSessionHas('success');
        $names = collect(\App\Services\Api\ToolRegistry::definitions(true))->pluck('function.name');
        foreach (['get_portal_settings', 'update_portal_settings', 'create_portal_link', 'revoke_portal_links'] as $t) {
            $this->assertTrue($names->contains($t));
            $this->assertNotNull(\App\Services\Team\TeamRoles::requiredForTool($t));
        }
    }
}
