<?php

namespace Tests\Feature;

use App\Models\PushSubscription;
use App\Models\User;
use App\Services\Push\WebPush;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

class PwaPushTest extends TestCase
{
    use CreatesTestSchema;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTestSchema();
        $this->owner = User::create(['name' => 'Acme', 'email' => 'o@t.dev', 'username' => 'o', 'password' => 'x'])->fresh();
        $this->owner->forceFill(['role' => 'admin'])->save();
    }

    private function withKeys(): string
    {
        [$private, $public] = WebPush::generateKeys();
        config(['webpush.vapid_private' => $private]);

        return $public;
    }

    public function test_manifest_service_worker_and_icons_are_served(): void
    {
        $m = $this->get('/manifest.webmanifest')->assertOk();
        $this->assertStringContainsString('application/manifest+json', $m->headers->get('Content-Type'));
        $this->assertSame('standalone', $m->json('display'));
        $this->assertCount(2, $m->json('icons'));
        foreach (['sw.js', 'offline.html', 'assets/pwa.js', 'images/pwa-192.png', 'images/pwa-512.png'] as $f) {
            $this->assertFileExists(public_path($f));
        }
        $this->actingAs($this->owner)->get('/chat')->assertSee('rel="manifest"', false);
    }

    public function test_vapid_key_is_a_valid_uncompressed_point_and_jwt_is_es256(): void
    {
        $public = $this->withKeys();
        $raw = base64_decode(strtr($public, '-_', '+/') . '==');
        $this->assertSame(65, strlen($raw));
        $this->assertSame("\x04", $raw[0]);
        $this->assertSame($public, app(WebPush::class)->publicKey());

        $ref = new \ReflectionMethod(WebPush::class, 'jwt');
        $ref->setAccessible(true);
        $jwt = $ref->invoke(app(WebPush::class), 'https://push.example');
        [$h, $c, $sig] = explode('.', $jwt);
        $this->assertSame('ES256', json_decode(base64_decode(strtr($h, '-_', '+/')), true)['alg']);
        $this->assertSame('https://push.example', json_decode(base64_decode(strtr($c, '-_', '+/')), true)['aud']);
        $this->assertSame(64, strlen(base64_decode(strtr($sig, '-_', '+/') . '==')));
    }

    public function test_subscribe_wake_sends_vapid_without_payload_and_prunes_dead_devices(): void
    {
        $public = $this->withKeys();
        Http::fake(['https://push.ok/*' => Http::response('', 201), 'https://push.dead/*' => Http::response('', 410)]);
        $this->actingAs($this->owner)->postJson('/pwa/subscribe', ['endpoint' => 'https://push.ok/abc', 'keys' => ['p256dh' => 'k', 'auth' => 'a']])->assertOk();
        $this->actingAs($this->owner)->postJson('/pwa/subscribe', ['endpoint' => 'https://push.dead/xyz'])->assertOk();
        $this->actingAs($this->owner)->postJson('/pwa/subscribe', ['endpoint' => 'https://push.ok/abc'])->assertOk(); // same device: no duplicate
        $this->assertSame(2, PushSubscription::count());

        $woken = app(WebPush::class)->wake($this->owner->id);
        $this->assertSame(1, $woken);
        $this->assertSame(1, PushSubscription::count());
        Http::assertSent(fn ($r) => str_contains($r->url(), 'push.ok') && str_starts_with($r->header('Authorization')[0], 'vapid t=') && str_contains($r->header('Authorization')[0], 'k=' . $public) && $r->body() === '');
    }

    public function test_service_worker_reads_the_latest_unread_notification(): void
    {
        $this->owner->notify(new \App\Notifications\AutomationNotice('Task due', url('/tasks')));
        $r = $this->actingAs($this->owner)->getJson('/pwa/latest')->assertOk();
        $this->assertSame('Task due', $r->json('message'));
        $this->assertSame(1, $r->json('count'));
        auth()->forgetGuards();
        $this->app['auth']->shouldUse('web');
        $this->flushSession();
        $this->getJson('/pwa/latest')->assertStatus(401);
    }

    public function test_new_notification_wakes_the_devices(): void
    {
        $this->withKeys();
        Http::fake(['https://push.ok/*' => Http::response('', 201)]);
        app(WebPush::class)->subscribe($this->owner->id, 'https://push.ok/dev1');
        $this->owner->notify(new \App\Notifications\AutomationNotice('Hello', url('/chat')));
        Http::assertSentCount(1);
    }

    public function test_api_and_mcp_for_push(): void
    {
        $public = $this->withKeys();
        Sanctum::actingAs($this->owner);
        $this->getJson('/api/v1/push')->assertOk()->assertJsonPath('data.configured', true)->assertJsonPath('data.public_key', $public);
        $this->postJson('/api/v1/push/subscriptions', ['endpoint' => 'https://push.ok/api1'])->assertStatus(201);
        $this->assertSame(1, $this->getJson('/api/v1/push')->json('data.devices') ? 1 : 0);
        $this->deleteJson('/api/v1/push/subscriptions', ['endpoint' => 'https://push.ok/api1'])->assertOk()->assertJsonPath('data.removed', 1);
        $this->postJson('/api/v1/push/subscriptions', ['endpoint' => 'http://insecure.example/x'])->assertStatus(422);
        $names = collect(\App\Services\Api\ToolRegistry::definitions(true))->pluck('function.name');
        foreach (['get_push_status', 'register_push_subscription', 'remove_push_subscription', 'send_test_push'] as $t) {
            $this->assertTrue($names->contains($t), $t);
        }
    }

    public function test_mobile_app_page_renders_with_and_without_keys(): void
    {
        $this->actingAs($this->owner)->get('/pwa')->assertOk()->assertSee('webpush:keys');
        $this->withKeys();
        $this->actingAs($this->owner)->get('/pwa')->assertOk()->assertSee('pushOn', false);
    }
}
