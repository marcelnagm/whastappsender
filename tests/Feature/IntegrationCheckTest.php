<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Diagnostics\IntegrationCheck;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

class IntegrationCheckTest extends TestCase
{
    use CreatesTestSchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTestSchema();
        config(['ai.providers.openai.key' => 'good-key', 'ai.providers.groq.key' => 'bad-key', 'ai.providers.mistral.key' => null]);
        Http::fake(fn ($r) => Http::response('', match (true) {
            str_contains($r->url(), 'groq.com') => 401,
            str_contains($r->url(), 'mistral.ai') => 401,
            default => 200,
        }));
    }

    private function user(string $role): User
    {
        $u = User::create(['name' => 'U', 'email' => $role . '@t.dev', 'username' => $role, 'password' => 'x']);
        $u->forceFill(['role' => $role])->save();

        return $u->fresh();
    }

    public function test_status_depends_on_the_key_and_only_reads(): void
    {
        $rows = collect(app(IntegrationCheck::class)->run('ai'))->keyBy('name');
        $this->assertSame('ok', $rows['openai']['status']);
        $this->assertSame('auth_failed', $rows['groq']['status']);
        $this->assertSame('reachable', $rows['mistral']['status']);
        $this->assertStringNotContainsString('good-key', json_encode($rows));
        Http::assertNotSent(fn ($q) => $q->method() !== 'GET');
    }

    public function test_api_and_mcp_are_for_admins_only(): void
    {
        Sanctum::actingAs($this->user('user'));
        $this->getJson('/api/v1/admin/integrations/status?only=stripe')->assertForbidden();
        foreach (['admin_check_integrations', 'admin_list_payment_gateways'] as $tool) {
            $this->postJson('/api/v1/tools/call', ['name' => $tool, 'arguments' => []])->assertForbidden();
        }
        Http::assertNothingSent();

        Sanctum::actingAs($this->user('admin'));
        $this->getJson('/api/v1/admin/integrations/status?only=stripe')->assertOk()->assertJsonPath('data.0.status', 'reachable');
        $this->postJson('/api/v1/tools/call', ['name' => 'admin_check_integrations', 'arguments' => ['only' => 'stripe']])->assertOk();
        $this->artisan('integrations:check', ['only' => 'stripe'])->assertSuccessful();
    }
}
