<?php

namespace Tests\Feature;

use App\Models\Chat;
use App\Models\ChatMessage;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Instance;
use App\Models\PipelineStage;
use App\Models\Proposal;
use App\Models\User;
use App\Services\Analytics\AgentWorkload;
use App\Services\Analytics\CohortRetention;
use App\Services\Analytics\CustomerLtv;
use App\Services\Analytics\LeadSources;
use App\Services\Analytics\PeakHours;
use App\Services\Analytics\PipelineVelocity;
use App\Services\Analytics\ProposalFollowups;
use App\Services\Analytics\ResponseLeaderboard;
use App\Services\Analytics\RevenueConcentration;
use App\Services\Analytics\StageFunnel;
use App\Services\Pipeline\SalesPipeline;
use App\Services\Team\TeamRoles;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

/** The ten read-only analytics reports (services, REST, MCP tools and team roles). */
class AnalyticsTest extends TestCase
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

    private function contact(string $n = 'Ana'): Contact
    {
        return Contact::create(['user_id' => $this->owner->id, 'name' => $n, 'contact' => '55959' . random_int(10000000, 99999999)]);
    }

    private function deal(Contact $c, string $status, float $value, array $extra = []): Deal
    {
        $f = app(SalesPipeline::class);
        $d = $f->open($f->defaultFor($this->owner), ['title' => 'D', 'value' => $value, 'contact_id' => $c->id]);
        $d->forceFill(array_merge(['status' => $status, 'closed_at' => $status === 'open' ? null : now()], $extra))->save();

        return $d->fresh();
    }

    private function chat(?Contact $c = null, array $extra = []): Chat
    {
        $c ??= $this->contact();

        return Chat::create(array_merge(['user_id' => $this->owner->id, 'instance_id' => $this->inst->id, 'contact_id' => $c->id, 'remote_jid' => $c->contact . '@s.whatsapp.net', 'name' => $c->name], $extra));
    }

    private function msg(Chat $chat, bool $fromMe, $at, array $extra = []): ChatMessage
    {
        $m = ChatMessage::create(array_merge(['chat_id' => $chat->id, 'instance_id' => $this->inst->id, 'user_id' => $chat->user_id, 'message_id' => uniqid(), 'from_me' => $fromMe, 'type' => 'text', 'body' => 'x', 'message_timestamp' => $at], $extra));
        $m->forceFill(['created_at' => $at])->save();

        return $m;
    }

    private function tool(string $name, array $args = [])
    {
        Sanctum::actingAs($this->owner);

        return $this->postJson('/api/v1/tools/call', ['name' => $name, 'arguments' => $args]);
    }

    public function test_velocity_and_funnel(): void
    {
        $c = $this->contact();
        $won = $this->deal($c, 'won', 100, ['created_at' => now()->subDays(10)]);
        $this->deal($c, 'lost', 50);
        $stage = PipelineStage::where('user_id', $this->owner->id)->orderBy('position')->get();
        DB::table('deal_stage_entries')->delete();
        DB::table('deal_stage_entries')->insert(['deal_id' => $won->id, 'user_id' => $this->owner->id, 'pipeline_id' => $won->pipeline_id, 'stage_id' => $stage[0]->id, 'entered_at' => now()->subDays(10), 'left_at' => now()->subDays(6)]);
        DB::table('deal_stage_entries')->insert(['deal_id' => $won->id, 'user_id' => $this->owner->id, 'pipeline_id' => $won->pipeline_id, 'stage_id' => $stage[1]->id, 'entered_at' => now()->subDays(6), 'left_at' => now()->subDays(5)]);

        $v = app(PipelineVelocity::class)->report($this->owner->id);
        $this->assertSame(1, $v['won_deals']);
        $this->assertEqualsWithDelta(10, $v['won_cycle_days'], 0.1);
        $this->assertSame($stage[0]->name, $v['slowest_stage']);
        $this->assertEqualsWithDelta(4, $v['stages'][0]['avg_days'], 0.1);

        $f = app(StageFunnel::class)->report($this->owner->id);
        $this->assertSame(1, $f['stages'][0]['reached']);
        $this->assertSame(100, $f['stages'][1]['from_previous_pct']);
        $this->assertSame(50, $f['win_rate_pct']);
        $this->assertSame(2, $f['created']);
    }

    public function test_ltv_reports_the_latest_purchase_and_clamps_the_ranking_size(): void
    {
        $a = $this->contact('A');
        $this->deal($a, 'won', 100, ['closed_at' => now()->subDays(40)]);
        $this->deal($a, 'won', 100, ['closed_at' => now()->subDays(2)]);
        foreach (range(1, 60) as $i) {
            $this->deal($this->contact("C$i"), 'won', 10 + $i);
        }

        $l = app(CustomerLtv::class);
        $this->assertSame(now()->subDays(2)->toDateString(), collect($l->report($this->owner->id, 100)['top'])->firstWhere('name', 'A')['last_purchase'], 'the newest purchase, not the oldest');
        $this->assertCount(50, $l->report($this->owner->id, 100)['top'], 'at most 50 customers are listed');
        $this->assertNotContains(null, array_column($l->report($this->owner->id, 100)['top'], 'name'), 'every listed customer has its name');
        $this->assertNotContains(null, array_column($l->report($this->owner->id, 5)['top'], 'name'));
        $this->assertCount(1, $l->report($this->owner->id, 0)['top'], 'at least one customer is listed');
        $this->assertCount(5, $l->report($this->owner->id, 5)['top']);
        $this->assertSame(61, $l->report($this->owner->id)['customers'], 'the totals always cover every customer');
    }

    public function test_ltv_sources_and_concentration(): void
    {
        $a = $this->contact('A');
        $b = $this->contact('B');
        $this->deal($a, 'won', 800, ['origin' => 'WhatsApp']);
        $this->deal($a, 'won', 100, ['origin' => 'WhatsApp']);
        $this->deal($b, 'won', 100, ['origin' => 'Site']);
        $this->deal($b, 'lost', 100, ['origin' => 'Site']);

        $l = app(CustomerLtv::class)->report($this->owner->id);
        $this->assertSame(2, $l['customers']);
        $this->assertSame(1000.0, $l['revenue']);
        $this->assertSame(500.0, $l['avg_ltv']);
        $this->assertSame(50, $l['repeat_rate_pct']);
        $this->assertSame('A', $l['top'][0]['name']);

        $s = app(LeadSources::class)->report($this->owner->id);
        $this->assertSame('WhatsApp', $s['best_source']);
        $site = collect($s['sources'])->firstWhere('source', 'Site');
        $this->assertSame(50, $site['win_rate_pct']);

        $c = app(RevenueConcentration::class)->report($this->owner->id);
        $this->assertSame(90.0, $c['top1_pct']);
        $this->assertSame('high', $c['risk']);
        $this->assertSame(1, $c['customers_for_80pct']);
        $this->assertNull(app(RevenueConcentration::class)->report(User::create(['name' => 'Z', 'email' => 'z@t.dev', 'username' => 'z', 'password' => 'x'])->id)['risk']);
    }

    public function test_peak_hours_and_response_leaderboard(): void
    {
        $agent = User::create(['name' => 'Bia', 'email' => 'b@t.dev', 'username' => 'b', 'password' => 'x'])->fresh();
        $agent->forceFill(['parent_user_id' => $this->owner->id, 'team_role' => 'agent', 'active' => true])->save();
        $chat = $this->chat();
        $t = now()->subDay()->setTime(14, 0);
        $this->msg($chat, false, $t);
        $this->msg($chat, true, $t->copy()->addMinutes(10), ['sent_by' => $agent->id]);
        $this->msg($chat, false, $t->copy()->addMinutes(30));
        $this->msg($chat, true, $t->copy()->addMinutes(32), ['sent_by' => $agent->id]);
        $other = $this->chat();
        $this->msg($other, false, $t);

        $p = app(PeakHours::class)->report($this->owner->id);
        $this->assertSame(3, $p['messages']);
        $this->assertSame(14, $p['busiest_hour']);
        $this->assertSame($t->dayOfWeek, $p['busiest_weekday']);
        $this->assertSame(3, $p['top_slots'][0]['messages']);

        $r = app(ResponseLeaderboard::class)->report($this->owner->id);
        $this->assertSame(1, $r['unanswered_turns']);
        $this->assertSame('Bia', $r['fastest']);
        $this->assertSame(2, $r['members'][0]['replies']);
        $this->assertSame(6.0, $r['members'][0]['avg_minutes']);
        $this->assertSame(2.0, $r['members'][0]['median_minutes'], 'waits of 2 and 10 minutes: the lower middle one');

        $w = app(AgentWorkload::class)->report($this->owner->id);
        $this->assertSame(2, $w['unassigned']['open_chats']);
        $this->assertCount(2, $w['members']);
    }

    public function test_workload_counts_assigned_chats_and_deals(): void
    {
        $agent = User::create(['name' => 'Bia', 'email' => 'b@t.dev', 'username' => 'b', 'password' => 'x'])->fresh();
        $agent->forceFill(['parent_user_id' => $this->owner->id, 'team_role' => 'agent', 'active' => true])->save();
        $this->chat(null, ['assigned_to' => $agent->id, 'unread_count' => 3]);
        $this->chat(null, ['assigned_to' => $agent->id, 'closed_at' => now()]);
        $this->deal($this->contact(), 'open', 500, ['assigned_to' => $agent->id]);
        $w = app(AgentWorkload::class)->report($this->owner->id);
        $bia = collect($w['members'])->firstWhere('name', 'Bia');
        $this->assertSame(1, $bia['open_chats']);
        $this->assertSame(3, $bia['unread']);
        $this->assertSame(500.0, $bia['open_value']);
        $this->assertSame('Bia', $w['busiest']);
    }

    public function test_workload_leaves_out_team_members_who_are_switched_off(): void
    {
        $off = User::create(['name' => 'Off', 'email' => 'o@t.dev', 'username' => 'o', 'password' => 'x'])->fresh();
        $off->forceFill(['parent_user_id' => $this->owner->id, 'team_role' => 'agent', 'active' => false])->save();
        $on = User::create(['name' => 'On', 'email' => 'n@t.dev', 'username' => 'n', 'password' => 'x'])->fresh();
        $on->forceFill(['parent_user_id' => $this->owner->id, 'team_role' => 'agent', 'active' => true])->save();

        $names = collect(app(AgentWorkload::class)->report($this->owner->id)['members'])->pluck('name')->all();
        $this->assertContains('On', $names);
        $this->assertContains('Dono', $names, 'the owner is always listed');
        $this->assertNotContains('Off', $names);
    }

    /** Exactly on the lines: 40 % is already "high", 20 % already "medium", and the 80 % mark counts when it is reached, not only when passed. */
    public function test_revenue_concentration_boundaries(): void
    {
        $mk = function (array $values) {
            foreach ($values as $v) {
                $this->deal($this->contact(), 'won', $v);
            }
        };
        $c = app(RevenueConcentration::class);

        $mk([40, 40, 20]);
        $r = $c->report($this->owner->id);
        $this->assertSame(40.0, $r['top1_pct']);
        $this->assertSame('high', $r['risk'], '40 % is the first high value');
        $this->assertSame(2, $r['customers_for_80pct'], 'two customers reach exactly 80 %');

        DB::table('deals')->delete();
        $mk([20, 20, 20, 20, 20]);
        $r = $c->report($this->owner->id);
        $this->assertSame('medium', $r['risk'], '20 % is the first medium value');
        $this->assertSame(4, $r['customers_for_80pct']);

        DB::table('deals')->delete();
        $mk([10, 10, 10, 10, 10, 10, 10, 10, 10, 10]);
        $this->assertSame('low', $c->report($this->owner->id)['risk']);

        DB::table('deals')->delete();
        $this->assertNull($c->report($this->owner->id)['risk']);
        $this->assertNull($c->report($this->owner->id)['customers_for_80pct'], 'no revenue, no number');
    }

    public function test_proposal_followups_respect_the_requested_size(): void
    {
        $d = $this->deal($this->contact(), 'open', 300);
        foreach ([6, 5, 4, 3, 2] as $days) {
            Proposal::create(['user_id' => $this->owner->id, 'deal_id' => $d->id, 'number' => random_int(1, 99999), 'token' => bin2hex(random_bytes(20)), 'title' => 'P', 'items' => [], 'total' => 100, 'status' => 'sent', 'sent_at' => now()->subDays($days)]);
        }
        $f = app(ProposalFollowups::class);
        $this->assertCount(2, $f->list($this->owner->id, 1, 2)['proposals'], 'limit 2 of the 5 waiting');
        $this->assertCount(1, $f->list($this->owner->id, 1, 0)['proposals'], 'at least one is listed');
        $this->assertSame(5, $f->list($this->owner->id, 1, 50)['count']);
        $this->assertSame(3, $f->list($this->owner->id, 4)['count'], 'waiting at least 4 days: the ones sent 6, 5 and 4 days ago');
        $this->assertSame(1, $f->list($this->owner->id, 0)['after_days'], 'the number of days is kept between 1 and 90');
        $this->assertSame(90, $f->list($this->owner->id, 500)['after_days']);
    }

    public function test_report_cards_say_so_when_there_is_nothing_to_show_instead_of_printing_zeros(): void
    {
        $cat = app(\App\Services\Analytics\ReportCatalog::class);
        foreach (['velocity', 'funnel', 'cohorts', 'concentration', 'peak', 'sentiment'] as $key) {
            $this->assertSame('—', $cat->build($key, $this->owner)['headline'], "$key with no data");
        }
    }

    public function test_concentration_card_splits_the_revenue_into_consistent_slices(): void
    {
        foreach ([50, 30, 10, 5, 3, 2] as $v) {
            $this->deal($this->contact(), 'won', $v);
        }
        $card = app(\App\Services\Analytics\ReportCatalog::class)->build('concentration', $this->owner);

        $this->assertSame('50%', $card['headline']);
        $this->assertSame(['top 1', 'top 2-5', 'top 6-10', 'others'], $card['chart']['labels']);
        $data = $card['chart']['datasets'][0]['data'];
        $this->assertEqualsWithDelta([50.0, 48.0, 2.0, 0.0], $data, 0.11, 'top 1, the next four, the 6th to 10th, the rest');
        $this->assertEqualsWithDelta(100.0, array_sum($data), 0.2, 'the slices add up to the whole');
        $this->assertGreaterThanOrEqual(0, min($data));
    }

    public function test_cohort_card_shows_the_retention_of_the_latest_cohort_over_the_whole_window(): void
    {
        $a = $this->contact('A');
        $b = $this->contact('B');
        $this->deal($a, 'won', 10, ['closed_at' => now()->subMonthNoOverflow()]);
        $this->deal($a, 'won', 10, ['closed_at' => now()]);
        $this->deal($b, 'won', 10, ['closed_at' => now()->subMonthNoOverflow()]);

        $card = app(\App\Services\Analytics\ReportCatalog::class)->build('cohorts', $this->owner);
        $this->assertSame('50%', $card['headline'], 'one of the two customers of last month came back');
        $this->assertSame(['0', '1', '2', '3', '4', '5'], array_map('strval', $card['chart']['labels']), 'one point per month of the 6-month window');
        $last = collect($card['rows'])->first(fn ($r) => (int) $r[1] === 2);
        $this->assertSame('100% / 50%', $last[2], 'months that have not happened yet are not listed as 0%');
        $this->assertSame(
            '—',
            app(\App\Services\Analytics\ReportCatalog::class)->build('cohorts', User::create(['name' => 'Vazio', 'email' => 'v@t.dev', 'username' => 'v', 'password' => 'x', 'role' => 'admin'])->fresh())['headline'],
            'no customers: no headline'
        );
    }

    public function test_ltv_card_names_customers_and_reports_the_repeat_rate(): void
    {
        $this->assertNull(app(\App\Services\Analytics\ReportCatalog::class)->build('ltv', $this->owner)['note'], 'nobody bought yet: no rate to quote');

        $a = $this->contact('Ana');
        $this->deal($a, 'won', 100);
        $this->deal($a, 'won', 100);
        $this->deal($this->contact('Bob'), 'won', 50);
        $card = app(\App\Services\Analytics\ReportCatalog::class)->build('ltv', $this->owner);

        $this->assertSame('50%', $card['note']);
        $this->assertSame(['Ana', 'Bob'], $card['chart']['labels']);
        $this->assertSame('Ana', $card['rows'][0][0]);
    }

    public function test_concentration_card_others_slice_is_what_is_left_after_the_top_ten(): void
    {
        foreach (array_merge([20], array_fill(0, 8, 10), [5, 5, 5]) as $v) { // 12 customers, 115 in total
            $this->deal($this->contact(), 'won', $v);
        }
        $card = app(\App\Services\Analytics\ReportCatalog::class)->build('concentration', $this->owner);
        $data = $card['chart']['datasets'][0]['data'];

        $this->assertEqualsWithDelta(8.7, $data[3], 0.2, 'the two smallest customers are 10 of 115');
        $this->assertEqualsWithDelta(100.0, array_sum($data), 0.3);
    }

    public function test_proposal_followups(): void
    {
        $d = $this->deal($this->contact(), 'open', 300);
        $mk = fn (array $x) => Proposal::create(array_merge(['user_id' => $this->owner->id, 'deal_id' => $d->id, 'number' => random_int(1, 99999), 'token' => bin2hex(random_bytes(20)), 'title' => 'P', 'items' => [], 'total' => 300], $x));
        $mk(['status' => 'sent', 'sent_at' => now()->subDays(6)]);
        $mk(['status' => 'viewed', 'sent_at' => now()->subDays(4), 'viewed_at' => now()->subDays(3)]);
        $mk(['status' => 'sent', 'sent_at' => now()->subDay()]);
        $mk(['status' => 'accepted', 'sent_at' => now()->subDays(9), 'answered_at' => now()->subDays(8)]);

        $r = app(ProposalFollowups::class)->list($this->owner->id, 3);
        $this->assertSame(2, $r['count']);
        $this->assertSame(600.0, $r['value_at_stake']);
        $this->assertSame('not_viewed', $r['proposals'][0]['state']);
        $this->assertSame('viewed_no_answer', $r['proposals'][1]['state']);
    }

    public function test_cohort_retention(): void
    {
        $a = $this->contact('A');
        $b = $this->contact('B');
        $this->deal($a, 'won', 10, ['closed_at' => now()->subMonthNoOverflow()]);
        $this->deal($a, 'won', 10, ['closed_at' => now()]);
        $this->deal($b, 'won', 10, ['closed_at' => now()->subMonthNoOverflow()]);

        $r = app(CohortRetention::class)->report($this->owner->id, 3);
        $cohort = collect($r['cohorts'])->firstWhere('cohort', now()->subMonthNoOverflow()->format('Y-m'));
        $this->assertSame(2, $cohort['customers']);
        $this->assertSame([100, 50], $cohort['retention_pct']);
        $this->assertCount(3, $r['cohorts']);
    }

    public function test_rest_endpoints_mcp_tools_and_roles(): void
    {
        $this->deal($this->contact(), 'won', 100, ['origin' => 'Site']);
        Sanctum::actingAs($this->owner);
        foreach (['velocity', 'funnel', 'ltv', 'sources', 'peak-hours', 'response-times', 'workload', 'proposals/followups', 'cohorts', 'concentration'] as $path) {
            $this->getJson('/api/v1/analytics/' . $path)->assertOk()->assertJsonStructure(['data']);
        }
        $this->getJson('/api/v1/analytics/ltv?limit=1')->assertJsonPath('data.customers', 1);
        $this->getJson('/api/v1/analytics/sources?days=2')->assertOk()->assertJsonPath('data.days', 7);

        $names = ['get_pipeline_velocity', 'get_stage_funnel', 'get_customer_ltv', 'get_lead_sources', 'get_peak_hours', 'get_response_leaderboard', 'get_agent_workload', 'list_proposal_followups', 'get_cohort_retention', 'get_revenue_concentration'];
        foreach ($names as $n) {
            $this->tool($n)->assertOk()->assertJsonStructure(['result' => ['data']]);
            $this->assertSame('reports', TeamRoles::requiredForTool($n), $n);
        }
        $this->tool('get_customer_ltv')->assertJsonPath('result.data.revenue', 100);
    }

    public function test_analytics_are_closed_to_roles_without_reports(): void
    {
        $agent = User::create(['name' => 'Bia', 'email' => 'b@t.dev', 'username' => 'b', 'password' => 'x'])->fresh();
        $agent->forceFill(['parent_user_id' => $this->owner->id, 'team_role' => 'agent', 'active' => true])->save();
        Sanctum::actingAs($agent);
        $this->getJson('/api/v1/analytics/ltv')->assertForbidden();
        $analyst = User::create(['name' => 'Ana', 'email' => 'a@t.dev', 'username' => 'a', 'password' => 'x'])->fresh();
        $analyst->forceFill(['parent_user_id' => $this->owner->id, 'team_role' => 'analyst', 'active' => true])->save();
        Sanctum::actingAs($analyst);
        $this->getJson('/api/v1/analytics/ltv')->assertOk();
    }
}
