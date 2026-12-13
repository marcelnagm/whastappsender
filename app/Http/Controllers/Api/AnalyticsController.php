<?php

namespace App\Http\Controllers\Api;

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
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** Read-only sales and service analytics (counting over the account's own data, no AI). Each takes `days` (7..365) where a window makes sense. */
class AnalyticsController extends ApiController
{
    private function days(Request $r): ?int
    {
        return $r->filled('days') ? (int) $r->input('days') : null;
    }

    public function velocity(Request $r)
    {
        return $this->success(app(PipelineVelocity::class)->report(Auth::id(), $this->days($r)));
    }

    public function funnel(Request $r)
    {
        return $this->success(app(StageFunnel::class)->report(Auth::id(), $r->filled('pipeline_id') ? (int) $r->input('pipeline_id') : null, $this->days($r)));
    }

    public function ltv(Request $r)
    {
        return $this->success(app(CustomerLtv::class)->report(Auth::id(), (int) $r->input('limit', 10)));
    }

    public function sources(Request $r)
    {
        return $this->success(app(LeadSources::class)->report(Auth::id(), $this->days($r)));
    }

    public function peakHours(Request $r)
    {
        return $this->success(app(PeakHours::class)->report(Auth::id(), $this->days($r)));
    }

    public function responseTimes(Request $r)
    {
        return $this->success(app(ResponseLeaderboard::class)->report(Auth::id(), $this->days($r)));
    }

    public function workload()
    {
        return $this->success(app(AgentWorkload::class)->report(Auth::id()));
    }

    public function proposalFollowups(Request $r)
    {
        return $this->success(app(ProposalFollowups::class)->list(Auth::id(), (int) $r->input('after_days', 3), (int) $r->input('limit', 50)));
    }

    public function cohorts(Request $r)
    {
        return $this->success(app(CohortRetention::class)->report(Auth::id(), (int) $r->input('months', 6)));
    }

    public function concentration(Request $r)
    {
        return $this->success(app(RevenueConcentration::class)->report(Auth::id(), $this->days($r)));
    }

    public function campaignPerformance(Request $r)
    {
        return $this->success(app(\App\Services\Analytics\CampaignPerformance::class)->report(Auth::id(), $this->days($r), (int) $r->input('limit', 20)));
    }

    public function sendHealth(Request $r)
    {
        return $this->success(app(\App\Services\Analytics\SendHealth::class)->report(Auth::id(), $this->days($r)));
    }

    public function sendWindow(Request $r)
    {
        return $this->success(app(\App\Services\Analytics\BestSendWindow::class)->report(Auth::id(), $this->days($r)));
    }

    public function contactBase(Request $r)
    {
        return $this->success(app(\App\Services\Analytics\ContactBaseHealth::class)->report(Auth::id(), (int) $r->input('months', 6)));
    }

    public function coldLeads(Request $r)
    {
        return $this->success(app(\App\Services\Analytics\ColdLeads::class)->report(Auth::id(), $this->days($r), (int) $r->input('after_hours', 24), (int) $r->input('limit', 50)));
    }

    public function lostReasons(Request $r)
    {
        return $this->success(app(\App\Services\Analytics\LostReasons::class)->report(Auth::id(), $this->days($r)));
    }

    public function salesCycle(Request $r)
    {
        return $this->success(app(\App\Services\Analytics\SalesCycle::class)->report(Auth::id(), $this->days($r)));
    }

    public function sellerRanking(Request $r)
    {
        return $this->success(app(\App\Services\Analytics\SellerRanking::class)->report(Auth::id(), $this->days($r)));
    }

    public function aiResolution(Request $r)
    {
        return $this->success(app(\App\Services\Analytics\AiResolution::class)->report(Auth::id(), $this->days($r)));
    }

    public function messageEffectiveness(Request $r)
    {
        return $this->success(app(\App\Services\Analytics\MessageEffectiveness::class)->report(Auth::id(), $this->days($r), (int) $r->input('limit', 20)));
    }

    public function topProducts(Request $r)
    {
        return $this->success(app(\App\Services\Analytics\TopProducts::class)->report(Auth::id(), $this->days($r), (int) $r->input('limit', 20)));
    }

    public function stageBottlenecks(Request $r)
    {
        return $this->success(app(\App\Services\Analytics\StageBottlenecks::class)->report(Auth::id(), $this->days($r)));
    }

    public function sourceRoi(Request $r)
    {
        return $this->success(app(\App\Services\Analytics\SourceRoi::class)->report(Auth::id(), $this->days($r)));
    }

    public function sourceCosts()
    {
        return $this->success(['costs' => app(\App\Services\Analytics\SourceRoi::class)->costs(Auth::id())]);
    }

    public function setSourceCost(Request $r)
    {
        $d = $r->validate(['source' => 'required|string|max:60', 'month' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'], 'amount' => 'required|numeric|min:0|max:99999999']);
        app(\App\Services\Analytics\SourceRoi::class)->setCost(Auth::id(), $d['source'], $d['month'], (float) $d['amount']);

        return $this->success(['source' => mb_strtolower(trim($d['source'])), 'month' => $d['month'], 'amount' => (float) $d['amount']]);
    }

    public function topics(Request $r)
    {
        return $this->success(app(\App\Services\Analytics\ConversationTopics::class)->report(Auth::id(), $this->days($r), (int) $r->input('limit', 20)));
    }

    public function stageForecast(Request $r)
    {
        return $this->success(app(\App\Services\Analytics\StageForecast::class)->report(Auth::id(), $this->days($r)));
    }

    public function repurchase(Request $r)
    {
        return $this->success(app(\App\Services\Analytics\Repurchase::class)->report(Auth::id(), $this->days($r), (int) $r->input('limit', 20)));
    }

    public function serviceQuality(Request $r)
    {
        return $this->success(app(\App\Services\Analytics\ServiceQuality::class)->report(Auth::id(), $this->days($r)));
    }

    /** One report for two windows of the same length: GET ?report=sellers&days=30&with=previous|year */
    public function compare(Request $r)
    {
        $d = $r->validate(['report' => 'required|string', 'with' => 'nullable|in:' . implode(',', \App\Services\Analytics\ReportCatalog::COMPARE_WITH), 'days' => 'nullable|integer']);
        if (!\App\Services\Analytics\ReportCatalog::comparable($d['report'])) {
            return $this->success(['comparable' => \App\Services\Analytics\ReportCatalog::COMPARABLE], 'This report cannot be compared.', 422);
        }

        return $this->success(app(\App\Services\Analytics\ReportCatalog::class)->compare($d['report'], Auth::user(), $d['days'] ?? null, $d['with'] ?? 'previous'));
    }

    private function exportRequest(Request $r): array
    {
        $d = $r->validate(['report' => 'required|string', 'format' => 'nullable|in:' . implode(',', \App\Services\Analytics\ReportExport::FORMATS), 'days' => 'nullable|integer', 'compare' => 'nullable|in:' . implode(',', \App\Services\Analytics\ReportCatalog::COMPARE_WITH)]);

        return app(\App\Services\Analytics\ReportExport::class)->make($d['report'], Auth::user(), $d['format'] ?? 'csv', $d['days'] ?? null, $d['compare'] ?? null);
    }

    /** the report as a file: GET ?report=sellers&format=csv|pdf&days=30&compare=previous|year */
    public function exportFile(Request $r)
    {
        $f = $this->exportRequest($r);

        return response($f['content'], 200, ['Content-Type' => $f['mime'], 'Content-Disposition' => 'attachment; filename="' . $f['filename'] . '"']);
    }

    /** the same file inside JSON (for tools): csv as text, pdf as base64 */
    public function exportJson(Request $r)
    {
        $f = $this->exportRequest($r);
        $pdf = str_starts_with($f['mime'], 'application/pdf');

        return $this->success(['filename' => $f['filename'], 'mime' => explode(';', $f['mime'])[0], 'encoding' => $pdf ? 'base64' : 'utf-8', 'content' => $pdf ? base64_encode($f['content']) : ltrim($f['content'], "\xEF\xBB\xBF")]);
    }

    public function schedules()
    {
        return $this->success(['schedules' => \App\Models\ReportSchedule::where('user_id', Auth::id())->orderBy('id')->get()->map(fn ($s) => $this->scheduleRow($s))->all()]);
    }

    public function createSchedule(Request $r)
    {
        $s = app(\App\Services\Analytics\ReportScheduler::class)->create(Auth::user(), $r->only(['report', 'frequency', 'format', 'days', 'compare', 'recipients']));

        return $this->success($this->scheduleRow($s), 'Scheduled.', 201);
    }

    public function deleteSchedule(int $schedule)
    {
        $s = \App\Models\ReportSchedule::where('user_id', Auth::id())->findOrFail($schedule);
        $s->delete();

        return $this->success(['id' => $schedule]);
    }

    private function scheduleRow(\App\Models\ReportSchedule $s): array
    {
        return ['id' => $s->id, 'report' => $s->report, 'frequency' => $s->frequency, 'format' => $s->format, 'days' => $s->days, 'compare' => $s->compare, 'recipients' => $s->recipients,
            'active' => $s->active, 'last_sent_at' => $s->last_sent_at?->toIso8601String(), 'last_error' => $s->last_error];
    }

    /** The weekly meeting: last N days against the N before, highlights and talking points. days=7..28 */
    public function weeklyReview(Request $r)
    {
        return $this->success(app(\App\Services\Analytics\WeeklyReview::class)->report(Auth::user(), $this->days($r)));
    }
}
