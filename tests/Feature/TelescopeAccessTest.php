<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

class TelescopeAccessTest extends TestCase
{
    use CreatesTestSchema;

    public function test_it_is_off_unless_explicitly_enabled(): void
    {
        $this->assertStringContainsString("env('TELESCOPE_ENABLED', false)", file_get_contents(config_path('telescope.php')));
        $this->get('/telescope')->assertNotFound(); // routes are not even registered while it is off
    }

    public function test_only_administrators_pass_the_gate_even_in_a_local_environment(): void
    {
        $this->createTestSchema();
        $this->app['env'] = 'local';
        $admin = User::create(['name' => 'A', 'email' => 'a@t.dev', 'username' => 'a', 'password' => 'x']);
        $admin->forceFill(['role' => 'admin'])->save();
        $user = User::create(['name' => 'B', 'email' => 'b@t.dev', 'username' => 'b', 'password' => 'x']);

        $gate = new \ReflectionMethod(\App\Providers\TelescopeServiceProvider::class, 'gate');
        $gate->setAccessible(true);
        $gate->invoke(new \App\Providers\TelescopeServiceProvider($this->app));

        $this->assertTrue(Gate::forUser($admin)->allows('viewTelescope'));
        $this->assertFalse(Gate::forUser($user)->allows('viewTelescope'));
    }

    public function test_the_authorization_callback_is_not_the_open_local_default(): void
    {
        $src = file_get_contents(app_path('Providers/TelescopeServiceProvider.php'));
        $this->assertStringContainsString('protected function authorization()', $src);
        $this->assertStringNotContainsString("environment('local') ||", $src);
    }
}
