<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\User;
use App\Services\Analytics\ReportCatalog;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

/** Bug-hunt regressions: verifiable permissions, member self-service, safe routes, accessible layout and empty-account reports. */
class HardeningAndAccessTest extends TestCase
{
    use CreatesTestSchema;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTestSchema();
        Redis::spy();
        Queue::fake();
        Cache::flush();
        $this->owner = User::create(['name' => 'Dono', 'email' => 'd@t.dev', 'username' => 'd', 'password' => 'x', 'role' => 'admin'])->fresh();
    }

    private function member(string $role): User
    {
        $u = User::create(['name' => 'M ' . $role, 'email' => $role . '@t.dev', 'username' => $role, 'password' => Hash::make('senha-antiga')])->fresh();
        $u->forceFill(['parent_user_id' => $this->owner->id, 'team_role' => $role, 'active' => true])->save();

        return $u;
    }

    public function test_auth_me_of_a_member_is_the_member_not_the_owner(): void
    {
        $m = $this->member('agent');
        Sanctum::actingAs($m);
        $r = $this->getJson('/api/v1/auth/me')->assertOk();
        $r->assertJsonPath('data.email', 'agent@t.dev')->assertJsonPath('data.team_role', 'agent')->assertJsonPath('data.role', 'member');
        $this->assertContains('chat', $r->json('data.permissions'));
        $this->assertNotContains('reports', $r->json('data.permissions'));
        $this->assertStringNotContainsString('d@t.dev', $r->getContent());

        Sanctum::actingAs($this->owner);
        $this->getJson('/api/v1/auth/me')->assertJsonPath('data.team_role', null)->assertJsonPath('data.email', 'd@t.dev');
    }

    public function test_permissions_endpoint_and_mcp_tool_answer_what_the_middleware_would(): void
    {
        Sanctum::actingAs($this->member('agent'));
        $q = '?tool=get_customer_ltv&api_path=/api/v1/contacts/5&method=DELETE&route=billing.index';
        $r = $this->getJson('/api/v1/auth/permissions' . $q)->assertOk();
        $checks = collect($r->json('data.checks'))->keyBy('type');
        $this->assertFalse($checks['tool']['allowed']);
        $this->assertSame('reports', $checks['tool']['required']);
        $this->assertFalse($checks['api_path']['allowed']);
        $this->assertSame('contacts.manage', $checks['api_path']['required']);
        $this->assertFalse($checks['route']['allowed']);
        $this->assertSame('owner', $checks['route']['required']);

        $this->getJson('/api/v1/auth/permissions?api_path=contacts&method=GET')->assertJsonPath('data.checks.0.allowed', true);
        // and it agrees with the real thing
        $this->getJson('/api/v1/analytics/ltv')->assertForbidden();
        $this->postJson('/api/v1/tools/call', ['name' => 'get_my_permissions', 'arguments' => ['tool' => 'list_contacts']])->assertOk()->assertJsonPath('result.data.checks.0.allowed', true);

        Sanctum::actingAs($this->owner);
        $this->getJson('/api/v1/auth/permissions?tool=get_customer_ltv&route=billing.index')->assertJsonPath('data.is_owner', true)->assertJsonPath('data.checks.0.allowed', true)->assertJsonPath('data.checks.1.allowed', true);
    }

    public function test_member_can_change_own_password_and_the_owner_is_untouched(): void
    {
        $m = $this->member('agent');
        $ownerHash = $this->owner->fresh()->password;
        $this->actingAs($m)->get('/me/password')->assertOk()->assertSee('current_password', false);
        $this->actingAs($m)->post('/me/password', ['current_password' => 'errada', 'password' => 'nova-senha-1', 'password_confirmation' => 'nova-senha-1'])->assertSessionHasErrors('current_password');
        $this->actingAs($m)->post('/me/password', ['current_password' => 'senha-antiga', 'password' => 'curta', 'password_confirmation' => 'curta'])->assertSessionHasErrors('password');
        $this->actingAs($m)->post('/me/password', ['current_password' => 'senha-antiga', 'password' => 'senha-antiga', 'password_confirmation' => 'senha-antiga'])->assertSessionHasErrors('password');
        $this->actingAs($m)->post('/me/password', ['current_password' => 'senha-antiga', 'password' => 'nova-senha-1', 'password_confirmation' => 'nova-senha-1'])->assertRedirect(route('account.password.edit'));
        $this->assertTrue(Hash::check('nova-senha-1', $m->fresh()->password));
        $this->assertSame($ownerHash, $this->owner->fresh()->password);
        $this->actingAs($m)->get('/me/profile')->assertForbidden();
    }

    public function test_state_changing_instance_routes_are_post_only_and_test_email_is_admin_only(): void
    {
        $this->actingAs($this->owner)->get('/instances/1/sync')->assertStatus(405);
        $this->actingAs($this->owner)->get('/instances/1/warmup')->assertStatus(405);
        $this->assertContains('POST', \Illuminate\Support\Facades\Route::getRoutes()->getByName('instances.sync')->methods());
        $plain = User::create(['name' => 'P', 'email' => 'p@t.dev', 'username' => 'p', 'password' => 'x'])->fresh();
        $this->actingAs($plain)->get('/test-email')->assertRedirect('/');
    }

    public function test_a_password_set_through_hash_make_still_logs_in(): void
    {
        $u = User::create(['name' => 'H', 'email' => 'h@t.dev', 'username' => 'h', 'password' => 'x'])->fresh();
        $u->update(['password' => Hash::make('segredo-123')]);
        $this->assertTrue(Hash::check('segredo-123', $u->fresh()->password));
        $u->password = 'outra-senha-1';
        $u->save();
        $this->assertTrue(Hash::check('outra-senha-1', $u->fresh()->password));
    }

    public function test_messages_partial_ignores_a_page_variable_named_errors(): void
    {
        $html = view('layouts.partials.messages', ['errors' => ['a plain array a page passes in']])->render();
        $this->assertStringNotContainsString('plain array', $html);
    }

    public function test_layout_is_navigable_by_keyboard_and_screen_reader(): void
    {
        $html = $this->actingAs($this->owner)->get('/reports')->assertOk()->getContent();
        $this->assertStringContainsString('href="#main-content"', $html);
        $this->assertStringContainsString('<main id="main-content"', $html);
        $this->assertStringContainsString('<title>', $html);
        $this->assertMatchesRegularExpression('#<title>[^<]*Reports[^<]*</title>#', $html);
        $this->assertStringContainsString('MutationObserver', $html);
        $this->assertStringContainsString('bi-trash', $html);

        $page = $this->actingAs($this->owner)->withSession(['success' => 'Feito'])->get('/reports')->getContent();
        $this->assertStringContainsString('role="status"', $page);
        $this->assertStringNotContainsString('alert-warning" role="alert">' . "\n" . '            <i class="fa fa-check"', $page);
    }

    public function test_every_report_card_survives_an_empty_account(): void
    {
        foreach (array_keys(ReportCatalog::visibleTo($this->owner)) as $key) {
            $j = $this->actingAs($this->owner)->getJson('/reports/data/' . $key . '?days=7')->assertOk()->json();
            $this->assertArrayHasKey('headline', $j, $key);
            $this->assertIsString($j['headline'], $key);
            foreach ($j['rows'] as $row) {
                $this->assertCount(count($j['columns']), $row, $key);
            }
        }
        Contact::create(['user_id' => $this->owner->id, 'name' => 'X', 'contact' => '5595999990009']);
        $this->actingAs($this->owner)->getJson('/reports/data/cohorts')->assertOk();
    }
}
