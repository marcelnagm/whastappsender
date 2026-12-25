<?php

namespace App\Http\Controllers;

use App\Models\AdLead;
use App\Models\ContactSegment;
use App\Models\EmailCampaign;
use App\Models\Instance;
use App\Models\User;
use App\Services\Ads\AdLeads;
use App\Services\Email\EmailMarketing;
use App\Services\Team\TeamContext;
use Illuminate\Http\Request;

/** Screens "E-mail marketing" and "Ad leads". */
class MarketingPageController extends Controller
{
    private function owner(Request $r): User
    {
        return User::findOrFail($r->user()->id);
    }

    public function emails(Request $r, EmailMarketing $m)
    {
        $uid = $r->user()->id;

        return view('email-campaigns.index', ['campaigns' => EmailCampaign::where('user_id', $uid)->latest('id')->limit(50)->get()->map(fn ($c) => $m->present($c)),
            'mailboxes' => Instance::where('user_id', $uid)->where('channel', 'email')->get(), 'segments' => ContactSegment::where('user_id', $uid)->orderBy('name')->get()]);
    }

    public function createEmail(Request $r, EmailMarketing $m)
    {
        $m->create($this->owner($r), TeamContext::actor($r), $r->all());

        return back()->with('success', __('Campaign saved as draft.'));
    }

    public function sendEmail(Request $r, EmailMarketing $m, int $campaign)
    {
        $n = $m->start(EmailCampaign::where('user_id', $r->user()->id)->findOrFail($campaign));

        return back()->with('success', __(':n e-mails queued.', ['n' => $n]));
    }

    public function cancelEmail(Request $r, EmailMarketing $m, int $campaign)
    {
        $m->cancel(EmailCampaign::where('user_id', $r->user()->id)->findOrFail($campaign));

        return back()->with('success', __('Campaign canceled.'));
    }

    public function ads(Request $r, AdLeads $ads)
    {
        return view('ads.index', ['ads' => $ads->present($ads->connection($this->owner($r))), 'leads' => AdLead::where('user_id', $r->user()->id)->latest('id')->limit(50)->get()]);
    }

    public function updateAds(Request $r, AdLeads $ads)
    {
        $ads->update($this->owner($r), $r->except(['grant_consent', 'send_conversions']) + ['grant_consent' => $r->boolean('grant_consent'), 'send_conversions' => $r->boolean('send_conversions')]);

        return back()->with('success', __('Settings saved.'));
    }

    public function googleCsv(Request $r, AdLeads $ads)
    {
        return response($ads->googleCsv($r->user()->id, (string) $r->query('name', 'CRM sale')), 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="google-conversions.csv"']);
    }
}
