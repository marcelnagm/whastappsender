<?php

namespace Tests\Feature;

use App\Models\AccessProfile;
use App\Models\User;
use App\Services\Team\TeamRoles;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

/** Custom access profiles: permissions chosen by the owner, enforced on REST, MCP and web. */
class AccessProfilesTest extends TestCase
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
        $this->owner = User::create(['name' => 'Dono', 'email' => 'ap@t.dev', 'username' => 'ap', 'password' => 'x', 'role' => 'admin'])->fresh();
        Sanctum::actingAs($this->owner);
    }

    private function member(string $role, string $n = 'm'): User
    {
        $u = User::create(['name' => $n, 'email' => "$n@t.dev", 'username' => "$n@t.dev", 'password' => 'x', 'role' => 'user'])->fresh();
        $u->forceFill(['parent_user_id' => $this->owner->id, 'team_role' => $role, 'active' => true])->save();

        return $u->fresh();
    }

    public function test_create_validate_and_list(): void
    {
        $r = $this->postJson('/api/v1/access-profiles', ['name' => 'Financeiro', 'permissions' => ['reports', 'deals', 'deals']])->assertCreated();
        $id = $r->json('data.id');
        $this->assertSame('profile:' . $id, $r->json('data.role'));
        $this->assertSame(['reports', 'deals'], AccessProfile::find($id)->permissions);
        $this->postJson('/api/v1/access-profiles', ['name' => 'Financeiro', 'permissions' => ['reports']])->assertStatus(422);
        $this->postJson('/api/v1/access-profiles', ['name' => 'Boss', 'permissions' => ['team']])->assertStatus(422);
        $this->postJson('/api/v1/access-profiles', ['name' => 'Bad', 'permissions' => ['nope']])->assertStatus(422);
        $this->postJson('/api/v1/access-profiles', ['name' => 'Empty', 'permissions' => []])->assertStatus(422);
        $this->getJson('/api/v1/access-profiles')->assertOk()->assertJsonCount(1, 'data.profiles')->assertJsonMissing(['team' => 1]);
    }

    public function test_member_gets_exactly_the_profile_permissions(): void
    {
        $id = AccessProfile::create(['user_id' => $this->owner->id, 'name' => 'Leitura', 'permissions' => ['contacts.view', 'reports']])->id;
        $this->assertTrue(TeamRoles::allows("profile:$id", 'reports'));
        $this->assertFalse(TeamRoles::allows("profile:$id", 'deals'));
        $this->assertFalse(TeamRoles::allows("profile:$id", 'team'));
        $this->assertTrue(TeamRoles::valid("profile:$id"));
        $this->assertFalse(TeamRoles::valid('profile:99999'));
        $m = $this->member("profile:$id");
        Sanctum::actingAs($m);
        $this->getJson('/api/v1/contacts')->assertOk();
        $this->postJson('/api/v1/contacts', ['name' => 'X', 'contact' => '5511999990000'])->assertStatus(403);
        $this->getJson('/api/v1/access-profiles')->assertStatus(403);
        $this->postJson('/api/v1/tools/call', ['name' => 'list_referrals', 'arguments' => []])->assertStatus(403);
    }

    public function test_assign_to_member_only_own_profiles_and_changes_apply(): void
    {
        $id = AccessProfile::create(['user_id' => $this->owner->id, 'name' => 'Vendas', 'permissions' => ['contacts.view', 'deals']])->id;
        $other = User::create(['name' => 'O', 'email' => 'o@t.dev', 'username' => 'o', 'password' => 'x', 'role' => 'admin'])->fresh();
        $foreign = AccessProfile::create(['user_id' => $other->id, 'name' => 'Alheio', 'permissions' => ['reports']])->id;
        $this->postJson('/api/v1/team', ['name' => 'Ana', 'email' => 'ana@t.dev', 'password' => 'secret123', 'role' => "profile:$foreign"])->assertStatus(422);
        $this->postJson('/api/v1/team', ['name' => 'Ana', 'email' => 'ana@t.dev', 'password' => 'secret123', 'role' => "profile:$id"])->assertCreated()->assertJsonPath('data.role_label', 'Vendas');
        $this->putJson("/api/v1/access-profiles/$id", ['permissions' => ['contacts.view']])->assertOk();
        $m = User::where('email', 'ana@t.dev')->first();
        $this->assertFalse(TeamRoles::allows($m->team_role, 'deals'));
        $this->getJson('/api/v1/team')->assertOk()->assertJsonPath("data.roles.profile:$id.label", 'Vendas');
    }

    public function test_cannot_delete_profile_in_use(): void
    {
        $id = AccessProfile::create(['user_id' => $this->owner->id, 'name' => 'Uso', 'permissions' => ['reports']])->id;
        $this->member("profile:$id");
        $this->deleteJson("/api/v1/access-profiles/$id")->assertStatus(422);
        User::where('team_role', "profile:$id")->update(['team_role' => 'analyst']);
        $this->deleteJson("/api/v1/access-profiles/$id")->assertOk();
        $this->assertNull(AccessProfile::find($id));
    }

    public function test_cannot_touch_another_accounts_profile(): void
    {
        $other = User::create(['name' => 'O', 'email' => 'o2@t.dev', 'username' => 'o2', 'password' => 'x', 'role' => 'admin'])->fresh();
        $id = AccessProfile::create(['user_id' => $other->id, 'name' => 'Z', 'permissions' => ['reports']])->id;
        $this->putJson("/api/v1/access-profiles/$id", ['name' => 'Hack'])->assertStatus(404);
        $this->deleteJson("/api/v1/access-profiles/$id")->assertStatus(404);
    }

    public function test_mcp_tools_and_web_page(): void
    {
        $r = $this->postJson('/api/v1/tools/call', ['name' => 'create_access_profile', 'arguments' => ['name' => 'MCP', 'permissions' => ['tasks']]])->assertSuccessful();
        $this->postJson('/api/v1/tools/call', ['name' => 'list_access_profiles', 'arguments' => []])->assertSuccessful();
        $id = AccessProfile::first()->id;
        $this->postJson('/api/v1/tools/call', ['name' => 'update_access_profile', 'arguments' => ['id' => $id, 'name' => 'MCP2']])->assertSuccessful();
        $this->assertSame('MCP2', AccessProfile::first()->name);
        $this->actingAs($this->owner)->get('/team')->assertOk()->assertSee('Access profiles')->assertSee('MCP2');
        $this->actingAs($this->owner)->post('/team/profiles', ['name' => 'Web', 'permissions' => ['chat']])->assertRedirect();
        $this->assertSame(2, AccessProfile::count());
        $this->actingAs($this->owner)->delete("/team/profiles/$id")->assertRedirect();
        $this->assertSame(1, AccessProfile::count());
    }
}
