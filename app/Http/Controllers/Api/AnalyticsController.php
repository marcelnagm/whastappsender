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
}
