<?php

namespace Tests\Feature;

use App\Models\Deal;
use App\Models\User;
use App\Services\Reports\ReportBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

/** Custom report builder: whitelist, aggregation, saved reports, CSV, REST/MCP and the page. */
class CustomReportsTest extends TestCase
{
    use CreatesTestSchema;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTestSchema();
        Redis::spy();
        Cache::flush();
        Carbon::setTestNow('2026-12-20 12:00:00');
        $this->owner = User::create(['name' => 'Dono', 'email' => 'd@t.dev', 'username' => 'd', 'password' => 'x', 'role' => 'admin'])->fresh();
        $other = User::create(['name' => 'Outro', 'email' => 'o@t.dev', 'username' => 'o', 'password' => 'x', 'role' => 'admin']);
        $rows = [
            [$this->owner->id, 'Plano A', 100, 'won', 'catalog', '2026-12-10'], [$this->owner->id, 'Plano B', 300, 'won', 'manual', '2026-12-12'],
            [$this->owner->id, 'Plano C', 50, 'lost', 'manual', '2026-11-05'], [$this->owner->id, 'Velho', 999, 'won', 'manual', '2025-01-01'], [$other->id, 'Alheio', 5000, 'won', 'manual', '2026-12-11'],
        ];
        foreach ($rows as [$u, $t, $v, $st, $src, $at]) {
            DB::table('deals')->insert(['user_id' => $u, 'pipeline_id' => 1, 'stage_id' => 1, 'title' => $t, 'value' => $v, 'status' => $st, 'source' => $src, 'created_at' => $at . ' 10:00:00', 'updated_at' => $at . ' 10:00:00']);
        }
        Sanctum::actingAs($this->owner);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_sum_by_status_only_for_the_account_and_period(): void
    {
        $r = app(ReportBuilder::class)->run($this->owner, ['entity' => 'deals', 'metric' => 'sum', 'field' => 'value', 'group_by' => 'status', 'days' => 90, 'order' => 'value']);
        $this->assertSame([['won', 400.0, 2], ['lost', 50.0, 1]], array_map(fn ($x) => [$x['label'], $x['value'], $x['count']], $r['rows']));
        $this->assertSame(450.0, $r['total']);
        $this->assertSame(3, $r['count']);
    }

    public function test_filters_count_average_and_month_buckets(): void
    {
        $b = app(ReportBuilder::class);
        $r = $b->run($this->owner, ['entity' => 'deals', 'metric' => 'count', 'group_by' => 'created_at', 'bucket' => 'month', 'days' => null, 'filters' => [['field' => 'source', 'op' => 'eq', 'value' => 'manual']]]);
        $this->assertSame([['2025-01', 1], ['2026-11', 1], ['2026-12', 1]], array_map(fn ($x) => [$x['label'], $x['count']], $r['rows']));
        $r = $b->run($this->owner, ['entity' => 'deals', 'metric' => 'avg', 'field' => 'value', 'filters' => [['field' => 'status', 'op' => 'eq', 'value' => 'won']], 'days' => 90]);
        $this->assertSame(200.0, $r['total']);
        $this->assertSame('Total', $r['rows'][0]['label']);
        $r = $b->run($this->owner, ['entity' => 'deals', 'metric' => 'count', 'filters' => [['field' => 'closed_at', 'op' => 'null']], 'days' => 90]);
        $this->assertSame(3, $r['count']);
    }

    public function test_labels_for_people_and_whitelist_rejects_everything_else(): void
    {
        DB::table('deals')->where('title', 'Plano A')->update(['assigned_to' => $this->owner->id]);
        $r = app(ReportBuilder::class)->run($this->owner, ['entity' => 'deals', 'group_by' => 'assigned_to', 'days' => 90, 'order' => 'value']);
        $this->assertContains('Dono', array_column($r['rows'], 'label'));

        foreach ([
            ['entity' => 'users'], ['entity' => 'deals', 'group_by' => 'password'], ['entity' => 'deals', 'metric' => 'sum', 'field' => 'title'],
            ['entity' => 'deals', 'filters' => [['field' => 'id; drop table deals', 'op' => 'eq', 'value' => '1']]], ['entity' => 'deals', 'filters' => [['field' => 'status', 'op' => 'like', 'value' => '%']]],
            ['entity' => 'deals', 'date_field' => 'title'], ['entity' => 'deals', 'metric' => 'max'],
        ] as $bad) {
            $this->postJson('/api/v1/custom-reports/preview', $bad)->assertStatus(422);
        }
        $this->assertSame(5, DB::table('deals')->count());
    }

    public function test_save_run_csv_delete_over_rest_and_mcp(): void
    {
        $id = $this->postJson('/api/v1/custom-reports', ['name' => 'Valor por origem', 'entity' => 'deals', 'metric' => 'sum', 'field' => 'value', 'group_by' => 'source', 'days' => 90])->assertCreated()->json('data.id');
        $this->getJson('/api/v1/custom-reports')->assertOk()->assertJsonPath('data.reports.0.name', 'Valor por origem')->assertJsonStructure(['data' => ['options' => ['entities']]]);
        $this->getJson("/api/v1/custom-reports/$id/run")->assertOk()->assertJsonPath('data.total', 450);
        $csv = $this->get("/api/v1/custom-reports/$id/run?format=csv")->assertOk()->getContent();
        $this->assertStringContainsString('catalog,100,1', $csv);
        $this->postJson('/api/v1/tools/call', ['name' => 'run_custom_report', 'arguments' => ['entity' => 'deals', 'metric' => 'count', 'days' => 90]])->assertOk();
        $this->postJson('/api/v1/tools/call', ['name' => 'run_saved_report', 'arguments' => ['report_id' => $id]])->assertOk();
        $this->assertSame('reports', \App\Services\Team\TeamRoles::requiredForTool('save_custom_report'));
        $this->deleteJson("/api/v1/custom-reports/$id")->assertOk();
        $this->getJson("/api/v1/custom-reports/$id/run")->assertNotFound();
    }

    public function test_csv_neutralises_formulas_and_page_works(): void
    {
        $csv = ReportBuilder::csv(['rows' => [['label' => '=HYPERLINK("x")', 'value' => 1, 'count' => 1]]]);
        $this->assertStringContainsString("\"'=HYPERLINK", $csv);
        $this->get('/custom-reports')->assertOk()->assertSee('crEntity', false);
        $this->postJson('/custom-reports/preview', ['entity' => 'deals', 'metric' => 'count', 'days' => 90])->assertOk()->assertJsonPath('data.total', 3);
        $this->postJson('/custom-reports', ['name' => 'X', 'entity' => 'tickets', 'metric' => 'count'])->assertCreated();
    }
}
