<?php

namespace Tests\Feature;

use App\Jobs\ProcessEvolutionWebhookJob;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** The endpoint Evolution calls must not accept forged events from the internet. */
class EvolutionWebhookSecurityTest extends TestCase
{
    private array $event = ['event' => 'messages.upsert', 'instance' => 'x', 'data' => []];

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    public function test_it_refuses_everything_until_a_secret_is_configured(): void
    {
        config(['evolution.webhook_secret' => null, 'evolution.allow_unsigned' => false]);
        $this->postJson('/api/webhook/whatsapp', $this->event)->assertStatus(503);
        Queue::assertNothingPushed();
    }

    public function test_wrong_or_missing_secret_is_unauthorized(): void
    {
        config(['evolution.webhook_secret' => 'segredo-longo-123']);
        $this->postJson('/api/webhook/whatsapp', $this->event)->assertUnauthorized();
        $this->postJson('/api/webhook/whatsapp?secret=errado', $this->event)->assertUnauthorized();
        $this->postJson('/api/webhook/whatsapp', $this->event, ['X-Webhook-Secret' => 'errado'])->assertUnauthorized();
        Queue::assertNothingPushed();
    }

    public function test_the_secret_is_accepted_in_the_url_the_header_or_in_the_header(): void
    {
        config(['evolution.webhook_secret' => 'segredo-longo-123']);
        $this->postJson('/api/webhook/whatsapp?secret=segredo-longo-123', $this->event)->assertOk()->assertJsonPath('status', 'queued');
        $this->postJson('/api/webhook/whatsapp', $this->event, ['X-Webhook-Secret' => 'segredo-longo-123'])->assertOk();
        Queue::assertPushed(ProcessEvolutionWebhookJob::class, 2);
    }

    public function test_the_secret_never_reaches_the_job_and_junk_is_ignored(): void
    {
        config(['evolution.webhook_secret' => 'segredo-longo-123']);
        $this->postJson('/api/webhook/whatsapp?secret=segredo-longo-123', $this->event + ['secret' => 'segredo-longo-123'])->assertOk();
        Queue::assertPushed(ProcessEvolutionWebhookJob::class, fn ($j) => !array_key_exists('secret', (fn () => $this->payload)->call($j)));
        $this->postJson('/api/webhook/whatsapp?secret=segredo-longo-123', ['foo' => 'bar'])->assertOk()->assertJsonPath('status', 'ignored');
        $this->postJson('/api/webhook/whatsapp?secret=segredo-longo-123', ['event' => ['a']])->assertJsonPath('status', 'ignored');
    }

    public function test_unsigned_mode_is_an_explicit_opt_in(): void
    {
        config(['evolution.webhook_secret' => null, 'evolution.allow_unsigned' => true]);
        $this->postJson('/api/webhook/whatsapp', $this->event)->assertOk()->assertJsonPath('status', 'queued');
    }
}
