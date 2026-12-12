<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Chat;
use App\Models\ChatMessage;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Instance;
use App\Models\StaleDealSetting;
use App\Models\Task;
use App\Models\TeamGoal;
use App\Models\User;
use App\Services\Dashboard\DashboardInsights;
use App\Services\Dashboard\Overview;
use App\Services\Pipeline\SalesPipeline;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

/** The dashboard's reading layer: briefing, health score, key numbers, month pace and goal, deals going cold, funnel, agenda, recent events. */
class DashboardInsightsTest extends TestCase
{
    use CreatesTestSchema;

    private User $owner;
    private Instance $inst;
    private const ALL = ['chat' => true, 'deals' => true, 'tasks' => true, 'contacts' => true, 'campaigns' => true];
    private const MC = ['counts' => ['waiting' => 0, 'late' => 0, 'human' => 0], 'channels' => [], 'alerts' => []];

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTestSchema();
        Redis::spy();
        Carbon::setTestNow('2026-12-10 12:00:00');
        $this->owner = User::create(['name' => 'Marcel Nagm', 'email' => 'd@t.dev', 'username' => 'd', 'password' => 'x']);
        $this->owner->forceFill(['role' => 'admin'])->save();
        $this->owner = $this->owner->fresh();
        $this->inst = Instance::forceCreate(['user_id' => $this->owner->id, 'name' => 'Loja', 'instance_name' => 'loja', 'status' => 'connected']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function contact(string $n = 'Ana', array $x = []): Contact
    {
        return Contact::create($x + ['user_id' => $this->owner->id, 'name' => $n, 'contact' => '55959' . random_int(10000000, 99999999)]);
    }

    private function deal(string $status, float $value, $closed = null, array $x = []): Deal
    {
        $f = app(SalesPipeline::class);
        $d = $f->open($f->defaultFor($this->owner), ['title' => $x['title'] ?? 'Negócio', 'value' => $value, 'contact_id' => ($x['contact_id'] ?? $this->contact()->id)]);
        $d->forceFill(['status' => $status, 'closed_at' => $status === 'open' ? null : ($closed ?? now())])->save();

        return $d->fresh();
    }

    private function age(Deal $d, int $days): void
    {
        DB::table('deals')->where('id', $d->id)->update(['updated_at' => now()->subDays($days)]);
    }

    private function build(array $can = self::ALL, array $mc = self::MC, ?int $only = null): array
    {
        return app(DashboardInsights::class)->build($this->owner, $can, $mc, $only);
    }

    private function health(array $mc, ?array $cold, ?array $stale, ?array $agenda, ?array $send, bool $chat = true): array
    {
        $m = new \ReflectionMethod(DashboardInsights::class, 'health');
        $m->setAccessible(true);

        return $m->invoke(app(DashboardInsights::class), $mc, $cold, $stale, $agenda, $send, $chat);
    }

    // health score ───────────────────────────────────────────────────────────

    public function test_health_score_weights_and_reasons(): void
    {
        $mc = ['counts' => ['waiting' => 4, 'late' => 2, 'human' => 0], 'channels' => []];
        $h = $this->health($mc, ['count' => 0], null, null, null);
        $this->assertSame(73, $h['score'], '(50 x 30 + 100 x 25) / 55');
        $this->assertSame('good', $h['status']);
        $this->assertSame(['response', 'leads'], array_column($h['factors'], 'key'), 'worst first');
        $this->assertSame([50, 100], array_column($h['factors'], 'score'));
        $this->assertSame('Late replies: 2 of 4', $h['factors'][0]['detail']);

        $h = $this->health($mc, ['count' => 3], null, null, null);
        $this->assertSame([50, 70], array_column($h['factors'], 'score'));
        $this->assertSame(59, $h['score']);
        $this->assertSame('attention', $h['status']);

        $h = $this->health(['counts' => ['waiting' => 4, 'late' => 4]] + $mc, ['count' => 12], null, null, null);
        $this->assertSame([0, 0, 0], [$h['score'], $h['factors'][0]['score'], $h['factors'][1]['score']], 'scores never go below 0');
        $this->assertSame('critical', $h['status']);

        $h = $this->health(self::MC, ['count' => 0], null, null, null);
        $this->assertSame([100, 'great'], [$h['score'], $h['status']], 'nobody waiting is a perfect answer score');
    }

    public function test_health_status_boundaries_and_missing_parts(): void
    {
        $at = fn (float $pct) => $this->health(self::MC, null, null, null, ['failure_pct' => $pct], false);
        $this->assertSame([85, 'great'], [$at(3)['score'], $at(3)['status']]);
        $this->assertSame([84, 'good'], [$at(3.2)['score'], $at(3.2)['status']]);
        $this->assertSame([65, 'good'], [$at(7)['score'], $at(7)['status']]);
        $this->assertSame([64, 'attention'], [$at(7.2)['score'], $at(7.2)['status']]);
        $this->assertSame([40, 'attention'], [$at(12)['score'], $at(12)['status']]);
        $this->assertSame([39, 'critical'], [$at(12.2)['score'], $at(12.2)['status']]);
        $this->assertSame(0, $at(50)['score']);
        $none = $this->health(self::MC, null, null, null, null, false);
        $this->assertSame([null, null, []], [$none['score'], $none['status'], $none['factors']], 'no part applies: no score');
        $this->assertSame([], $this->health(self::MC, null, null, null, ['failure_pct' => null], false)['factors'], 'no sends yet: no sending factor');
    }

    public function test_health_every_factor_and_its_weight(): void
    {
        $mc = ['counts' => ['waiting' => 0, 'late' => 0], 'channels' => [['instances' => 2, 'down' => ['A']], ['instances' => 2, 'down' => []], ['instances' => 0, 'down' => ['ghost']]]];
        $h = $this->health($mc, ['count' => 0], ['count' => 3], ['overdue' => 2], ['failure_pct' => 10.0]);
        $by = collect($h['factors'])->keyBy('key');
        $this->assertEquals(['response' => [100, 30], 'leads' => [100, 25], 'channels' => [75, 15], 'tasks' => [80, 15], 'deals' => [70, 15], 'sending' => [50, 10]], $by->map(fn ($f) => [$f['score'], $f['weight']])->all());
        $this->assertSame('Offline: 1 of 4', $by['channels']['detail']);
        $this->assertSame('Overdue tasks: 2', $by['tasks']['detail']);
        $this->assertSame('Idle deals: 3', $by['deals']['detail']);
        $this->assertSame('Failed last week: 10%', $by['sending']['detail']);
        $this->assertSame((int) round((100 * 30 + 100 * 25 + 75 * 15 + 80 * 15 + 70 * 15 + 50 * 10) / 110), $h['score']);
        $this->assertSame(['sending', 'deals', 'channels', 'tasks'], array_slice(array_column($h['factors'], 'key'), 0, 4), 'ordered by score, heavier first on a tie');
    }

    // key numbers ────────────────────────────────────────────────────────────

    public function test_kpis_compare_the_last_14_days_with_the_14_before(): void
    {
        $this->deal('won', 100, now());
        $this->deal('won', 50, now()->subDays(5));
        $this->deal('won', 25, now()->subDays(13)); // first day of the current window
        $this->deal('won', 100, now()->subDays(14)); // last day of the previous window
        $this->deal('won', 40, now()->subDays(27)); // first day of the previous window
        $this->deal('won', 999, now()->subDays(28)); // out
        $this->deal('lost', 999, now()); // not revenue
        $k = collect($this->build()['kpis'])->keyBy('key');

        $this->assertSame([175.0, 140.0, 25.0, 'up', 'money'], [$k['revenue']['now'], $k['revenue']['before'], $k['revenue']['delta_pct'], $k['revenue']['trend'], $k['revenue']['format']]);
        $this->assertSame([3.0, 2.0, 50.0], [$k['deals_won']['now'], $k['deals_won']['before'], $k['deals_won']['delta_pct']]);
        $this->assertCount(14, $k['revenue']['spark']);
        $this->assertSame(100.0, $k['revenue']['spark'][13], 'today is the last point');
        $this->assertSame(50.0, $k['revenue']['spark'][8]);
        $this->assertSame(25.0, $k['revenue']['spark'][0]);
    }

    public function test_kpi_trends_new_down_flat_and_empty(): void
    {
        $k = fn () => collect($this->build(['deals' => true])['kpis'])->keyBy('key')['revenue'];
        $this->assertSame([0.0, 0.0, null, null], [$k()['now'], $k()['before'], $k()['delta_pct'], $k()['trend']]);
        $this->deal('won', 10, now());
        $this->assertSame([null, 'new'], [$k()['delta_pct'], $k()['trend']], 'nothing before: new, no percentage');
        $this->deal('won', 30, now()->subDays(20));
        $this->assertSame([-66.7, 'down'], [$k()['delta_pct'], $k()['trend']]);
        $this->deal('won', 20, now()->subDays(2));
        $this->assertSame([0.0, 'flat'], [$k()['delta_pct'], $k()['trend']]);
    }

    public function test_contact_and_message_numbers_and_who_may_see_them(): void
    {
        $this->contact('N1');
        $this->contact('N2');
        $this->contact('Old')->forceFill(['created_at' => now()->subDays(20)])->save();
        $chat = Chat::forceCreate(['user_id' => $this->owner->id, 'instance_id' => $this->inst->id, 'remote_jid' => '1@s.whatsapp.net', 'phone' => '1', 'name' => 'C', 'last_message_at' => now(), 'last_message_from_me' => false]);
        foreach ([false, false, true] as $me) {
            ChatMessage::create(['chat_id' => $chat->id, 'instance_id' => $this->inst->id, 'user_id' => $this->owner->id, 'message_id' => uniqid(), 'from_me' => $me, 'type' => 'text', 'body' => 'x', 'message_timestamp' => now()]);
        }
        $k = collect($this->build()['kpis'])->keyBy('key');
        $this->assertSame([2.0, 1.0, 100.0], [$k['new_contacts']['now'], $k['new_contacts']['before'], $k['new_contacts']['delta_pct']]);
        $this->assertSame(2.0, $k['messages_in']['now'], 'our own message is not received');

        $this->assertSame(['messages_in'], array_column($this->build(['chat' => true])['kpis'], 'key'));
        $this->assertSame(['new_contacts'], array_column($this->build(['contacts' => true])['kpis'], 'key'));
        $this->assertSame(['revenue', 'deals_won'], array_column($this->build(['deals' => true])['kpis'], 'key'));
        $this->assertSame([], $this->build([])['kpis']);
    }

    // the month ──────────────────────────────────────────────────────────────

    public function test_month_pace_projection_and_comparison_with_last_month(): void
    {
        $this->deal('won', 300, Carbon::parse('2026-12-01 08:00'));
        $this->deal('won', 200, Carbon::parse('2026-12-10 11:59'));
        $this->deal('won', 999, Carbon::parse('2026-12-10 12:00:01')); // later than now: not counted yet
        $this->deal('won', 150, Carbon::parse('2026-11-15 10:00'));
        $this->deal('won', 250, Carbon::parse('2026-11-01 00:00'));
        $this->deal('won', 50, Carbon::parse('2026-11-10 23:59'));
        $this->deal('won', 70, Carbon::parse('2026-11-11 00:00'));
        $this->deal('won', 5000, Carbon::parse('2026-10-31 23:59'));
        $this->deal('open', 777);
        $m = $this->build()['month'];

        $this->assertSame([500.0, 2, 1550.0], [$m['won_value'], $m['won_count'], $m['projected']], '500 in 10 days of 31');
        $this->assertSame([520.0, 300.0, 66.7], [$m['last_month'], $m['last_month_so_far'], $m['vs_last_month_pct']], 'November only; the comparison uses November 1 to 10');
        $this->assertSame([10, 31, null], [$m['day'], $m['days'], $m['goal']]);
    }

    public function test_month_goal_progress(): void
    {
        $this->deal('won', 400, Carbon::parse('2026-12-02 10:00'));
        $g = fn () => $this->build()['month']['goal'];
        TeamGoal::create(['user_id' => $this->owner->id, 'member_id' => 5, 'metric' => 'won_value', 'target' => 1]); // a person's goal is not the team's
        TeamGoal::create(['user_id' => $this->owner->id, 'member_id' => 0, 'metric' => 'deals_won', 'target' => 1]); // another metric
        $this->assertNull($g());
        TeamGoal::create(['user_id' => $this->owner->id, 'member_id' => 0, 'metric' => 'won_value', 'target' => 2000]);
        $goal = $g();
        $this->assertSame([2000.0, 20.0, 1600.0, 21, 76.19], [$goal['target'], $goal['pct'], $goal['remaining'], $goal['days_left'], $goal['needed_per_day']]);
        $this->assertSame([false, false], [$goal['reached'], $goal['on_track']], '400 in 10 days projects to 1240');
        TeamGoal::where('metric', 'won_value')->where('member_id', 0)->update(['target' => 1240]);
        $this->assertSame([false, true], [$g()['reached'], $g()['on_track']], 'exactly on the projected pace is on track');
        TeamGoal::where('metric', 'won_value')->where('member_id', 0)->update(['target' => 400]);
        $this->assertSame([true, 0.0, 100.0], [$g()['reached'], $g()['remaining'], $g()['pct']], 'meeting the goal exactly reaches it');
        $this->deal('won', 100, now());
        $this->assertSame(125.0, $g()['pct']);
        Carbon::setTestNow('2026-12-31 12:00');
        TeamGoal::where('metric', 'won_value')->where('member_id', 0)->update(['target' => 2000]);
        $this->assertSame([0, 1500.0], [$g()['days_left'], $g()['needed_per_day']], 'last day: the whole rest is due today');
    }

    // deals going cold, funnel ───────────────────────────────────────────────

    public function test_stale_deals_use_the_account_setting_and_list_the_biggest(): void
    {
        $this->assertSame([14, 0], [$this->build()['stale_deals']['days'], $this->build()['stale_deals']['count']]);
        $a = $this->deal('open', 100, null, ['title' => 'Pequeno']);
        $b = $this->deal('open', 900, null, ['title' => 'Grande']);
        $c = $this->deal('open', 500, null, ['title' => 'Fresco']);
        $this->deal('won', 5000);
        foreach ([[$a, 20], [$b, 15], [$c, 3]] as [$d, $age]) {
            $this->age($d, $age);
        }
        $s = $this->build()['stale_deals'];
        $this->assertSame([14, 2, 1000.0], [$s['days'], $s['count'], $s['value']]);
        $this->assertSame(['Grande', 'Pequeno'], array_column($s['list'], 'title'), 'biggest first');
        $this->assertSame([15, 900.0], [$s['list'][0]['idle_days'], $s['list'][0]['value']]);

        StaleDealSetting::create(['user_id' => $this->owner->id, 'enabled' => 1, 'days' => 2]);
        $s = $this->build()['stale_deals'];
        $this->assertSame([2, 3], [$s['days'], $s['count']]);
        for ($i = 0; $i < 7; $i++) {
            $this->age($this->deal('open', 1), 30);
        }
        $this->assertCount(5, $this->build()['stale_deals']['list'], 'at most 5 are listed');
        $this->assertSame(10, $this->build()['stale_deals']['count']);
    }

    public function test_funnel_counts_open_deals_per_stage_of_the_main_pipeline(): void
    {
        $this->assertSame([], $this->build()['funnel']['stages'] ?? [], 'before any pipeline exists');
        $f = app(SalesPipeline::class);
        $pipe = $f->defaultFor($this->owner);
        $stages = $pipe->stages()->orderBy('position')->get();
        $f->open($pipe, ['title' => 'a', 'value' => 100], $stages[0]);
        $f->open($pipe, ['title' => 'b', 'value' => 50], $stages[0]);
        $f->open($pipe, ['title' => 'c', 'value' => 10], $stages[1]);
        $won = $f->open($pipe, ['title' => 'w', 'value' => 999], $stages[0]);
        $won->forceFill(['status' => 'won'])->save();
        $other = $f->create($this->owner, 'Outro');
        $f->open($other, ['title' => 'x', 'value' => 777]);

        $fn = $this->build()['funnel'];
        $this->assertSame($pipe->name, $fn['pipeline']);
        $this->assertSame([2, 150.0], [$fn['stages'][0]['count'], $fn['stages'][0]['value']]);
        $this->assertSame([1, 10.0], [$fn['stages'][1]['count'], $fn['stages'][1]['value']]);
        $this->assertSame([3, 160.0], [$fn['open_count'], $fn['open_value']]);
        $this->assertNotContains('won', array_column($fn['stages'], 'kind'));
        $this->assertSame($stages->where('kind', 'open')->count(), count($fn['stages']), 'only the open stages are drawn');
    }

    // agenda, recent events ──────────────────────────────────────────────────

    public function test_agenda_lists_today_by_time_and_counts_what_is_overdue(): void
    {
        $t = fn (string $title, $due, array $x = []) => Task::create(['user_id' => $this->owner->id, 'title' => $title, 'due_at' => $due] + $x);
        $t('Tarde', Carbon::parse('2026-12-10 16:00'));
        $t('Atrasada hoje', Carbon::parse('2026-12-10 09:00'));
        $t('Ontem', Carbon::parse('2026-12-09 23:59'));
        $t('Amanhã', Carbon::parse('2026-12-11 00:00'));
        $t('Feita', Carbon::parse('2026-12-10 10:00'), ['done_at' => now()]);
        $t('Sem prazo', null);
        Task::create(['user_id' => User::create(['name' => 'X', 'email' => 'x@t.dev', 'username' => 'x', 'password' => 'x'])->id, 'title' => 'Alheia', 'due_at' => Carbon::parse('2026-12-10 10:00')]);
        $b = fn ($name, $at, $st = 'confirmed') => DB::table('bookings')->insert(['user_id' => $this->owner->id, 'name' => $name, 'phone' => '1', 'starts_at' => $at, 'ends_at' => $at->copy()->addHour(), 'status' => $st, 'token' => uniqid(), 'created_at' => now(), 'updated_at' => now()]);
        $b('Reunião', Carbon::parse('2026-12-10 14:00'));
        $b('Cancelada', Carbon::parse('2026-12-10 15:00'), 'canceled');
        $b('Amanhã', Carbon::parse('2026-12-11 09:00'));

        $a = $this->build()['agenda'];
        $this->assertSame(1, $a['overdue'], 'only yesterday: today\'s late task is on the agenda');
        $this->assertSame(3, $a['today']);
        $this->assertSame(['Atrasada hoje', 'Reunião', 'Tarde'], array_column($a['items'], 'title'));
        $this->assertSame(['09:00', '14:00', '16:00'], array_column($a['items'], 'time'));
        $this->assertSame([true, false, false], array_column($a['items'], 'late'));
        $this->assertSame(['task', 'booking', 'task'], array_column($a['items'], 'type'));
        for ($i = 0; $i < 10; $i++) {
            $t("Extra $i", Carbon::parse('2026-12-10 18:00'));
        }
        $this->assertCount(8, $this->build()['agenda']['items']);
        $this->assertSame(13, $this->build()['agenda']['today']);
    }

    public function test_recent_events_newest_first_within_7_days(): void
    {
        $old = $this->contact('Antiga');
        $old->forceFill(['created_at' => now()->subDays(30)])->save();
        $this->deal('won', 100, now()->subHours(3), ['title' => 'Ganho', 'contact_id' => $old->id]);
        $this->deal('lost', 50, now()->subHours(1), ['title' => 'Perdido', 'contact_id' => $old->id]);
        $this->deal('won', 9, now()->subDays(8), ['title' => 'Antigo', 'contact_id' => $old->id]);
        $c = $this->contact('Recente');
        $c->forceFill(['created_at' => now()->subMinutes(10)])->save();
        Activity::create(['user_id' => $this->owner->id, 'contact_id' => $c->id, 'type' => 'call', 'notes' => 'Ligou', 'occurred_at' => now()->subMinutes(5)]);
        $r = $this->build()['recent'];

        $this->assertSame(['activity_call', 'contact', 'deal_lost', 'deal_won'], array_column($r, 'type'));
        $this->assertSame(['Ligou', 'Recente', 'Perdido', 'Ganho'], array_column($r, 'title'));
        $this->assertSame([null, null, 50.0, 100.0], array_column($r, 'value'));
        $this->assertSame('5 minutes ago', $r[0]['ago']);
        $this->assertSame(now()->subMinutes(5)->toIso8601String(), $r[0]['at']);
        $this->assertSame(['Recente'], array_column(array_filter($this->build(['contacts' => true])['recent'], fn ($e) => $e['type'] === 'contact'), 'title'));
        $this->assertSame(['activity_call', 'deal_lost', 'deal_won'], array_column($this->build(['deals' => true])['recent'], 'type'), 'activities come with deals or contacts, contacts need contact access');
        $this->assertSame([], $this->build(['chat' => true])['recent']);
        for ($i = 0; $i < 12; $i++) {
            $this->deal('won', 1, now()->subMinutes($i), ['contact_id' => $old->id]);
        }
        $this->assertCount(8, $this->build()['recent']);
    }

    // briefing ───────────────────────────────────────────────────────────────

    public function test_briefing_all_clear_and_ordering(): void
    {
        $this->assertSame(['All clear: nothing needs you right now'], array_column($this->build()['briefing'], 'text'), 'an empty account with every section on has nothing to report');
        $b = $this->build(['chat' => true])['briefing'];
        $this->assertSame(['success'], array_column($b, 'level'));
        $this->assertSame('All clear: nothing needs you right now', $b[0]['text']);
        $this->assertCount(0, array_filter($this->build(['chat' => true], ['alerts' => [['x']]] + self::MC)['briefing'], fn ($x) => str_starts_with($x['text'], 'All clear')), 'an alert on the page means it is not all clear');

        $this->deal('won', 50, now(), ['title' => 'G']);
        $stale = $this->deal('open', 700);
        $this->age($stale, 30);
        Task::create(['user_id' => $this->owner->id, 'title' => 'T', 'due_at' => now()->subDays(2)]);
        Task::create(['user_id' => $this->owner->id, 'title' => 'T2', 'due_at' => now()->addHour()]);
        $chat = Chat::forceCreate(['user_id' => $this->owner->id, 'instance_id' => $this->inst->id, 'remote_jid' => '9@s.whatsapp.net', 'phone' => '9', 'name' => 'Frio', 'last_message_at' => now()->subHours(30), 'last_message_from_me' => false]);

        $b = $this->build()['briefing'];
        $texts = array_column($b, 'text');
        $this->assertContains('Leads waiting more than a day: 1', $texts);
        $this->assertContains('Overdue tasks: 1', $texts);
        $this->assertContains('On today\'s agenda: 1', $texts);
        $this->assertContains('Deals idle for 14 days or more: 1 (700.00)', $texts);
        $this->assertContains('Won today: 1 (50.00)', $texts);
        $order = ['danger' => 0, 'warning' => 1, 'success' => 2, 'info' => 3];
        $levels = array_map(fn ($x) => $order[$x['level']], $b);
        $sorted = $levels;
        sort($sorted);
        $this->assertSame($sorted, $levels, 'most urgent first');
        $this->assertNotContains('All clear: nothing needs you right now', $texts);
        foreach ($b as $x) {
            $this->assertStringNotContainsString('/reports', $x['url'], 'links lead only to pages every role that sees the item can open');
            $this->assertStringStartsWith('http', $x['url']);
            $this->assertStringStartsWith('bi-', $x['icon']);
        }
    }

    public function test_briefing_goal_and_sending_messages(): void
    {
        $this->deal('won', 400, Carbon::parse('2026-12-02 10:00'));
        TeamGoal::create(['user_id' => $this->owner->id, 'member_id' => 0, 'metric' => 'won_value', 'target' => 2000]);
        $find = fn (string $prefix) => collect($this->build()['briefing'])->first(fn ($x) => str_starts_with($x['text'], $prefix));
        $this->assertSame(['warning', 'Month goal: 20% — needs 76.19 per day'], [$find('Month goal')['level'], $find('Month goal')['text']]);
        TeamGoal::where('metric', 'won_value')->update(['target' => 1000]);
        $this->assertSame(['info', 'Month goal: 40%, on track'], [$find('Month goal')['level'], $find('Month goal')['text']]);
        TeamGoal::where('metric', 'won_value')->update(['target' => 400]);
        $this->assertSame(['success', 'Month goal reached: 100%'], [$find('Month goal')['level'], $find('Month goal')['text']]);

        // sending: 10 of 100 failed this week = high risk
        $c = $this->contact();
        for ($i = 0; $i < 100; $i++) {
            DB::table('whatsapp_job')->insert(['endpoint' => 'sendText', 'status' => $i < 10 ? 'erro' : 'processado', 'evolution_status' => 'sent', 'user_id' => $this->owner->id, 'contact_id' => $c->id, 'campaign_id' => 1, 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->assertSame(['danger', 'Sending failures last week: 10%'], [$find('Sending failures')['level'], $find('Sending failures')['text']]);
        DB::table('whatsapp_job')->where('status', 'erro')->limit(5)->update(['status' => 'processado']);
        $this->assertSame('warning', $find('Sending failures')['level'], '5% is a warning');
        DB::table('whatsapp_job')->where('status', 'erro')->update(['status' => 'processado']);
        $this->assertNull($find('Sending failures'), 'healthy sending is not news');
    }

    public function test_best_time_to_send_tip(): void
    {
        $c = $this->contact();
        $at = Carbon::parse('2026-12-09 09:00'); // a Wednesday
        for ($i = 0; $i < 3; $i++) {
            $ct = $this->contact();
            DB::table('whatsapp_job')->insert(['endpoint' => 'sendText', 'status' => 'processado', 'user_id' => $this->owner->id, 'contact_id' => $ct->id, 'campaign_id' => 1, 'created_at' => $at, 'updated_at' => $at]);
            $chat = Chat::forceCreate(['user_id' => $this->owner->id, 'instance_id' => $this->inst->id, 'contact_id' => $ct->id, 'remote_jid' => "$i@s.whatsapp.net", 'phone' => (string) $i, 'name' => 'C', 'last_message_at' => now(), 'last_message_from_me' => false]);
            ChatMessage::create(['chat_id' => $chat->id, 'instance_id' => $this->inst->id, 'user_id' => $this->owner->id, 'message_id' => uniqid(), 'from_me' => false, 'type' => 'text', 'body' => 'x', 'message_timestamp' => $at->copy()->addMinute()])->forceFill(['created_at' => $at->copy()->addMinute()])->save();
        }
        $s = $this->build()['sending'];
        $this->assertSame([3, 9], [$s['best_weekday'], $s['best_hour']]);
        $this->assertContains('Best time to send: Wed 09:00', array_column($this->build()['briefing'], 'text'));
        $this->assertNull($this->build(['chat' => true, 'deals' => true])['sending'], 'campaign access needed');
    }

    // permissions, page, REST and MCP ────────────────────────────────────────

    public function test_nothing_is_built_for_what_a_role_may_not_see(): void
    {
        $o = $this->build([]);
        $this->assertSame([[], null, null, null, null, null, null, null], [$o['kpis'], $o['month'], $o['cold_leads'], $o['stale_deals'], $o['funnel'], $o['agenda'], $o['sending'], $o['health']['score']]);
        $this->assertSame([], $o['recent']);
        $this->assertSame(['All clear: nothing needs you right now'], array_column($o['briefing'], 'text'));
        $this->assertSame('Good afternoon', $o['greeting']);
        foreach ([['2026-12-10 05:59', 'Good morning'], ['2026-12-10 11:59', 'Good morning'], ['2026-12-10 12:00', 'Good afternoon'], ['2026-12-10 17:59', 'Good afternoon'], ['2026-12-10 18:00', 'Good evening'], ['2026-12-10 23:30', 'Good evening']] as [$t, $g]) {
            Carbon::setTestNow($t);
            $this->assertSame($g, $this->build([])['greeting'], $t);
        }
    }

    public function test_cold_leads_respect_an_attendant_who_sees_only_theirs(): void
    {
        $mk = fn ($n, $assigned) => Chat::forceCreate(['user_id' => $this->owner->id, 'instance_id' => $this->inst->id, 'remote_jid' => "$n@s.whatsapp.net", 'phone' => (string) $n, 'name' => "C$n", 'assigned_to' => $assigned, 'last_message_at' => now()->subHours(48), 'last_message_from_me' => false]);
        $mk(1, 7);
        $mk(2, 8);
        $mk(3, null);
        $this->assertSame(3, $this->build()['cold_leads']['count']);
        $this->assertSame(['C1', 'C3'], collect($this->build(self::ALL, self::MC, 7)['cold_leads']['leads'])->pluck('name')->sort()->values()->all());
        $this->assertSame(2, $this->build(self::ALL, self::MC, 7)['cold_leads']['count']);
    }

    public function test_dashboard_page_shows_the_new_blocks_and_escapes_data(): void
    {
        $this->deal('won', 123, now(), ['title' => '<script>alert(1)</script>']);
        $html = $this->actingAs($this->owner)->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('Good afternoon, Marcel', $html);
        $this->assertStringContainsString('CRM health', $html);
        $this->assertStringContainsString('Revenue won', $html);
        $this->assertStringContainsString('Open pipeline', $html);
        $this->assertStringContainsString('Agenda for today', $html);
        $this->assertStringContainsString('What just happened', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringContainsString('polyline', $html, 'sparklines are drawn');
        $this->assertStringContainsString('--p: ', $html);
    }

    public function test_rest_and_mcp_return_the_overview_and_team_roles_limit_it(): void
    {
        $this->deal('won', 100, now());
        Sanctum::actingAs($this->owner);
        $keys = ['greeting', 'briefing', 'health', 'kpis', 'month', 'funnel', 'agenda', 'recent', 'counts', 'queue', 'channels', 'alerts'];
        $j = $this->getJson('/api/v1/dashboard/overview')->assertOk()->assertJsonStructure(['data' => ['insights' => array_slice($keys, 0, 8)]])->json('data');
        $this->assertEquals(100.0, collect($j['insights']['kpis'])->firstWhere('key', 'revenue')['now']);
        $this->assertIsString($j['generated_at']);
        $m = $this->postJson('/api/v1/tools/call', ['name' => 'get_dashboard_overview'])->assertOk()->json('result.data');
        $this->assertSame($j['insights']['health']['score'], $m['insights']['health']['score']);

        $member = fn (string $role, string $u) => tap(User::create(['name' => ucfirst($u), 'email' => "$u@t.dev", 'username' => $u, 'password' => 'x']), fn ($x) => $x->forceFill(['parent_user_id' => $this->owner->id, 'team_role' => $role, 'active' => true])->save())->fresh();
        Sanctum::actingAs($member('agent', 'bia'));
        $a = $this->getJson('/api/v1/dashboard/overview')->assertOk()->json('data.insights');
        $this->assertNotNull($a['month'], 'an attendant works deals');
        $this->assertNull($a['sending'], 'but has no access to campaigns');
        $this->assertEqualsCanonicalizing(['revenue', 'deals_won', 'new_contacts', 'messages_in'], array_column($a['kpis'], 'key'));
        $this->postJson('/api/v1/tools/call', ['name' => 'get_dashboard_overview'])->assertOk();

        Sanctum::actingAs($member('analyst', 'ana'));
        $n = $this->getJson('/api/v1/dashboard/overview')->assertOk()->json('data.insights');
        $this->assertNull($n['month'], 'an analyst has no access to deals');
        $this->assertNull($n['funnel']);
        $this->assertNull($n['stale_deals']);
        $this->assertNull($n['agenda']);
        $this->assertSame(['new_contacts'], array_column($n['kpis'], 'key'));
        $this->assertSame([], $n['recent'] === [] ? [] : array_diff(array_column($n['recent'], 'type'), ['contact']));
        $this->postJson('/api/v1/tools/call', ['name' => 'get_dashboard_overview'])->assertOk();
    }
}
