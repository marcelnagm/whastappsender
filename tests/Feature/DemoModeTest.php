<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

/** Presentation mode: the seed command refuses to run when it is off, and the guard keeps visitors from wiping the demo. */
class DemoModeTest extends TestCase
{
    use CreatesTestSchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTestSchema();
    }

    public function test_seed_refuses_to_run_with_the_mode_off(): void
    {
        config(['demo.enabled' => false]);
        $this->artisan('demo:seed')->expectsOutputToContain('Presentation mode is off')->assertFailed();
    }

    public function test_seed_refuses_a_database_that_already_has_users_without_fresh(): void
    {
        config(['demo.enabled' => true]);
        User::create(['name' => 'Real', 'email' => 'real@t.dev', 'username' => 'real', 'password' => 'x', 'role' => 'admin']);
        $this->artisan('demo:seed')->expectsOutputToContain('already has users')->assertFailed();
        $this->assertSame(1, User::count());
    }

    public function test_banner_shows_only_in_demo_mode_and_lists_the_logins_to_guests(): void
    {
        config(['demo.enabled' => false]);
        $this->get('/login')->assertOk()->assertDontSee('demo@sama.demo');
        config(['demo.enabled' => true, 'demo.password' => 'segredo-demo']);
        $this->get('/login')->assertOk()->assertSee('demo@sama.demo')->assertSee('segredo-demo');
    }

    public function test_the_guard_blocks_wiping_the_demo_only_in_demo_mode(): void
    {
        $u = User::create(['name' => 'D', 'email' => 'd@t.dev', 'username' => 'd', 'password' => 'x', 'role' => 'admin']);
        config(['demo.enabled' => true]);
        $this->actingAs($u)->post('/contact/clean', ['confirm' => 'DELETE'])->assertRedirect();
        $this->assertSame(session('error'), __('Not available in demo mode.'));
    }

    public function test_outbound_calls_are_faked_in_demo_mode(): void
    {
        config(['demo.enabled' => true]);
        (new \App\Providers\AppServiceProvider($this->app))->boot();
        $r = Http::post('https://api.exemplo.com/send', ['x' => 1]);
        $this->assertTrue($r->ok());
        $this->assertTrue($r->json('demo'));
        $this->assertSame('log', config('mail.default'));
    }
}
