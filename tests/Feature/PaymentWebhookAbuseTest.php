<?php

namespace Tests\Feature;

use App\Models\WebhookEvent;
use Illuminate\Support\Facades\Cache;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

class PaymentWebhookAbuseTest extends TestCase
{
    use CreatesTestSchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTestSchema();
        Cache::flush();
    }

    public function test_rejected_callbacks_do_not_grow_the_table_without_limit(): void
    {
        // an Asaas gateway with a secret configured, called with the wrong one
        \DB::table('payment_gateways')->insert(['provider' => 'asaas', 'enabled' => 1, 'webhook_secret' => encrypt('good'), 'created_at' => now(), 'updated_at' => now()]);

        for ($i = 0; $i < 20; $i++) {
            $this->postJson('/api/webhooks/asaas', ['event' => 'PAYMENT_RECEIVED', 'payment' => ['id' => 'pay_' . $i]], ['asaas-access-token' => 'bad'])->assertStatus(401);
        }

        $this->assertSame(1, WebhookEvent::where('provider', 'asaas')->where('status', 'rejected')->count());
        $this->assertSame(['ip' => '127.0.0.1'], WebhookEvent::first()->payload, 'the forged body is not stored');
    }

    public function test_callbacks_are_rate_limited_per_address(): void
    {
        config(['auth_limits.payment_webhooks_per_minute' => 3]);
        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/webhooks/mercadopago', [])->assertSuccessful();
        }
        $this->postJson('/api/webhooks/mercadopago', [])->assertStatus(429);
    }
}
