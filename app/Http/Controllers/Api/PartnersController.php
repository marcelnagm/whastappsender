<?php

namespace App\Http\Controllers\Api;

use App\Models\Commission;
use App\Models\Partner;
use App\Models\PartnerRegistration;
use App\Services\Partners\Commissions;
use App\Services\Partners\Partners;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** Partners (resellers), their deal registrations and the commissions of won deals. */
class PartnersController extends ApiController
{
    public function partners()
    {
        return $this->success(['partners' => Partner::where('user_id', Auth::id())->orderBy('name')->get()->map(fn ($p) => $p->toArray())]);
    }

    public function createPartner(Request $r, Partners $s)
    {
        $d = $r->validate(['name' => 'required|string|max:120', 'email' => 'nullable|email|max:160', 'commission_pct' => 'nullable|numeric|min:0|max:100']);

        return $this->success($s->create((int) Auth::id(), $d), 'Created. Share the api_key with the partner: it goes in the X-Partner-Key header of POST /api/public/partner/registrations.', 201);
    }

    public function updatePartner(Request $r, int $partner)
    {
        $d = $r->validate(['name' => 'sometimes|string|max:120', 'email' => 'nullable|email|max:160', 'commission_pct' => 'sometimes|numeric|min:0|max:100', 'active' => 'sometimes|boolean']);
        $p = Partner::where('user_id', Auth::id())->findOrFail($partner);
        $p->update($d);

        return $this->success($p->fresh());
    }

    public function registrations(Request $r)
    {
        return $this->success(['registrations' => PartnerRegistration::where('user_id', Auth::id())->when($r->filled('status'), fn ($q) => $q->where('status', $r->input('status')))->latest('id')->limit(100)->get()]);
    }

    public function approveRegistration(Partners $s, int $registration)
    {
        return $this->success($s->approve(Auth::user(), PartnerRegistration::where('user_id', Auth::id())->findOrFail($registration)));
    }

    public function rejectRegistration(Partners $s, int $registration)
    {
        return $this->success($s->reject(PartnerRegistration::where('user_id', Auth::id())->findOrFail($registration)));
    }

    public function commissions(Request $r, Commissions $c)
    {
        $rows = Commission::where('user_id', Auth::id())->when($r->filled('status'), fn ($q) => $q->where('status', $r->input('status')))->latest('id')->limit(200)->get();

        return $this->success(['summary' => $c->summary((int) Auth::id()), 'commissions' => $rows]);
    }

    public function payCommission(int $commission)
    {
        $c = Commission::where('user_id', Auth::id())->findOrFail($commission);
        abort_if($c->status !== 'pending', 422, __('Only pending commissions can be paid.'));
        $c->update(['status' => 'paid', 'paid_at' => now()]);

        return $this->success($c->fresh());
    }

    public function commissionSettings(Commissions $c)
    {
        return $this->success(['seller_pct' => (float) $c->settings((int) Auth::id())->seller_pct]);
    }

    public function setCommissionSettings(Request $r, Commissions $c)
    {
        $d = $r->validate(['seller_pct' => 'required|numeric|min:0|max:100']);
        $s = $c->settings((int) Auth::id());
        $s->update($d);

        return $this->success(['seller_pct' => (float) $s->seller_pct]);
    }

    /** Public, with the partner's own key: POST /api/public/partner/registrations */
    public function registerPublic(Request $r, Partners $s)
    {
        $key = (string) $r->header('X-Partner-Key', '');
        $partner = $key !== '' ? Partner::where('api_key', $key)->where('active', true)->first() : null;
        abort_unless($partner, 401);
        $d = $r->validate(['name' => 'required|string|max:120', 'phone' => 'required|string|max:30', 'company' => 'nullable|string|max:120', 'notes' => 'nullable|string|max:1000']);
        $reg = $s->register($partner, $d);

        // the partner is told only the outcome, never who else owns the lead
        return response()->json(['success' => true, 'data' => ['id' => $reg->id, 'status' => $reg->status === 'conflict' ? 'under_review' : $reg->status]], 201);
    }
}
