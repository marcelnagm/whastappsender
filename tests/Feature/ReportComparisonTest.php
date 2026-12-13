<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Deal;
use App\Models\DealItem;
use App\Models\User;
use App\Services\Analytics\ReportCatalog;
use App\Services\Pipeline\SalesPipeline;
use App\Services\Team\TeamRoles;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

/** Putting a report next to an earlier period: the window maths, the change figures, REST, MCP and the page. */
class ReportComparisonTest extends TestCase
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
        $this->owner = User::create(['name' => 'Dono', 'email' => 'd@t.dev', 'username' => 'd', 'password' => 'x']);
        $this->owner->forceFill(['role' => 'admin'])->save();
        $this->owner = $this->owner->fresh();
    }

    private function won(float $price, $closedAt, string $name = 'Kit', string $status = 'won'): Deal
    {
        $c = Contact::create(['user_id' => $this->owner->id, 'name' => 'C', 'contact' => '55959' . random_int(10000000, 99999999)]);
        $f = app(SalesPipeline::class);
        $d = $f->open($f->defaultFor($this->owner), ['title' => 'D', 'value' => $price, 'contact_id' => $c->id]);
        $d->forceFill(['status' => $status, 'closed_at' => $closedAt])->save();
        DealItem::create(['user_id' => $this->owner->id, 'deal_id' => $d->id, 'name' => $name, 'unit_price' => $price, 'quantity' => 1]);

        return $d->fresh();
    }

    public function test_previous_period_is_the_window_right_before_and_the_change_is_computed(): void
    {
        $this->won(300, now()->subDays(5));      // current window (30 d)
        $this->won(100, now()->subDays(40));     // previous window
        $this->won(9999, now()->subDays(80));    // before both: in neither
        $r = app(ReportCatalog::class)->compare('products', $this->owner, 30, 'previous');
        $this->assertSame('300.00', $r['current']['headline']);
        $this->assertSame('100.00', $r['previous']['headline']);
        $this->assertSame(200.0, $r['headline']['change_pct']);
        $this->assertSame('up', $r['headline']['trend']);
        $this->assertSame(30, $r['days']);
        $this->assertSame(now()->subDays(61)->toDateString(), $r['previous_window']['from']);
        $this->assertSame(now()->subDays(31)->toDateString(), $r['previous_window']['to']);
        $d = collect($r['deltas'])->firstWhere('column', 'revenue');
        $this->assertSame(['Kit', 300.0, 100.0, 200.0], [$d['row'], $d['current'], $d['previous'], $d['change_pct']]);
    }

    public function test_same_period_last_year_looks_at_the_same_dates_a_year_back(): void
    {
        $this->won(400, now()->subDays(3));
        $this->won(200, now()->subYear()->subDays(3));
        $this->won(50, now()->subDays(40)); // would be "previous", must not count for "year"
        $r = app(ReportCatalog::class)->compare('products', $this->owner, 30, 'year');
        $this->assertSame('400.00', $r['current']['headline']);
        $this->assertSame('200.00', $r['previous']['headline']);
        $this->assertSame(100.0, $r['headline']['change_pct']);
        $this->assertSame(now()->subYear()->toDateString(), $r['previous_window']['to']);
    }

    public function test_a_fall_is_reported_as_down_and_an_empty_previous_window_has_no_change(): void
    {
        $this->won(100, now()->subDays(5));
        $this->won(400, now()->subDays(40));
        $r = app(ReportCatalog::class)->compare('products', $this->owner, 30);
        $this->assertSame([-75.0, 'down'], [$r['headline']['change_pct'], $r['headline']['trend']]);
        $none = app(ReportCatalog::class)->compare('products', $this->owner, 7, 'year');
        $this->assertNull($none['headline']['change_pct']);
        $this->assertNull($none['headline']['trend']);
        $this->assertSame([], $none['deltas']);
    }

    public function test_an_event_on_the_boundary_between_the_windows_is_not_counted_twice(): void
    {
        $this->won(100, now()->subDays(30)->startOfDay()->subSecond()); // last second of the previous window
        $this->won(10, now()->subDays(30)->startOfDay());               // first second of the current one
        $r = app(ReportCatalog::class)->compare('products', $this->owner, 30);
        $this->assertSame(['10.00', '100.00'], [$r['current']['headline'], $r['previous']['headline']]);
    }

    public function test_every_comparable_card_builds_for_both_modes_and_the_others_are_refused(): void
    {
        foreach (ReportCatalog::COMPARABLE as $k) {
            foreach (ReportCatalog::COMPARE_WITH as $w) {
                $r = app(ReportCatalog::class)->compare($k, $this->owner, 30, $w);
                $this->assertSame(['current', 'previous'], array_values(array_intersect(array_keys($r), ['current', 'previous'])), "$k $w");
            }
        }
        $this->assertFalse(ReportCatalog::comparable('forecast'));
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        app(ReportCatalog::class)->compare('forecast', $this->owner, 30);
    }

    public function test_rest_and_mcp(): void
    {
        Sanctum::actingAs($this->owner);
        $this->won(300, now()->subDays(5));
        $this->won(100, now()->subDays(40));
        $this->getJson('/api/v1/analytics/compare?report=products&days=30&with=previous')->assertOk()->assertJsonPath('data.headline.change_pct', 200)->assertJsonPath('data.with', 'previous');
        $this->getJson('/api/v1/analytics/compare?report=products&days=30')->assertOk()->assertJsonPath('data.with', 'previous');
        $this->getJson('/api/v1/analytics/compare?report=forecast')->assertStatus(422);
        $this->getJson('/api/v1/analytics/compare?report=products&with=decade')->assertStatus(422);
        $this->getJson('/api/v1/analytics/compare')->assertStatus(422);
        $this->assertContains('compare_report', array_column(array_column(\App\Services\Api\ToolRegistry::definitions(true), 'function'), 'name'));
        $this->assertSame('reports', TeamRoles::requiredForTool('compare_report'));
    }

    public function test_the_page_endpoint_adds_the_comparison_only_to_comparable_cards(): void
    {
        $this->won(300, now()->subDays(5));
        $this->won(100, now()->subDays(40));
        $a = $this->actingAs($this->owner)->getJson('/reports/data/products?days=30&compare=previous')->assertOk();
        $a->assertJsonPath('headline', '300.00')->assertJsonPath('compare.previous', '100.00')->assertJsonPath('compare.change_pct', 200)->assertJsonPath('compare.with', 'previous');
        $this->actingAs($this->owner)->getJson('/reports/data/forecast?days=30&compare=previous')->assertOk()->assertJsonMissingPath('compare');
        $this->actingAs($this->owner)->getJson('/reports/data/products?days=30&compare=bogus')->assertOk()->assertJsonMissingPath('compare');
        $this->actingAs($this->owner)->get('/reports?days=30&compare=year')->assertOk()->assertSee('Same period last year');
    }
}
