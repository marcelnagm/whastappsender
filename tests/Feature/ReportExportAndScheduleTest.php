<?php

namespace Tests\Feature;

use App\Models\ReportSchedule;
use App\Models\User;
use App\Services\Analytics\ReportExport;
use App\Services\Analytics\ReportScheduler;
use App\Support\MiniPdf;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

/** Report files (CSV, PDF) and reports sent by e-mail on a rhythm. */
class ReportExportAndScheduleTest extends TestCase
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

    public function test_csv_has_bom_header_rows_and_neutralises_formulas(): void
    {
        $csv = app(ReportExport::class)->csv(['columns' => ['stage_name', 'value'], 'rows' => [['=HYPERLINK("x")', 12.5], ['-5', 'a "q"'], ['+cmd', null], ['Ana, Bia', '@x']]]);
        $this->assertStringStartsWith("\xEF\xBB\xBF" . '"Stage name","Value"' . "\r\n", $csv);
        $this->assertStringContainsString('"\'=HYPERLINK(""x"")","12.5"', $csv);
        $this->assertStringContainsString('"-5","a ""q"""', $csv, 'a number is not a formula');
        $this->assertStringContainsString('"\'+cmd",""', $csv);
        $this->assertStringContainsString('"Ana, Bia","\'@x"', $csv);
    }

    public function test_pdf_is_a_valid_multi_page_document_with_the_text(): void
    {
        $p = new MiniPdf('Título (a) ação', '30 dias');
        $rows = [];
        for ($i = 0; $i < 90; $i++) {
            $rows[] = ['Linha ' . $i, 'João', $i];
        }
        $pdf = $p->headline('1.234,00')->line('nota')->table(['A', 'B', 'C'], $rows)->render();
        $this->assertStringStartsWith('%PDF-1.4', $pdf);
        $this->assertStringEndsWith("%%EOF\n", $pdf);
        $this->assertGreaterThan(1, preg_match_all('#/Type /Page /#', $pdf));
        $this->assertStringContainsString('Linha 89', $pdf);
        $this->assertStringContainsString('\\(a\\)', $pdf, 'parentheses are escaped');
        preg_match('/startxref\n(\d+)/', $pdf, $m);
        $this->assertSame('xref', substr($pdf, (int) $m[1], 4), 'the xref offset is right');
    }

    public function test_export_of_each_visible_report_works_in_both_formats_and_unknown_ones_404(): void
    {
        $svc = app(ReportExport::class);
        foreach (['sellers', 'products', 'forecast'] as $k) {
            $this->assertStringStartsWith("\xEF\xBB\xBF", $svc->make($k, $this->owner, 'csv', 30)['content']);
            $this->assertStringStartsWith('%PDF', $svc->make($k, $this->owner, 'pdf', 30)['content']);
        }
        $f = $svc->make('sellers', $this->owner, 'csv', 30);
        $this->assertSame('sellers-' . now()->format('Ymd') . '-30d.csv', $f['filename']);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);
        $svc->make('nope', $this->owner, 'csv');
    }

    public function test_the_admin_only_report_is_not_exportable_by_others(): void
    {
        $u = User::create(['name' => 'U', 'email' => 'u@t.dev', 'username' => 'u', 'password' => 'x'])->fresh();
        $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);
        app(ReportExport::class)->make('revenue', $u, 'csv');
    }

    public function test_rest_mcp_and_page_downloads(): void
    {
        Sanctum::actingAs($this->owner);
        $this->get('/api/v1/analytics/export?report=sellers&format=csv')->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $this->get('/api/v1/analytics/export?report=sellers&format=pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->getJson('/api/v1/analytics/export/json?report=sellers&format=pdf')->assertOk()->assertJsonPath('data.encoding', 'base64');
        $this->getJson('/api/v1/analytics/export/json?report=sellers')->assertOk()->assertJsonPath('data.encoding', 'utf-8')->assertJsonPath('data.mime', 'text/csv');
        $this->getJson('/api/v1/analytics/export?report=sellers&format=xls')->assertStatus(422);
        $this->getJson('/api/v1/analytics/export?report=nope')->assertNotFound();
        $names = array_column(array_column(\App\Services\Api\ToolRegistry::definitions(true), 'function'), 'name');
        foreach (['export_report', 'list_report_schedules', 'create_report_schedule', 'delete_report_schedule'] as $t) {
            $this->assertContains($t, $names);
        }
        $this->actingAs($this->owner)->get('/reports/export/sellers?format=csv&days=30&compare=previous')->assertOk()->assertHeader('Content-Disposition');
        $this->actingAs($this->owner)->get('/reports')->assertOk()->assertSee('Scheduled reports')->assertSee('reports/export/sellers');
    }

    public function test_schedules_are_validated_and_scoped_to_the_account(): void
    {
        Sanctum::actingAs($this->owner);
        $ok = ['report' => 'sellers', 'frequency' => 'weekly', 'recipients' => ['A@x.com', 'a@x.com', 'b@x.com'], 'compare' => 'previous'];
        $r = $this->postJson('/api/v1/analytics/schedules', $ok)->assertStatus(201);
        $this->assertSame(['a@x.com', 'b@x.com'], $r->json('data.recipients'));
        $this->assertSame(['pdf', 30, 'previous'], [$r->json('data.format'), $r->json('data.days'), $r->json('data.compare')]);
        $this->postJson('/api/v1/analytics/schedules', ['report' => 'forecast', 'frequency' => 'daily', 'recipients' => ['a@x.com'], 'compare' => 'year'])->assertStatus(201)->assertJsonPath('data.compare', null);
        foreach ([['report' => 'nope'], ['frequency' => 'hourly'], ['recipients' => []], ['recipients' => ['not-an-email']], ['format' => 'xls'], ['days' => 3], ['recipients' => array_fill(0, 11, 'a@x.com')]] as $bad) {
            $this->postJson('/api/v1/analytics/schedules', array_merge($ok, $bad))->assertStatus(422);
        }
        $this->getJson('/api/v1/analytics/schedules')->assertOk()->assertJsonCount(2, 'data.schedules');
        $other = User::create(['name' => 'O', 'email' => 'o@t.dev', 'username' => 'o', 'password' => 'x'])->fresh();
        $id = ReportSchedule::first()->id;
        Sanctum::actingAs($other);
        $this->getJson('/api/v1/analytics/schedules')->assertJsonCount(0, 'data.schedules');
        $this->deleteJson('/api/v1/analytics/schedules/' . $id)->assertNotFound();
        $this->postJson('/api/v1/analytics/schedules', ['report' => 'revenue', 'frequency' => 'daily', 'recipients' => ['a@x.com']])->assertStatus(422);
        Sanctum::actingAs($this->owner);
        $this->deleteJson('/api/v1/analytics/schedules/' . $id)->assertOk();
        $this->assertSame(1, ReportSchedule::count());
    }

    public function test_an_account_cannot_exceed_twenty_schedules(): void
    {
        for ($i = 0; $i < ReportScheduler::MAX_PER_ACCOUNT; $i++) {
            app(ReportScheduler::class)->create($this->owner, ['report' => 'sellers', 'frequency' => 'daily', 'recipients' => ['a@x.com']]);
        }
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(ReportScheduler::class)->create($this->owner, ['report' => 'sellers', 'frequency' => 'daily', 'recipients' => ['a@x.com']]);
    }

    public function test_due_rules_for_daily_weekly_monthly(): void
    {
        $s = new ReportSchedule(['frequency' => 'daily', 'active' => true]);
        $sch = app(ReportScheduler::class);
        $mon = Carbon::parse('2026-12-14 07:00'); // a Monday
        $this->assertTrue($sch->isDue($s, $mon));
        $this->assertFalse($sch->isDue($s, Carbon::parse('2026-12-14 06:59')), 'not before 07:00');
        $s->last_sent_at = Carbon::parse('2026-12-14 00:00');
        $this->assertFalse($sch->isDue($s, $mon->copy()->setHour(12)), 'already sent today');
        $s->last_sent_at = Carbon::parse('2026-12-13 23:59');
        $this->assertTrue($sch->isDue($s, $mon));
        $w = new ReportSchedule(['frequency' => 'weekly', 'active' => true]);
        $this->assertTrue($sch->isDue($w, $mon));
        $this->assertFalse($sch->isDue($w, Carbon::parse('2026-12-15 09:00')));
        $m = new ReportSchedule(['frequency' => 'monthly', 'active' => true]);
        $this->assertTrue($sch->isDue($m, Carbon::parse('2027-01-01 08:00')));
        $this->assertFalse($sch->isDue($m, Carbon::parse('2027-01-02 08:00')));
        $this->assertFalse($sch->isDue(new ReportSchedule(['frequency' => 'daily', 'active' => false]), $mon));
    }

    public function test_the_command_sends_the_due_reports_once_with_the_attachment(): void
    {
        Mail::fake();
        $a = app(ReportScheduler::class)->create($this->owner, ['report' => 'sellers', 'frequency' => 'daily', 'format' => 'csv', 'recipients' => ['a@x.com']]);
        Carbon::setTestNow(Carbon::parse('2026-12-15 08:00'));
        $r = app(ReportScheduler::class)->runDue();
        $this->assertSame(['sent' => 1, 'failed' => 0], $r);
        $this->assertNotNull($a->fresh()->last_sent_at);
        $this->assertSame(['sent' => 0, 'failed' => 0], app(ReportScheduler::class)->runDue(), 'not twice the same day');
        Carbon::setTestNow();
        $this->artisan('reports:send-scheduled')->assertSuccessful();
    }

    public function test_a_failing_send_is_recorded_and_does_not_stop_the_others(): void
    {
        $a = app(ReportScheduler::class)->create($this->owner, ['report' => 'sellers', 'frequency' => 'daily', 'recipients' => ['a@x.com']]);
        $b = app(ReportScheduler::class)->create($this->owner, ['report' => 'products', 'frequency' => 'daily', 'recipients' => ['b@x.com']]);
        $a->forceFill(['report' => 'gone'])->save(); // the card no longer exists
        Mail::fake();
        Carbon::setTestNow(Carbon::parse('2026-12-15 08:00'));
        $r = app(ReportScheduler::class)->runDue();
        Carbon::setTestNow();
        $this->assertSame(['sent' => 1, 'failed' => 1], $r);
        $this->assertNotNull($a->fresh()->last_error);
        $this->assertNull($a->fresh()->last_sent_at);
        $this->assertNull($b->fresh()->last_error);
    }
}
