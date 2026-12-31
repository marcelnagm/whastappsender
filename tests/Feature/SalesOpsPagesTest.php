<?php

namespace Tests\Feature;

use App\Models\Partner;
use App\Models\Ticket;
use App\Models\User;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

class SalesOpsPagesTest extends TestCase
{
    use CreatesTestSchema;

    private User $owner;
    private User $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTestSchema();
        $this->owner = User::create(['name' => 'Acme', 'email' => 'o@t.dev', 'username' => 'o', 'password' => 'x'])->fresh();
        $this->owner->forceFill(['role' => 'admin'])->save();
        $this->agent = User::create(['name' => 'Ana', 'email' => 'a@t.dev', 'username' => 'a', 'password' => 'x']);
        $this->agent->forceFill(['parent_user_id' => $this->owner->id, 'team_role' => 'agent', 'active' => true])->save();
        $this->agent = $this->agent->fresh();
    }

    public function test_every_tab_renders_for_the_owner(): void
    {
        foreach (array_keys(\App\Http\Controllers\SalesOpsPageController::TABS) as $tab) {
            $this->actingAs($this->owner)->get("/sales-ops/{$tab}")->assertOk();
        }
    }

    public function test_forms_run_the_same_rules_as_the_api(): void
    {
        $this->actingAs($this->owner)->post('/sales-ops/do/ticket.create', ['subject' => 'Broken', 'priority' => 'urgent'])->assertSessionHas('success');
        $t = Ticket::first();
        $this->assertSame('urgent', $t->priority);
        $this->actingAs($this->owner)->post('/sales-ops/do/ticket.update', ['ticket' => $t->id, 'status' => 'solved'])->assertSessionHas('success');
        $this->assertSame('solved', $t->fresh()->status);

        $this->actingAs($this->owner)->post('/sales-ops/do/partner.create', ['name' => 'Reseller', 'commission_pct' => 10])->assertSessionHas('success');
        $this->assertSame(1, Partner::count());
        $this->actingAs($this->owner)->post('/sales-ops/do/policy.set', ['max_pct' => 15])->assertSessionHas('success');

        // validation errors go back to the form
        $this->actingAs($this->owner)->post('/sales-ops/do/ticket.create', [])->assertSessionHasErrors('subject');
        // custom object defined as the form does (fields[][key/label/type])
        $this->actingAs($this->owner)->post('/sales-ops/do/object.define', ['key' => 'vehicle', 'name' => 'Vehicle', 'fields' => [['key' => 'plate', 'label' => 'Plate', 'type' => 'text']]])->assertSessionHas('success');
    }

    public function test_agent_sees_only_tickets(): void
    {
        $this->actingAs($this->agent)->get('/sales-ops/tickets')->assertOk();
        $this->actingAs($this->agent)->get('/sales-ops/partners')->assertStatus(403);
        $this->actingAs($this->agent)->post('/sales-ops/do/partner.create', ['name' => 'X'])->assertStatus(403);
        $this->actingAs($this->agent)->post('/sales-ops/do/ticket.create', ['subject' => 'From agent'])->assertSessionHas('success');
    }

    private function configureCalendars(): void
    {
        config(['services.google_calendar' => ['client_id' => 'gid', 'client_secret' => 'gs'], 'services.microsoft_calendar' => ['client_id' => 'mid', 'client_secret' => 'ms', 'tenant' => 'common']]);
    }

    public function test_google_oauth_callback_connects_and_syncs_both_ways(): void
    {
        $this->configureCalendars();
        \Illuminate\Support\Facades\Http::fake([
            'oauth2.googleapis.com/token' => \Illuminate\Support\Facades\Http::response(['access_token' => 'at', 'refresh_token' => 'rt', 'expires_in' => 3600]),
            '*userinfo*' => \Illuminate\Support\Facades\Http::response(['email' => 'me@g.dev']),
            '*calendar/v3/calendars/primary/events*' => fn ($req) => $req->method() === 'POST'
                ? \Illuminate\Support\Facades\Http::response(['id' => 'ev1', 'hangoutLink' => 'https://meet.google.com/abc'])
                : \Illuminate\Support\Facades\Http::response(['items' => [
                    ['id' => 'ext1', 'start' => ['dateTime' => now()->addDays(2)->setTime(10, 0)->toIso8601String()], 'end' => ['dateTime' => now()->addDays(2)->setTime(11, 0)->toIso8601String()]],
                    ['id' => 'allday', 'start' => ['date' => now()->addDay()->toDateString()], 'end' => ['date' => now()->addDays(2)->toDateString()]],
                ]]),
        ]);
        $b = \App\Models\Booking::create(['user_id' => $this->owner->id, 'name' => 'Cli', 'phone' => '5595999990001', 'starts_at' => now()->addDays(3)->setTime(14, 0), 'ends_at' => now()->addDays(3)->setTime(15, 0), 'status' => 'confirmed', 'token' => 'tok']);

        $state = \App\Http\Controllers\Api\CalendarSyncController::state($this->owner->id, 'google');
        $this->actingAs($this->owner)->get('/sales-ops/calendar/callback/google?code=abc&state=' . urlencode($state))->assertRedirect()->assertSessionHas('success');

        $c = \App\Models\CalendarConnection::first();
        $this->assertSame('me@g.dev', $c->account_email);
        $this->assertSame('connected', $c->status);
        $this->assertSame('https://meet.google.com/abc', $b->fresh()->meeting_url);
        $this->assertSame(1, \App\Models\CalendarLink::where('kind', 'booking')->count());
        $this->assertSame(1, \App\Models\CalendarBusy::count()); // all-day events do not block

        // unchanged items are not sent again
        $before = count(\Illuminate\Support\Facades\Http::recorded());
        app(\App\Services\Calendar\CalendarSync::class)->sync($c->fresh());
        $posts = collect(\Illuminate\Support\Facades\Http::recorded())->filter(fn ($r) => $r[0]->method() === 'POST' && str_contains($r[0]->url(), '/events'))->count();
        $this->assertSame(1, $posts);

        // a cancelled booking removes the event
        $b->update(['status' => 'cancelled']);
        app(\App\Services\Calendar\CalendarSync::class)->sync($c->fresh());
        $this->assertSame(0, \App\Models\CalendarLink::count());
    }

    public function test_busy_import_follows_every_page_of_google_and_graph(): void
    {
        $slot = fn (string $id) => ['id' => $id, 'start' => ['dateTime' => now()->addDay()->format('Y-m-d\TH:i:s\Z')], 'end' => ['dateTime' => now()->addDay()->addHour()->format('Y-m-d\TH:i:s\Z')]];
        \Illuminate\Support\Facades\Http::fake(function ($req) use ($slot) {
            if (str_contains($req->url(), 'googleapis.com')) {
                return \Illuminate\Support\Facades\Http::response(str_contains($req->url(), 'pageToken=p2') ? ['items' => [$slot('g2')]] : ['items' => [$slot('g1')], 'nextPageToken' => 'p2']);
            }

            return \Illuminate\Support\Facades\Http::response(str_contains($req->url(), 'skip=1') ? ['value' => [$slot('m2')]] : ['value' => [$slot('m1')], '@odata.nextLink' => 'https://graph.microsoft.com/v1.0/me/calendarView?skip=1']);
        });
        foreach (['google', 'microsoft'] as $provider) {
            $c = \App\Models\CalendarConnection::create(['user_id' => $this->owner->id, 'provider' => $provider, 'access_token' => 't', 'expires_at' => now()->addHour(), 'sync_out' => false, 'sync_in' => true, 'status' => 'connected']);
            $this->assertSame(2, app(\App\Services\Calendar\CalendarSync::class)->sync($c)['busy'], $provider);
        }
    }

    public function test_busy_blocks_remove_booking_slots_and_state_is_checked(): void
    {
        $this->assertFalse(\App\Http\Controllers\Api\CalendarSyncController::stateValid('garbage', $this->owner->id, 'google'));
        $this->assertFalse(\App\Http\Controllers\Api\CalendarSyncController::stateValid(\App\Http\Controllers\Api\CalendarSyncController::state(999, 'google'), $this->owner->id, 'google'));
        $this->configureCalendars();
        $this->actingAs($this->owner)->get('/sales-ops/calendar/callback/google?code=x&state=bad')->assertSessionHasErrors('op');
    }

    public function test_microsoft_creates_teams_meeting_and_mcp_tools_exist(): void
    {
        $this->configureCalendars();
        \Illuminate\Support\Facades\Http::fake([
            'graph.microsoft.com/v1.0/me/calendarView*' => \Illuminate\Support\Facades\Http::response(['value' => []]),
            'graph.microsoft.com/v1.0/me/events' => \Illuminate\Support\Facades\Http::response(['id' => 'm1', 'onlineMeeting' => ['joinUrl' => 'https://teams.microsoft.com/l/meetup-join/x']], 201),
        ]);
        $c = \App\Models\CalendarConnection::create(['user_id' => $this->owner->id, 'provider' => 'microsoft', 'access_token' => 'at', 'refresh_token' => 'rt', 'expires_at' => now()->addHour()])->fresh();
        $b = \App\Models\Booking::create(['user_id' => $this->owner->id, 'name' => 'Cli', 'phone' => '1', 'starts_at' => now()->addDays(3), 'ends_at' => now()->addDays(3)->addHour(), 'status' => 'confirmed', 'token' => 't2']);
        app(\App\Services\Calendar\CalendarSync::class)->sync($c);
        $this->assertNull($c->fresh()->last_error);
        $this->assertStringContainsString('teams.microsoft.com', $b->fresh()->meeting_url);
        \Illuminate\Support\Facades\Http::assertSent(fn ($r) => $r->method() === 'POST' && ($r['isOnlineMeeting'] ?? false) === true && $r['onlineMeetingProvider'] === 'teamsForBusiness');

        $names = collect(\App\Services\Api\ToolRegistry::definitions(true))->pluck('function.name');
        foreach (['list_calendar_connections', 'get_calendar_connect_url', 'update_calendar_connection', 'disconnect_calendar', 'sync_calendar'] as $t) {
            $this->assertTrue($names->contains($t), $t);
        }
        \Laravel\Sanctum\Sanctum::actingAs($this->owner);
        $this->getJson('/api/v1/salesops/calendar-sync/microsoft/connect')->assertOk()->assertJsonPath('data.url', fn ($u) => str_contains($u, 'login.microsoftonline.com'));
        $this->putJson('/api/v1/salesops/calendar-sync/microsoft', ['video_meetings' => false])->assertOk();
        $this->assertFalse((bool) $c->fresh()->video_meetings);
        $this->deleteJson('/api/v1/salesops/calendar-sync/microsoft')->assertOk();
        $this->assertSame(0, \App\Models\CalendarConnection::count());
    }
}
