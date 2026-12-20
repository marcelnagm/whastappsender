<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Chat;
use App\Models\ChatMessage;
use App\Models\Contact;
use App\Models\Instance;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

/** Consent, data-subject requests and audit log over REST/MCP; audit coverage of API calls. */
class PrivacyApiTest extends TestCase
{
    use CreatesTestSchema;

    private User $owner;
    private Contact $c;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTestSchema();
        Redis::spy();
        Cache::flush();
        $this->owner = User::create(['name' => 'Dono', 'email' => 'd@t.dev', 'username' => 'd', 'password' => 'x', 'role' => 'admin'])->fresh();
        $inst = Instance::create(['user_id' => $this->owner->id, 'name' => 'n', 'instance_name' => 'i', 'status' => 'connected']);
        $this->c = Contact::create(['user_id' => $this->owner->id, 'name' => 'Ana', 'contact' => '5595999912345', 'email' => 'ana@x.dev']);
        $chat = Chat::create(['user_id' => $this->owner->id, 'instance_id' => $inst->id, 'contact_id' => $this->c->id, 'remote_jid' => '5595999912345@s.whatsapp.net', 'name' => 'Ana']);
        ChatMessage::create(['chat_id' => $chat->id, 'instance_id' => $inst->id, 'user_id' => $this->owner->id, 'from_me' => false, 'type' => 'text', 'body' => 'segredo', 'status' => 'received', 'message_timestamp' => now()]);
        DB::table('call_notes')->insert(['user_id' => $this->owner->id, 'contact_id' => $this->c->id, 'title' => 'N', 'source' => 'text', 'transcript' => 'texto privado', 'summary' => 'resumo', 'created_at' => now(), 'updated_at' => now()]);
        Sanctum::actingAs($this->owner);
    }

    public function test_consent_grant_revoke_and_log(): void
    {
        $this->getJson("/api/v1/contacts/{$this->c->id}/consent")->assertOk()->assertJsonPath('data.status', 'unknown');
        $this->postJson("/api/v1/contacts/{$this->c->id}/consent", ['action' => 'grant', 'evidence' => 'form 12'])->assertOk()->assertJsonPath('data.status', 'granted');
        $r = $this->postJson("/api/v1/contacts/{$this->c->id}/consent", ['action' => 'revoke'])->assertOk();
        $this->assertSame('revoked', $r->json('data.status'));
        $this->assertTrue($r->json('data.opted_out'));
        $this->assertCount(2, $r->json('data.log'));
        $this->postJson("/api/v1/contacts/{$this->c->id}/consent", ['action' => 'x'])->assertStatus(422);
    }

    public function test_export_and_erase_cover_call_notes_and_need_confirmation(): void
    {
        $d = $this->getJson("/api/v1/contacts/{$this->c->id}/data")->assertOk()->json('data');
        $this->assertSame('texto privado', $d['call_notes'][0]['transcript']);
        $this->postJson("/api/v1/contacts/{$this->c->id}/erase")->assertStatus(422);
        $this->postJson("/api/v1/contacts/{$this->c->id}/erase", ['confirm' => true])->assertOk();
        $this->assertNull($this->c->fresh()->email);
        $this->assertNull(ChatMessage::first()->body);
        $this->assertSame('', DB::table('call_notes')->value('transcript'));
        $this->assertNull(DB::table('call_notes')->value('summary'));
    }

    public function test_api_and_mcp_changes_reach_the_audit_log(): void
    {
        $this->postJson("/api/v1/contacts/{$this->c->id}/consent", ['action' => 'grant'])->assertOk();
        $this->getJson("/api/v1/contacts/{$this->c->id}/data")->assertOk();
        $this->postJson('/api/v1/tools/call', ['name' => 'erase_contact_data', 'arguments' => ['contact_id' => $this->c->id, 'confirm' => true]])->assertSuccessful();
        $this->getJson("/api/v1/contacts/{$this->c->id}")->assertOk(); // plain reads are not logged
        $actions = AuditLog::orderBy('id')->pluck('action')->all();
        $this->assertContains('api:post:contacts/' . $this->c->id . '/consent', $actions);
        $this->assertContains('api:get:contacts/' . $this->c->id . '/data', $actions);
        $this->assertContains('mcp:erase_contact_data', $actions);
        $this->assertCount(3, $actions);
        $this->assertSame((string) $this->c->id, AuditLog::where('action', 'mcp:erase_contact_data')->value('subject'));

        $r = $this->getJson('/api/v1/audit-log?q=consent')->assertOk();
        $this->assertSame(1, $r->json('data.total'));
        $r = $this->postJson('/api/v1/tools/call', ['name' => 'list_audit_log', 'arguments' => []])->assertOk();
        $this->assertNotNull($r->json('result'));
    }

    public function test_other_accounts_and_roles_are_kept_out(): void
    {
        $o = User::create(['name' => 'O', 'email' => 'o@t.dev', 'username' => 'o', 'password' => 'x', 'role' => 'admin']);
        $x = Contact::create(['user_id' => $o->id, 'name' => 'X', 'contact' => '5595999900000']);
        $this->getJson("/api/v1/contacts/{$x->id}/data")->assertNotFound();
        $agent = User::create(['name' => 'Ag', 'email' => 'a@t.dev', 'username' => 'ag', 'password' => 'x', 'role' => 'user'])->fresh();
        $agent->forceFill(['parent_user_id' => $this->owner->id, 'team_role' => 'agent', 'active' => true])->save();
        $this->assertNotSame('any', \App\Services\Team\TeamRoles::requiredForTool('erase_contact_data'));
        $this->assertSame('team', \App\Services\Team\TeamRoles::requiredForTool('list_audit_log'));
    }
}
