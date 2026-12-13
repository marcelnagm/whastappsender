<?php

namespace Tests\Feature;

use App\Models\Chat;
use App\Models\Contact;
use App\Models\DashboardPref;
use App\Models\Deal;
use App\Models\Instance;
use App\Models\OwnerNotificationSetting;
use App\Models\TeamGoal;
use App\Models\User;
use App\Services\Dashboard\DailySummary;
use App\Services\Dashboard\DashboardLayout;
use App\Services\Dashboard\NotificationSettings;
use App\Services\Dashboard\ProactiveAlerts;
use App\Services\Pipeline\SalesPipeline;
use App\Services\Team\TeamRoles;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

/** Daily summary, proactive alerts, dashboard layout and the personal goal block. */
class OwnerNotificationsAndLayoutTest extends TestCase
{
    use CreatesTestSchema;

    private User $owner;
    private Instance $inst;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTestSchema();
        Redis::spy();
        Queue::fake();
        Cache::flush();
        $this->owner = User::create(['name' => 'Dono', 'email' => 'd@t.dev', 'username' => 'd', 'password' => 'x', 'role' => 'admin'])->fresh();
        $this->inst = Instance::create(['user_id' => $this->owner->id, 'name' => 'n', 'instance_name' => 'i', 'status' => 'connected']);
    }

    private function member(string $role, string $n): User
    {
        $u = User::create(['name' => $n, 'email' => $n . '@t.dev', 'username' => $n, 'password' => 'x'])->fresh();
        $u->forceFill(['parent_user_id' => $this->owner->id, 'team_role' => $role, 'active' => true])->save();

        return $u->fresh();
    }

    private function won(float $v, ?int $by, $at = null): Deal
    {
        $c = Contact::create(['user_id' => $this->owner->id, 'name' => 'C', 'contact' => '55959' . random_int(10000000, 99999999)]);
        $f = app(SalesPipeline::class);
        $d = $f->open($f->defaultFor($this->owner), ['title' => 'D', 'value' => $v, 'contact_id' => $c->id]);
        $d->forceFill(['status' => 'won', 'closed_at' => $at ?? now(), 'assigned_to' => $by])->save();

        return $d;
    }

    private function coldChats(int $n): void
    {
        for ($i = 0; $i < $n; $i++) {
            $c = Contact::create(['user_id' => $this->owner->id, 'name' => 'L' . $i, 'contact' => '55959' . random_int(10000000, 99999999)]);
            Chat::create(['user_id' => $this->owner->id, 'instance_id' => $this->inst->id, 'contact_id' => $c->id, 'remote_jid' => $c->contact . '@s.whatsapp.net', 'last_message_from_me' => false, 'last_message_at' => now()->subHours(30)]);
        }
    }

    // ---- layout ------------------------------------------------------------------------------------------------------------

    public function test_layout_keeps_only_known_names_and_completes_the_order(): void
    {
        $l = app(DashboardLayout::class);
        $r = $l->set($this->owner->id, ['activity', 'bogus', 'activity', 'kpis'], ['month', 'bogus', 'month']);
        $this->assertSame(['activity', 'kpis', 'top', 'cards'], $r['sections']);
        $this->assertSame(['month'], $r['hidden']);
        $d = $l->get($this->owner->id + 99);
        $this->assertSame([['top', 'kpis', 'cards', 'activity'], []], [$d['sections'], $d['hidden']]);
        $l->set($this->owner->id, [], []);
        $this->assertSame(0, DashboardPref::count(), 'the default is not stored');
    }

    public function test_layout_is_per_person_and_rest_mcp_work(): void
    {
        $agent = $this->member('agent', 'ag');
        Sanctum::actingAs($this->owner);
        $this->putJson('/api/v1/dashboard/layout', ['sections' => ['kpis'], 'hidden' => ['health']])->assertOk()->assertJsonPath('data.hidden.0', 'health');
        $this->getJson('/api/v1/dashboard/layout')->assertOk()->assertJsonPath('data.sections.0', 'kpis');
        $this->assertSame([], app(DashboardLayout::class)->get($agent->id)['hidden'], 'another person is unaffected');
        $names = array_column(array_column(\App\Services\Api\ToolRegistry::definitions(true), 'function'), 'name');
        foreach (['get_dashboard_layout', 'set_dashboard_layout', 'get_summary_settings', 'update_summary_settings', 'send_daily_summary_now'] as $t) {
            $this->assertContains($t, $names);
        }
        $this->assertSame('any', TeamRoles::requiredForTool('set_dashboard_layout'));
        $this->assertSame('automations', TeamRoles::requiredForTool('update_summary_settings'));
    }

    public function test_the_page_hides_blocks_and_orders_sections(): void
    {
        app(DashboardLayout::class)->set($this->owner->id, ['activity'], ['briefing']);
        $html = $this->actingAs($this->owner)->get('/')->assertOk()->getContent();
        $this->assertStringNotContainsString('Your day in a few lines', $html);
        $this->assertStringContainsString('style="order: 0"', $html);
        $this->assertStringContainsString('Customize dashboard', $html);
    }

    public function test_the_form_saves_and_resets(): void
    {
        $this->actingAs($this->owner)->post('/dashboard/layout', ['sections' => ['cards', 'top'], 'visible' => ['kpis', 'month']])->assertRedirect(route('home.index'));
        $g = app(DashboardLayout::class)->get($this->owner->id);
        $this->assertSame(['cards', 'top'], array_slice($g['sections'], 0, 2));
        $this->assertContains('health', $g['hidden']);
        $this->assertNotContains('kpis', $g['hidden']);
        $this->actingAs($this->owner)->post('/dashboard/layout', ['reset' => 1])->assertRedirect();
        $this->assertSame([], app(DashboardLayout::class)->get($this->owner->id)['hidden']);
    }

    // ---- settings ------------------------------------------------------------------------------------------------------------

    public function test_settings_validation_and_partial_update(): void
    {
        $s = app(NotificationSettings::class);
        $r = $s->save($this->owner->id, ['daily_enabled' => true, 'daily_hour' => 9]);
        $this->assertSame([true, 9, true], [$r['daily_enabled'], $r['daily_hour'], $r['daily_email']]);
        foreach ([['daily_hour' => 24], ['daily_hour' => -1], ['alert_cold_over' => 0], ['alert_cold_over' => 501], ['whatsapp_to' => 'abc'], ['daily_whatsapp' => true]] as $bad) {
            try {
                $s->save($this->owner->id, $bad);
                $this->fail('accepted ' . json_encode($bad));
            } catch (\Illuminate\Validation\ValidationException) {
                $this->assertTrue(true);
            }
        }
        $r = $s->save($this->owner->id, ['daily_whatsapp' => true, 'whatsapp_to' => '+55 (95) 99999-1111']);
        $this->assertSame('+5595999991111', $r['whatsapp_to']);
        $this->assertSame(9, $r['daily_hour'], 'untouched fields stay');
    }

    public function test_settings_over_rest_are_for_those_with_automations_only(): void
    {
        Sanctum::actingAs($this->owner);
        $this->putJson('/api/v1/copilot/summary-settings', ['daily_enabled' => true, 'alert_cold_over' => 3])->assertOk()->assertJsonPath('data.alert_cold_over', 3);
        $this->putJson('/api/v1/copilot/summary-settings', ['daily_hour' => 30])->assertStatus(422);
        $this->getJson('/api/v1/copilot/summary-settings')->assertOk()->assertJsonPath('data.daily_enabled', true);
    }

    public function test_an_attendant_cannot_change_settings(): void
    {
        $this->actingAs($this->member('agent', 'ag'))->post('/summary-settings', ['daily_hour' => 8])->assertForbidden();
    }

    // ---- daily summary ----------------------------------------------------------------------------------------------------------

    public function test_the_summary_text_has_greeting_health_and_the_briefing(): void
    {
        $this->coldChats(2);
        $t = app(DailySummary::class)->text($this->owner);
        $this->assertStringContainsString('Dono', $t['body']);
        $this->assertStringContainsString('CRM health', $t['body']);
        $this->assertStringContainsString('Leads waiting more than a day: 2', $t['body']);
        $this->assertStringContainsString(now()->format('Y-m-d'), $t['subject']);
    }

    public function test_it_goes_out_once_a_day_from_the_chosen_hour_by_email(): void
    {
        OwnerNotificationSetting::for($this->owner->id)->forceFill(['daily_enabled' => true, 'daily_hour' => 8])->save();
        $svc = app(DailySummary::class);
        $this->assertSame(0, $svc->runDue(Carbon::parse('2026-12-15 07:59'))['sent']);
        $this->assertSame(1, $svc->runDue(Carbon::parse('2026-12-15 08:00'))['sent']);
        $this->assertSame(0, $svc->runDue(Carbon::parse('2026-12-15 12:00'))['sent'], 'not twice');
        $this->assertSame(1, $svc->runDue(Carbon::parse('2026-12-16 08:30'))['sent']);
        $this->assertSame(2, $this->mails());
        OwnerNotificationSetting::for($this->owner->id)->forceFill(['daily_enabled' => false])->save();
        $this->assertSame(0, $svc->runDue(Carbon::parse('2026-12-17 09:00'))['sent']);
    }

    public function test_a_whatsapp_summary_without_a_connected_number_fails_once_and_says_why(): void
    {
        $this->inst->forceFill(['status' => 'close'])->save();
        OwnerNotificationSetting::for($this->owner->id)->forceFill(['daily_enabled' => true, 'daily_email' => false, 'daily_whatsapp' => true, 'whatsapp_to' => '5595999991111', 'daily_hour' => 8])->save();
        $svc = app(DailySummary::class);
        $this->assertSame(1, $svc->runDue(Carbon::parse('2026-12-15 09:00'))['failed']);
        $this->assertNotNull(OwnerNotificationSetting::first()->daily_last_error);
        $this->assertSame(0, $svc->runDue(Carbon::parse('2026-12-15 10:00'))['failed'], 'not retried every hour');
    }

    public function test_a_whatsapp_summary_is_queued_through_the_connected_number(): void
    {
        OwnerNotificationSetting::for($this->owner->id)->forceFill(['daily_enabled' => true, 'daily_email' => false, 'daily_whatsapp' => true, 'whatsapp_to' => '+55 95 99999-1111', 'daily_hour' => 8])->save();
        $this->assertSame(1, app(DailySummary::class)->runDue(Carbon::parse('2026-12-15 09:00'))['sent']);
        $m = \App\Models\ChatMessage::first();
        $this->assertTrue((bool) $m->from_me);
        $this->assertStringContainsString('CRM health', $m->body);
        $this->assertSame('5595999991111@s.whatsapp.net', Chat::find($m->chat_id)->remote_jid);
    }

    public function test_send_now_over_rest(): void
    {
        Sanctum::actingAs($this->owner);
        $this->postJson('/api/v1/copilot/summary-settings/send-now')->assertOk()->assertJsonPath('data.sent_on.0', 'email');
        $this->assertSame(1, $this->mails());
    }

    // ---- proactive alerts --------------------------------------------------------------------------------------------------------

    public function test_cold_leads_alert_fires_once_and_rearms(): void
    {
        $s = OwnerNotificationSetting::for($this->owner->id);
        $s->forceFill(['alerts_enabled' => true, 'alert_cold_over' => 2])->save();
        $a = app(ProactiveAlerts::class);
        $this->coldChats(2);
        $this->assertSame([], $a->check($this->owner, $s->fresh()), 'exactly the limit is not over it');
        $this->coldChats(1);
        $w = fn () => array_values(array_filter($a->check($this->owner, $s->fresh()), fn ($m) => str_contains($m, 'waiting')));
        $this->assertCount(1, $w());
        $this->assertSame([], $w(), 'once per event');
        Chat::query()->delete();
        $w();
        $this->coldChats(3);
        $this->assertCount(1, $w(), 're-armed after the problem went away');
    }

    public function test_health_drop_alert_only_when_the_band_gets_worse(): void
    {
        $s = OwnerNotificationSetting::for($this->owner->id);
        $s->forceFill(['alerts_enabled' => true, 'alert_cold_over' => 500, 'alert_state' => ['health' => 'great']])->save();
        $a = app(ProactiveAlerts::class);
        $this->coldChats(8); // leads component falls: the score leaves "great"
        $msgs = $a->check($this->owner, $s->fresh());
        $this->assertTrue(collect($msgs)->contains(fn ($m) => str_contains($m, 'CRM health fell')));
        $this->assertNotSame('great', OwnerNotificationSetting::first()->alert_state['health']);
        $this->assertSame([], array_filter($a->check($this->owner, $s->fresh()), fn ($m) => str_contains($m, 'CRM health fell')), 'same band: silent');
        $s2 = OwnerNotificationSetting::first();
        $s2->forceFill(['alert_state' => ['health' => 'critical']])->save();
        $this->assertSame([], array_filter($a->check($this->owner, $s2->fresh()), fn ($m) => str_contains($m, 'CRM health fell')), 'getting better is not an alert');
    }

    public function test_alerts_by_email_only_when_asked_and_runAll_skips_disabled(): void
    {
        $s = OwnerNotificationSetting::for($this->owner->id);
        $s->forceFill(['alerts_enabled' => true, 'alerts_email' => true, 'alert_cold_over' => 1])->save();
        $this->coldChats(3);
        $this->assertSame(1, app(ProactiveAlerts::class)->runAll());
        $this->assertSame(1, $this->mails());
        $s->forceFill(['alerts_enabled' => false, 'alert_state' => null])->save();
        $this->assertSame(0, app(ProactiveAlerts::class)->runAll());
        $this->artisan('owner:notify')->assertSuccessful();
    }

    // ---- personal goal ---------------------------------------------------------------------------------------------------------

    public function test_my_goal_shows_progress_and_rank_and_hides_others_from_attendants(): void
    {
        $ana = $this->member('agent', 'ana');
        $bia = $this->member('agent', 'bia');
        $this->won(300, $ana->id);
        $this->won(100, $ana->id);
        $this->won(900, $bia->id);
        $this->won(50, $ana->id, now()->subMonths(2)); // another month
        TeamGoal::create(['user_id' => $this->owner->id, 'member_id' => $ana->id, 'metric' => 'won_value', 'target' => 800]);
        $mc = $this->asMember($ana);
        $g = $mc['insights']['my_goal'];
        $this->assertSame([400.0, 800.0, 50, false], [$g['goals'][0]['value'], $g['goals'][0]['target'], $g['goals'][0]['pct'], $g['goals'][0]['reached']]);
        $this->assertSame([2, 2, 2, 400.0], [$g['rank']['position'], $g['rank']['of'], $g['rank']['won'], $g['rank']['won_value']]);
        $this->assertSame([], $g['leaderboard'], 'an attendant does not see the others');
    }

    public function test_the_owner_sees_the_top_three_and_a_person_without_sales_or_goal_sees_nothing(): void
    {
        $ana = $this->member('agent', 'ana');
        $bia = $this->member('agent', 'bia');
        $this->won(300, $ana->id);
        $this->won(900, $bia->id);
        $viewer = $this->member('sender', 'sam');
        $mc = $this->asMember($viewer);
        $this->assertNull($mc['insights']['my_goal']);
        $o = app(\App\Services\Dashboard\Overview::class)->for($this->owner)['insights']['my_goal'];
        $this->assertNull($o['rank']);
        $this->assertSame(['bia', 'ana'], array_column($o['leaderboard'], 'name'));
        $this->assertSame([900.0, 300.0], array_column($o['leaderboard'], 'won_value'));
    }

    private function mails(): int
    {
        return count(app('mail.manager')->mailer()->getSymfonyTransport()->messages());
    }

    private function asMember(User $m): array
    {
        $ctx = app(\App\Services\Team\TeamContext::class);
        $ctx->set($m, $this->owner);
        $r = app(\App\Services\Dashboard\Overview::class)->for($this->owner);
        $ctx->set(null, null);

        return $r;
    }
}
