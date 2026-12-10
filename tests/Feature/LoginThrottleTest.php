<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

class LoginThrottleTest extends TestCase
{
    use CreatesTestSchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTestSchema();
        Cache::flush();
        config(['auth_limits.login_per_minute' => 3]);
        User::create(['name' => 'A', 'email' => 'a@t.dev', 'username' => 'a', 'password' => 'right-pass-1']);
    }

    public function test_web_login_is_locked_after_too_many_guesses(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->post(route('login.perform'), ['username' => 'a', 'password' => 'wrong'])->assertRedirect();
        }
        $this->post(route('login.perform'), ['username' => 'a', 'password' => 'right-pass-1'])->assertStatus(429);
    }

    public function test_api_login_is_locked_too_and_other_accounts_are_not_affected(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/v1/auth/login', ['username' => 'a', 'password' => 'wrong'])->assertStatus(401);
        }
        $this->postJson('/api/v1/auth/login', ['username' => 'a', 'password' => 'right-pass-1'])->assertStatus(429);
        $this->postJson('/api/v1/auth/login', ['username' => 'someone-else', 'password' => 'x'])->assertStatus(401);
    }

    public function test_session_id_changes_on_login(): void
    {
        // Laravel's own SessionGuard rotates it (login() -> session->migrate(true)); this keeps it from being lost by a custom login
        $this->withSession(['x' => 1]);
        $before = session()->getId();
        $this->post(route('login.perform'), ['username' => 'a', 'password' => 'right-pass-1']);
        $this->assertNotSame($before, session()->getId());
    }

    public function test_logout_empties_the_session_and_renews_the_csrf_token(): void
    {
        $user = User::where('username', 'a')->first();
        $this->actingAs($user)->withSession(['leftover' => 'secret', '_token' => 'old-token']);

        $this->post(route('logout.perform'))->assertRedirect();

        $this->assertGuest();
        $this->assertNull(session('leftover'), 'nothing of the old session survives sign-out');
        $this->assertNotEmpty(session()->token(), 'a fresh CSRF token exists after sign-out');
        $this->assertNotSame('old-token', session()->token());
    }

    public function test_public_sign_up_is_rate_limited_per_address(): void
    {
        config(['auth_limits.register_per_hour' => 2]);
        $bad = ['username' => '', 'email' => '', 'password' => '']; // refused by validation, but every try still counts
        $this->post(route('register.perform'), $bad);
        $this->post(route('register.perform'), $bad);
        $this->post(route('register.perform'), $bad)->assertStatus(429);
    }
}
