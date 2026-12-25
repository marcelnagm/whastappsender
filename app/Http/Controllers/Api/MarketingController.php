<?php

namespace App\Http\Controllers\Api;

use App\Models\AdLead;
use App\Models\EmailCampaign;
use App\Models\User;
use App\Services\Ads\AdLeads;
use App\Services\Email\EmailMarketing;
use App\Services\Team\TeamContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** E-mail marketing campaigns and ad-platform leads / conversions. */
class MarketingController extends ApiController
{
    private function owner(): User
    {
        return User::findOrFail(Auth::id());
    }

    private function campaign(int $id): EmailCampaign
    {
        return EmailCampaign::where('user_id', Auth::id())->findOrFail($id);
    }

    public function campaigns(EmailMarketing $m)
    {
        return $this->success(['campaigns' => EmailCampaign::where('user_id', Auth::id())->latest('id')->limit(100)->get()->map(fn ($c) => $m->present($c))->all()]);
    }

    public function showCampaign(EmailMarketing $m, int $campaign)
    {
        return $this->success($m->present($this->campaign($campaign)));
    }

    public function createCampaign(Request $r, EmailMarketing $m)
    {
        return $this->success($m->present($m->create($this->owner(), TeamContext::actor($r), $r->all())), 'Created.', 201);
    }

    public function sendCampaign(EmailMarketing $m, int $campaign)
    {
        return $this->success(['id' => $campaign, 'queued' => $m->start($this->campaign($campaign))]);
    }

    public function cancelCampaign(EmailMarketing $m, int $campaign)
    {
        $m->cancel($this->campaign($campaign));

        return $this->success(['id' => $campaign, 'status' => 'canceled']);
    }

    public function ads(AdLeads $ads)
    {
        return $this->success($ads->present($ads->connection($this->owner())));
    }

    public function updateAds(Request $r, AdLeads $ads)
    {
        return $this->success($ads->present($ads->update($this->owner(), $r->all())));
    }

    public function leads()
    {
        return $this->success(['leads' => AdLead::where('user_id', Auth::id())->latest('id')->limit(200)->get()]);
    }

    public function sendConversions(AdLeads $ads)
    {
        return $this->success(['sent' => $ads->sendConversions($ads->connection($this->owner()))]);
    }

    public function googleConversions(Request $r, AdLeads $ads)
    {
        return $this->success(['csv' => $ads->googleCsv((int) Auth::id(), (string) $r->input('conversion_name', 'CRM sale'))]);
    }
}
