<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\PhoneCall;
use App\Models\Task;
use App\Models\TelephonySetting;
use App\Models\User;
use App\Services\Contacts\ContactTimeline;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

/** Telephony: webhook, call log, missed-call task, click-to-call links, REST/MCP and the tab. */
class TelephonyTest extends TestCase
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
        Carbon::setTestNow('2026-12-21 10:00:00');
        $this->owner = User::create(['name' => 'Loja', 'email' => 'tl@t.dev', 'username' => 'tl', 'password' => 'x', 'role' => 'admin'])->fresh();
        Sanctum::actingAs($this->owner);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function enable(): TelephonySetting
    {
        $s = TelephonySetting::for($this->owner->id);
        $s->update(['enabled' => true]);

        return $s->fresh();
    }

    private function hook(TelephonySetting $s, array $p, ?string $token = null)
    {
        return $this->postJson('/api/webhooks/telephony/' . $this->owner->id, $p, ['X-Telephony-Token' => $token ?? $s->webhook_token]);
    }

    public function test_webhook_needs_the_secret(): void
    {
        $s = $this->enable();
        $this->hook($s, ['from' => '5511999990001'], 'wrong')->assertStatus(401);
        $this->postJson('/api/webhooks/telephony/' . $this->owner->id, ['from' => '5511999990001'])->assertStatus(401);
        $this->postJson('/api/webhooks/telephony/' . $this->owner->id . '?token=' . $s->webhook_token, ['from' => '5511999990001', 'status' => 'completed', 'duration' => 30])->assertOk();
        $this->assertSame(1, PhoneCall::count());
    }

    public function test_ingest_matches_contact_and_logs_on_timeline(): void
    {
        $s = $this->enable();
        $c = Contact::create(['user_id' => $this->owner->id, 'contact' => '5511999990001', 'name' => 'Ana', 'status' => 'ativo']);
        $this->hook($s, ['id' => 'c1', 'direction' => 'inbound', 'from' => '+55 (11) 99999-0001', 'status' => 'completed', 'duration' => 75, 'recording_url' => 'https://rec.example/c1.mp3'])->assertOk();
        $call = PhoneCall::first();
        $this->assertSame($c->id, $call->contact_id);
        $this->assertSame('answered', $call->status);
        $this->assertSame(75, $call->duration_sec);
        $this->assertSame('https://rec.example/c1.mp3', $call->recording_url);
        $this->assertStringContainsString('Incoming call', json_encode(app(ContactTimeline::class)->for($c)));
    }

    public function test_twilio_style_fields_and_idempotency(): void
    {
        $s = $this->enable();
        $p = ['CallSid' => 'CAx1', 'Direction' => 'outbound-api', 'To' => '5511988887777', 'CallStatus' => 'no-answer'];
        $this->hook($s, $p)->assertOk();
        $this->hook($s, $p)->assertOk();
        $this->assertSame(1, PhoneCall::count());
        $this->assertSame('out', PhoneCall::first()->direction);
        $this->assertSame('missed', PhoneCall::first()->status);
    }

    public function test_recording_must_be_https(): void
    {
        $s = $this->enable();
        $this->hook($s, ['id' => 'r1', 'from' => '5511999990002', 'status' => 'completed', 'duration' => 5, 'recording_url' => 'http://x.test/a.mp3'])->assertOk();
        $this->assertNull(PhoneCall::first()->recording_url);
    }

    public function test_missed_inbound_creates_one_callback_task(): void
    {
        $s = $this->enable();
        $this->hook($s, ['id' => 'm1', 'from' => '5511977776666', 'status' => 'no-answer'])->assertOk();
        $this->hook($s, ['id' => 'm2', 'from' => '5511977776666', 'status' => 'no-answer'])->assertOk();
        $this->assertSame(1, Task::where('user_id', $this->owner->id)->count());
        $this->assertNotNull(Contact::where('user_id', $this->owner->id)->first());
    }

    public function test_unknown_caller_not_created_when_option_off_and_disabled_ignores(): void
    {
        $s = $this->enable();
        $s->update(['create_contacts' => false, 'task_on_missed' => false]);
        $this->hook($s, ['id' => 'u1', 'from' => '5511955554444', 'status' => 'completed', 'duration' => 9])->assertOk();
        $this->assertSame(0, Contact::count());
        $this->assertNull(PhoneCall::first()->contact_id);
        $s->update(['enabled' => false]);
        $this->hook($s, ['id' => 'u2', 'from' => '5511955554444', 'status' => 'completed', 'duration' => 9])->assertOk();
        $this->assertSame(1, PhoneCall::count());
    }

    public function test_settings_hide_secret_until_revealed_and_template_validated(): void
    {
        $this->getJson('/api/v1/telephony')->assertOk()->assertJsonPath('data.webhook_url', fn ($u) => str_contains($u, 'token=…'));
        $this->getJson('/api/v1/telephony?reveal=1')->assertOk()->assertJsonPath('data.webhook_url', fn ($u) => str_contains($u, TelephonySetting::for($this->owner->id)->webhook_token));
        $this->putJson('/api/v1/telephony', ['dial_template' => 'javascript:alert({phone})'])->assertStatus(422);
        $this->putJson('/api/v1/telephony', ['dial_template' => 'tel:+{phone}x'])->assertOk();
        $this->putJson('/api/v1/telephony', ['dial_template' => 'sip:abc'])->assertStatus(422);
        $old = TelephonySetting::for($this->owner->id)->webhook_token;
        $this->putJson('/api/v1/telephony', ['rotate_token' => true])->assertOk();
        $this->assertNotSame($old, TelephonySetting::for($this->owner->id)->fresh()->webhook_token);
    }

    public function test_manual_log_list_filters_and_dial_link(): void
    {
        $c = Contact::create(['user_id' => $this->owner->id, 'contact' => '5511999990003', 'name' => 'Beto', 'status' => 'ativo']);
        $other = User::create(['name' => 'O', 'email' => 'o@t.dev', 'username' => 'o', 'password' => 'x', 'role' => 'admin'])->fresh();
        $oc = Contact::create(['user_id' => $other->id, 'contact' => '5511999990004', 'name' => 'Z', 'status' => 'ativo']);
        $this->postJson('/api/v1/calls', ['contact_id' => $c->id, 'direction' => 'out', 'duration_sec' => 120, 'notes' => 'Quote sent'])->assertCreated();
        $this->postJson('/api/v1/calls', ['contact_id' => $oc->id, 'direction' => 'out'])->assertStatus(404);
        $this->getJson('/api/v1/calls?direction=out')->assertOk()->assertJsonCount(1, 'data.calls');
        $this->getJson('/api/v1/calls?direction=in')->assertOk()->assertJsonCount(0, 'data.calls');
        $this->getJson('/api/v1/calls/dial/' . $c->id)->assertOk()->assertJsonPath('data.url', 'tel:5511999990003');
        $this->getJson('/api/v1/calls/dial/' . $oc->id)->assertStatus(404);
    }

    public function test_mcp_tools_and_permissions(): void
    {
        $names = array_column(array_column(app(\App\Services\Api\ToolRegistry::class)->definitions(true), 'function'), 'name');
        foreach (['get_telephony_settings', 'update_telephony_settings', 'list_calls', 'log_call', 'get_call_link'] as $t) {
            $this->assertContains($t, $names);
        }
        $agent = User::create(['name' => 'Ag', 'email' => 'ag@t.dev', 'username' => 'ag', 'password' => 'x', 'role' => 'user'])->fresh();
        $agent->forceFill(['parent_user_id' => $this->owner->id, 'team_role' => 'agent', 'active' => true])->save();
        Sanctum::actingAs($agent->fresh());
        $this->putJson('/api/v1/telephony', ['enabled' => true])->assertStatus(403);
    }

    public function test_tab_renders_for_admin(): void
    {
        $this->actingAs($this->owner)->get('/sales-ops/calls')->assertOk()->assertSee('Webhook URL');
    }
}
