<?php

namespace Tests\Feature;

use App\Models\Deal;
use App\Models\SalesQuota;
use App\Models\TeamGoal;
use App\Models\User;
use App\Services\Copilot\SalesQuotas;
use App\Services\Pipeline\SalesPipeline;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

/** Sales quotas per person and period: attainment, projection, fallback to flat goals, history, REST/MCP and the tab. */
class SalesQuotaTest extends TestCase
{
    use CreatesTestSchema;

    private User $owner;
    private User $ana;
    private User $beto;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTestSchema();
        Redis::spy();
        Queue::fake();
        Cache::flush();
        Carbon::setTestNow('2026-12-16 10:00:00'); // day 16 of 31
        $this->owner = User::create(['name' => 'Dono', 'email' => 'q@t.dev', 'username' => 'q', 'password' => 'x', 'role' => 'admin'])->fresh();
        foreach (['ana' => 'ana', 'beto' => 'beto'] as $k => $n) {
            $u = User::create(['name' => ucfirst($n), 'email' => "$n@t.dev", 'username' => "$n@t.dev", 'password' => 'x', 'role' => 'user'])->fresh();
            $u->forceFill(['parent_user_id' => $this->owner->id, 'team_role' => 'agent', 'active' => true])->save();
            $this->$k = $u->fresh();
        }
        Sanctum::actingAs($this->owner);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function won(User $by, float $value, string $closed): Deal
    {
        $pipe = app(SalesPipeline::class)->defaultFor($this->owner);
        $d = app(SalesPipeline::class)->open($pipe, ['title' => 'W', 'value' => $value]);
        $d->forceFill(['status' => 'won', 'assigned_to' => $by->id, 'closed_at' => $closed])->save();

        return $d;
    }

    public function test_range_parsing(): void
    {
        $this->assertSame(['2026-10-01', '2026-12-31', '2026-Q4'], [SalesQuotas::range('2026-q4')[0]->toDateString(), SalesQuotas::range('2026-Q4')[1]->toDateString(), SalesQuotas::range('2026-Q4')[2]]);
        $this->assertSame('2026-02-28', SalesQuotas::range('2026-02')[1]->toDateString());
        $this->putJson('/api/v1/quotas', ['period' => '2026-13', 'target' => 10])->assertStatus(422);
        $this->putJson('/api/v1/quotas', ['period' => '2026-Q5', 'target' => 10])->assertStatus(422);
    }

    public function test_set_validation_and_isolation(): void
    {
        $other = User::create(['name' => 'O', 'email' => 'o@t.dev', 'username' => 'o', 'password' => 'x', 'role' => 'admin'])->fresh();
        $this->putJson('/api/v1/quotas', ['member_id' => $other->id, 'period' => '2026-12', 'target' => 100])->assertStatus(422);
        $this->putJson('/api/v1/quotas', ['member_id' => $this->ana->id, 'period' => '2026-12', 'target' => 0])->assertStatus(422);
        $this->putJson('/api/v1/quotas', ['member_id' => $this->ana->id, 'period' => '2026-12', 'target' => 1000])->assertCreated();
        $this->putJson('/api/v1/quotas', ['member_id' => $this->ana->id, 'period' => '2026-12', 'target' => 1500])->assertCreated(); // replaces
        $this->assertSame(1, SalesQuota::count());
        $foreign = SalesQuota::create(['user_id' => $other->id, 'member_id' => 0, 'period' => '2026-12', 'target' => 5]);
        $this->deleteJson("/api/v1/quotas/{$foreign->id}")->assertStatus(404);
    }

    public function test_attainment_per_person_team_sum_and_status(): void
    {
        $this->won($this->ana, 800, '2026-12-05');
        $this->won($this->ana, 200, '2026-12-10');
        $this->won($this->beto, 300, '2026-12-11');
        $this->won($this->beto, 999, '2026-11-30'); // other month
        app(SalesQuotas::class)->set($this->owner, $this->ana->id, '2026-12', 1000);
        app(SalesQuotas::class)->set($this->owner, $this->beto->id, '2026-12', 2000);
        $a = $this->getJson('/api/v1/quotas/attainment?period=2026-12')->assertOk()->json('data');
        $ana = collect($a['people'])->firstWhere('member_id', $this->ana->id);
        $beto = collect($a['people'])->firstWhere('member_id', $this->beto->id);
        $this->assertSame('reached', $ana['status']);
        $this->assertSame(100, $ana['pct']);
        $this->assertEquals(300, $beto['won']);
        $this->assertSame('behind', $beto['status']);
        $this->assertEquals(1700, $beto['missing']);
        $this->assertEquals(3000, $a['team']['target']);
        $this->assertSame('sum_of_people', $a['team']['target_source']);
        $this->assertEquals(1300, $a['team']['won']);
        $this->assertSame(16, $a['days_elapsed']);
        app(SalesQuotas::class)->set($this->owner, 0, '2026-12', 5000);
        $this->assertSame('team_quota', $this->getJson('/api/v1/quotas/attainment?period=2026-12')->json('data.team.target_source'));
    }

