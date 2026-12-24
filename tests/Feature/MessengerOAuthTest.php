<?php

namespace Tests\Feature;

use App\Models\Instance;
use App\Models\User;
use App\Services\Messengers\MessengerOAuth;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

class MessengerOAuthTest extends TestCase
{
    use CreatesTestSchema;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTestSchema();
        config(['app.url' => 'https://crm.test']);
        $this->user = User::create(['name' => 'u', 'email' => 'u@t.dev', 'username' => 'u', 'password' => 'x', 'role' => 'admin'])->fresh();
    }

    private function state(string $url): string
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);

        return $q['state'];
    }

    public function test_allegro_sign_in_connects_without_pasting_a_token(): void
    {
        Http::fake([
            'allegro.pl/auth/oauth/token' => Http::sequence()
                ->push(['access_token' => 'a1', 'refresh_token' => 'r1'])->push(['access_token' => 'a2', 'refresh_token' => 'r2', 'expires_in' => 3600]),
            'api.allegro.pl/me' => Http::response(['id' => '42', 'login' => 'sklep']),
        ]);
        $url = $this->actingAs($this->user)->post('/messengers/oauth/allegro', ['client_id' => 'cid', 'client_secret' => 'sec'])->headers->get('Location');
        $this->assertStringStartsWith('https://allegro.pl/auth/oauth/authorize?', $url);

        $state = $this->state($url);
        $this->get("/messengers/oauth/allegro/callback?code=abc&state={$state}")->assertRedirect(route('messengers.index'));

        $i = Instance::where('channel', 'allegro')->firstOrFail();
        $this->assertSame('r2', $i->ext_extra['refresh_token']);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'token') && ($r['code'] ?? null) === 'abc' && $r['redirect_uri'] === 'https://crm.test/messengers/oauth/allegro/callback');

        // single use
        $this->get("/messengers/oauth/allegro/callback?code=abc&state={$state}")->assertSessionHas('error');
        $this->assertSame(1, Instance::count());
    }

    public function test_another_user_cannot_use_the_link(): void
    {
        Http::fake();
        $url = app(MessengerOAuth::class)->start($this->user, 'zalo', ['app_id' => 'a', 'app_secret' => 's', 'oa_secret' => 'o']);
        $this->assertStringContainsString('code_challenge=', $url);
        $other = User::create(['name' => 'o', 'email' => 'o@t.dev', 'username' => 'o', 'password' => 'x', 'role' => 'admin'])->fresh();

        $this->actingAs($other)->get('/messengers/oauth/zalo/callback?code=abc&state=' . $this->state($url))->assertSessionHas('error');
        Http::assertNothingSent();
        $this->assertSame(0, Instance::count());
    }

    public function test_rest_and_mcp_return_the_link_and_page_shows_the_button(): void
    {
        $this->actingAs($this->user)->get('/messengers')->assertOk()->assertSee('https://crm.test/messengers/oauth/zalo/callback');

        Sanctum::actingAs($this->user);
        $this->postJson('/api/v1/channels/messenger/allegro/connect-url', ['client_id' => 'c', 'client_secret' => 's'])
            ->assertOk()->assertJsonPath('data.redirect_uri', 'https://crm.test/messengers/oauth/allegro/callback');
        $this->postJson('/api/v1/tools/call', ['name' => 'get_messenger_connect_url', 'arguments' => ['channel' => 'zalo', 'app_id' => 'a', 'app_secret' => 's', 'oa_secret' => 'o']])
            ->assertOk()->assertSee('oauth.zaloapp.com');
        $this->postJson('/api/v1/channels/messenger/allegro/connect-url', [])->assertStatus(422);
    }
}
