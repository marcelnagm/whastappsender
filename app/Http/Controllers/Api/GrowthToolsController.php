<?php

namespace App\Http\Controllers\Api;

use App\Models\Company;
use App\Models\SocialPost;
use App\Models\User;
use App\Services\AI\AiVisibility;
use App\Services\Contacts\CompanyEnricher;
use App\Services\Social\SocialPublisher;
use App\Services\Team\TeamContext;
use App\Services\Web\WebTracking;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** Website visitors, social publishing, company enrichment and AI visibility. */
class GrowthToolsController extends ApiController
{
    private function owner(): User
    {
        return User::findOrFail(Auth::id());
    }

    public function tracker(WebTracking $w)
    {
        return $this->success($w->present($w->for($this->owner())));
    }

    public function updateTracker(Request $r, WebTracking $w)
    {
        return $this->success($w->present($w->update($this->owner(), $r->only(['enabled', 'domain']))));
    }

    public function visitors(WebTracking $w)
    {
        return $this->success(['visitors' => $w->visitors((int) Auth::id())]);
    }

    public function visitor(WebTracking $w, int $visitor)
    {
        return $this->success(['views' => $w->views((int) Auth::id(), $visitor)]);
    }

    public function posts(SocialPublisher $s)
    {
        return $this->success(['accounts' => $s->accounts((int) Auth::id())->map(fn ($a) => ['id' => $a->id, 'channel' => $a->channel, 'name' => $a->name])->values(),
            'posts' => SocialPost::where('user_id', Auth::id())->latest('id')->limit(100)->get()]);
    }

    public function schedulePost(Request $r, SocialPublisher $s)
    {
        return $this->success($s->schedule($this->owner(), TeamContext::actor($r), $r->all()), 'Created.', 201);
    }

    public function cancelPost(SocialPublisher $s, int $post)
    {
        $s->cancel(SocialPost::where('user_id', Auth::id())->findOrFail($post));

        return $this->success(['id' => $post, 'status' => 'canceled']);
    }

    public function enrich(Request $r, CompanyEnricher $e, int $company)
    {
        $row = Company::where('user_id', Auth::id())->findOrFail($company);
        $filled = $e->enrich($row, $r->input('cnpj'));

        return $this->success(['filled' => (object) $filled, 'company' => $row->fresh()]);
    }

    public function visibility(AiVisibility $v)
    {
        return $this->success($v->report((int) Auth::id()));
    }

    public function updateVisibility(Request $r, AiVisibility $v)
    {
        $v->update($this->owner(), $r->all());

        return $this->success($v->report((int) Auth::id()));
    }

    public function runVisibility(AiVisibility $v)
    {
        $v->requestRun($this->owner());

        return $this->success(['queued' => true]);
    }
}
