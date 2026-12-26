<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\SocialPost;
use App\Models\User;
use App\Services\AI\AiVisibility;
use App\Services\Contacts\CompanyEnricher;
use App\Services\Social\SocialPublisher;
use App\Services\Team\TeamContext;
use App\Services\Web\WebTracking;
use Illuminate\Http\Request;

/** Screens "Website visitors", "Social posts" and "AI visibility", and the company enrichment button. */
class GrowthToolsPageController extends Controller
{
    private function owner(Request $r): User
    {
        return User::findOrFail($r->user()->id);
    }

    public function visitors(Request $r, WebTracking $w)
    {
        $uid = $r->user()->id;

        return view('growth-tools.visitors', ['tracker' => $w->present($w->for($this->owner($r))), 'visitors' => $w->visitors($uid),
            'views' => $r->integer('visitor') ? $w->views($uid, $r->integer('visitor')) : null]);
    }

    public function updateTracker(Request $r, WebTracking $w)
    {
        $w->update($this->owner($r), ['enabled' => $r->boolean('enabled'), 'domain' => $r->input('domain')]);

        return back()->with('success', __('Settings saved.'));
    }

    public function social(Request $r, SocialPublisher $s)
    {
        return view('growth-tools.social', ['accounts' => $s->accounts($r->user()->id), 'posts' => SocialPost::where('user_id', $r->user()->id)->latest('id')->limit(50)->get()]);
    }

    public function schedulePost(Request $r, SocialPublisher $s)
    {
        $s->schedule($this->owner($r), TeamContext::actor($r), $r->all());

        return back()->with('success', __('Post scheduled.'));
    }

    public function cancelPost(Request $r, SocialPublisher $s, int $post)
    {
        $s->cancel(SocialPost::where('user_id', $r->user()->id)->findOrFail($post));

        return back()->with('success', __('Post canceled.'));
    }

    public function enrich(Request $r, CompanyEnricher $e, int $company)
    {
        $filled = $e->enrich(Company::where('user_id', $r->user()->id)->findOrFail($company), $r->input('cnpj'));

        return back()->with('success', $filled ? __('Company data completed.') : __('Nothing new was found.'));
    }

    public function visibility(Request $r, AiVisibility $v)
    {
        return view('growth-tools.visibility', ['report' => $v->report($r->user()->id)]);
    }

    public function updateVisibility(Request $r, AiVisibility $v)
    {
        $lines = fn (string $k) => array_values(array_filter(array_map('trim', preg_split('/\R/', (string) $r->input($k)))));
        $v->update($this->owner($r), ['brand' => $r->input('brand'), 'questions' => $lines('questions'), 'competitors' => $lines('competitors'), 'weekly' => $r->boolean('weekly')]);

        return back()->with('success', __('Settings saved.'));
    }

    public function runVisibility(Request $r, AiVisibility $v)
    {
        $v->requestRun($this->owner($r));

        return back()->with('success', __('The check will run in a few minutes.'));
    }
}
