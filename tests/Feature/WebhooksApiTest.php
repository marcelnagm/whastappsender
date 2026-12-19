<?php

namespace Tests\Feature;

use App\Jobs\DeliverWebhookJob;
use App\Models\OutboundWebhook;
use App\Models\Ticket;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Services\Webhooks\OutboundWebhooks;
use Illuminate\Support\Facades\Bus;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

class WebhooksApiTest extends TestCase
{
    use CreatesTestSchema;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTestSchema();
        $this->owner = User::create(['name' => 'Acme', 'email' => 'o@t.dev', 'username' => 'o', 'password' => 'x'])->fresh();
        $this->owner->forceFill(['role' => 'admin'])->save();
        Sanctum::actingAs($this->owner);
    }

    public function test_crud_secret_only_on_create_and_catalog_has_samples(): void
    {
        $r = $this->postJson('/api/v1/webhooks', ['name' => 'Zap', 'url' => 'https://93.184.216.34/hook', 'events' => ['ticket.created', 'contract.signed']])->assertStatus(201);
        $id = $r->json('data.id');
        $this->assertNotEmpty($r->json('data.secret'));
        $this->assertArrayNotHasKey('secret', $this->getJson("/api/v1/webhooks/{$id}")->json('data'));
        $this->assertNotEmpty($this->getJson("/api/v1/webhooks/{$id}?reveal=1")->json('data.secret'));
        $this->assertArrayNotHasKey('secret', $this->getJson('/api/v1/webhooks')->json('data.webhooks.0'));

        $ev = $this->getJson('/api/v1/webhooks/events')->assertOk()->json('data.events');
        $this->assertCount(count(OutboundWebhooks::EVENTS), $ev);
        $this->assertNotEmpty(collect($ev)->firstWhere('event', 'commission.created')['sample']['data']['commission']);

        $this->postJson('/api/v1/webhooks', ['name' => 'Bad', 'url' => 'http://127.0.0.1/x', 'events' => ['ticket.created']])->assertStatus(422);
        $this->postJson('/api/v1/webhooks', ['name' => 'Bad', 'url' => 'https://93.184.216.34/x', 'events' => ['nope']])->assertStatus(422);
        $this->putJson("/api/v1/webhooks/{$id}", ['active' => false])->assertOk();
        $this->deleteJson("/api/v1/webhooks/{$id}")->assertOk();
        $this->assertSame(0, OutboundWebhook::count());
    }

    public function test_new_events_are_emitted_and_redelivery_works(): void
    {
        Bus::fake();
        $h = OutboundWebhook::create(['user_id' => $this->owner->id, 'name' => 'x', 'url' => 'https://93.184.216.34/h', 'secret' => 's', 'events' => ['ticket.created', 'ticket.solved'], 'active' => true]);
        $this->postJson('/api/v1/salesops/tickets', ['subject' => 'Broken', 'priority' => 'high'])->assertSuccessful();
        $t = Ticket::first();
        $this->putJson("/api/v1/salesops/tickets/{$t->id}", ['status' => 'solved'])->assertSuccessful();

        $d = WebhookDelivery::where('webhook_id', $h->id)->orderBy('id')->get();
        $this->assertSame(['ticket.created', 'ticket.solved'], $d->pluck('event')->all());
        $body = json_decode($d[0]->payload, true);
        $this->assertSame('Broken', $body['data']['ticket']['subject']);
        Bus::assertDispatched(DeliverWebhookJob::class, 2);

        $d[0]->update(['ok' => false, 'attempts' => 4, 'error' => 'HTTP 500']);
        $this->postJson("/api/v1/webhooks/deliveries/{$d[0]->id}/redeliver")->assertOk();
        $this->assertSame(0, $d[0]->fresh()->attempts);
        Bus::assertDispatched(DeliverWebhookJob::class, 3);
        $this->getJson("/api/v1/webhooks/{$h->id}/deliveries")->assertOk()->assertJsonCount(2, 'data.deliveries');
    }

    public function test_mcp_tools_registered(): void
    {
        $names = collect(\App\Services\Api\ToolRegistry::definitions(true))->pluck('function.name');
        foreach (['list_webhooks', 'list_webhook_events', 'create_webhook', 'update_webhook', 'delete_webhook', 'test_webhook', 'list_webhook_deliveries', 'redeliver_webhook'] as $t) {
            $this->assertTrue($names->contains($t), $t);
        }
    }
}
