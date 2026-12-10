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

    public function test_rejected_mercadopago_callbacks_are_capped_too_and_do_not_keep_the_forged_body(): void
    {
        \DB::table('payment_gateways')->insert(['provider' => 'mercadopago', 'enabled' => 1, 'webhook_secret' => encrypt('good'), 'created_at' => now(), 'updated_at' => now()]);

        for ($i = 0; $i < 15; $i++) {
            $this->postJson('/api/webhooks/mercadopago', ['type' => 'payment', 'data' => ['id' => (string) $i, 'evil' => 'x'], ], ['x-signature' => 'ts=1,v1=bad', 'x-request-id' => 'r'])->assertStatus(401);
        }

        $rows = WebhookEvent::where('provider', 'mercadopago')->where('status', 'rejected')->get();
        $this->assertCount(1, $rows);
        $this->assertSame(['ip' => '127.0.0.1'], $rows->first()->payload);
    }

    public function test_mercadopago_callbacks_are_rate_limited_per_address(): void
    {
        config(['auth_limits.payment_webhooks_per_minute' => 3]);
        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/webhooks/mercadopago', [])->assertSuccessful();
        }
        $this->postJson('/api/webhooks/mercadopago', [])->assertStatus(429);
    }

    public function test_the_other_gateways_callbacks_are_rate_limited_too(): void
    {
        config(['auth_limits.payment_webhooks_per_minute' => 3]);
        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/webhooks/asaas', [])->assertOk(); // not configured: ignored, but it counts
        }
        $this->postJson('/api/webhooks/asaas', [])->assertStatus(429);
    }

    public function test_two_deliveries_of_the_same_renewal_cannot_run_together(): void
    {
        config(['billing.renewal_lock_wait' => 1]);
        $gateway = \Mockery::mock(\App\Services\Payments\AsaasGateway::class);
        $config = \Mockery::mock(\App\Models\PaymentGateway::class)->makePartial();
        $config->shouldReceive('isConfigured')->andReturn(true);
        $gateway->shouldReceive('config')->andReturn($config);
        $gateway->shouldReceive('reconcile')->andReturn([['event' => 'renewal', 'status' => 'paid', 'gateway_id' => 'R-1', 'subscription_id' => 'S-1', 'amount' => 10]]);
        $manager = \Mockery::mock(\App\Services\Payments\GatewayManager::class);
        $manager->shouldReceive('driver')->andReturn($gateway);
        $handler = new \App\Services\Payments\GatewayWebhookHandler($manager, app(\App\Services\Payments\PaymentService::class), app(\App\Services\Billing\SubscriptionService::class));

        $other = Cache::lock('gateway-renewal:asaas:R-1', 30); // another worker is applying this same charge
        $this->assertTrue($other->get());

        $this->expectException(\Illuminate\Contracts\Cache\LockTimeoutException::class);
        try {
            $handler->handle('asaas', 'payment', 'R-1');
        } finally {
            $other->release();
        }
    }
}