    public function test_quarter_and_closed_period_projection_is_what_was_won(): void
    {
        $this->won($this->ana, 400, '2026-10-20');
        $this->won($this->ana, 600, '2026-12-02');
        app(SalesQuotas::class)->set($this->owner, $this->ana->id, '2026-Q4', 2000);
        $q = $this->getJson('/api/v1/quotas/attainment?period=2026-Q4')->assertOk()->json('data.people.0');
        $this->assertEquals(1000, $q['won']);
        $this->assertSame(50, $q['pct']);
        Carbon::setTestNow('2027-02-01 10:00:00');
        $q = $this->getJson('/api/v1/quotas/attainment?period=2026-Q4')->json('data');
        $this->assertSame(0, $q['days_left']);
        $this->assertEquals(1000, $q['people'][0]['projected']);
    }

    public function test_month_falls_back_to_flat_goal(): void
    {
        TeamGoal::create(['user_id' => $this->owner->id, 'member_id' => $this->ana->id, 'metric' => 'won_value', 'target' => 500]);
        $this->won($this->ana, 100, '2026-12-03');
        $p = $this->getJson('/api/v1/quotas/attainment?period=2026-12')->json('data.people.0');
        $this->assertEquals(500, $p['target']);
        $this->assertNull($this->getJson('/api/v1/quotas/attainment?period=2026-Q4')->json('data.people.0.target'));
    }

    public function test_history_mcp_and_permissions(): void
    {
        $this->won($this->ana, 100, '2026-11-03');
        app(SalesQuotas::class)->set($this->owner, $this->ana->id, '2026-11', 200);
        $h = $this->getJson('/api/v1/quotas/attainment?period=2026-12&history=1&member_id=' . $this->ana->id)->json('data.history');
        $this->assertCount(6, $h);
        $nov = collect($h)->firstWhere('period', '2026-11');
        $this->assertSame(50, $nov['pct']);
        $this->postJson('/api/v1/tools/call', ['name' => 'set_sales_quota', 'arguments' => ['period' => '2027-01', 'target' => 10, 'member_id' => $this->beto->id]])->assertSuccessful();
        $this->postJson('/api/v1/tools/call', ['name' => 'list_sales_quotas', 'arguments' => []])->assertSuccessful();
        $this->postJson('/api/v1/tools/call', ['name' => 'get_quota_attainment', 'arguments' => ['period' => '2026-12']])->assertSuccessful()->assertSee('2026-12');
        $this->postJson('/api/v1/tools/call', ['name' => 'get_quota_attainment', 'arguments' => ['period' => '2026-Q4']])->assertSuccessful()->assertSee('2026-Q4')->assertDontSee('"period":"2026-12"', false);
        $id = SalesQuota::first()->id;
        $this->postJson('/api/v1/tools/call', ['name' => 'delete_sales_quota', 'arguments' => ['quota_id' => $id]])->assertSuccessful();
        Sanctum::actingAs($this->ana);
        $this->getJson('/api/v1/quotas')->assertStatus(403); // attendants have no reports permission
        $this->putJson('/api/v1/quotas', ['period' => '2026-12', 'target' => 1])->assertStatus(403);
    }

    public function test_tab_renders(): void
    {
        app(SalesQuotas::class)->set($this->owner, $this->ana->id, '2026-12', 1000);
        $this->actingAs($this->owner)->get('/sales-ops/quotas?period=2026-12')->assertOk()->assertSee('Ana')->assertSee('2026-12');
        $this->actingAs($this->owner)->post(route('salesops.act', 'quota.set'), ['member_id' => $this->beto->id, 'period' => '2026-12', 'target' => 700])->assertRedirect();
        $this->assertSame(2, SalesQuota::count());
    }
}
