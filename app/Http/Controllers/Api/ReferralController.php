<?php

namespace App\Http\Controllers\Api;

use App\Models\Contact;
use App\Models\Referral;
use App\Models\ReferralSetting;
use App\Services\Referrals\Referrals;
use App\Services\Team\TeamContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** Referral program: settings, personal links, referrals, marking rewards paid and the ranking. */
class ReferralController extends ApiController
{
    private function shape(): array
    {
        return ReferralSetting::for(Auth::id())->only(['enabled', 'title', 'terms', 'reward_type', 'reward_value', 'reward_text']);
    }

    public function settings()
    {
        return $this->success($this->shape());
    }

    public function updateSettings(Request $request)
    {
        $d = $request->validate(['enabled' => 'sometimes|boolean', 'title' => 'nullable|string|max:120', 'terms' => 'nullable|string|max:2000', 'reward_type' => 'sometimes|in:fixed,percent,text',
            'reward_value' => 'sometimes|numeric|min:0|max:1000000', 'reward_text' => 'nullable|string|max:200']);
        if (($d['reward_type'] ?? null) === 'percent' && ($d['reward_value'] ?? 0) > 100) {
            return $this->error(__('A percentage cannot be above 100.'), 422);
        }
        ReferralSetting::updateOrCreate(['user_id' => Auth::id()], $d);

        return $this->success($this->shape());
    }

    /** Personal link of a customer; send=true also sends it in their conversation. */
    public function link(Request $request, Referrals $svc)
    {
        $d = $request->validate(['contact_id' => 'required|integer', 'send' => 'sometimes|boolean']);
        $c = Contact::where('user_id', Auth::id())->findOrFail($d['contact_id']);
        $url = $svc->url($svc->codeFor(Auth::user(), $c));
        $sent = $request->boolean('send') ? ($svc->send(Auth::user(), $c, $url, TeamContext::actor($request)?->id) ?? true) : null;

        return $this->success(['url' => $url, 'sent' => $sent], $url);
    }

    public function index(Request $request)
    {
        $q = Referral::where('user_id', Auth::id())->when($request->query('status'), fn ($w, $s) => $w->where('status', $s))->orderByDesc('id')->limit(200)->get();
        $names = Contact::where('user_id', Auth::id())->whereIn('id', $q->pluck('referrer_contact_id')->merge($q->pluck('referred_contact_id')))->pluck('name', 'id');

        return $this->success(['referrals' => $q->map(fn ($r) => $r->toArray() + ['referrer' => $names[$r->referrer_contact_id] ?? null, 'referred' => $names[$r->referred_contact_id] ?? null])->all()]);
    }

    /** status = rewarded (only after it qualified) or rejected. */
    public function update(Request $request, Referrals $svc, int $referral)
    {
        $r = Referral::where('user_id', Auth::id())->findOrFail($referral);
        $d = $request->validate(['status' => 'required|in:rewarded,rejected']);

        return $this->success($svc->setStatus($r, $d['status']));
    }

    public function ranking(Referrals $svc)
    {
        return $this->success(['ranking' => $svc->ranking(Auth::id())]);
    }
}
