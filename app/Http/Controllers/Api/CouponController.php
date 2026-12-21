<?php

namespace App\Http\Controllers\Api;

use App\Models\Coupon;
use App\Models\Deal;
use App\Services\Coupons\Coupons;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Discount coupons: manage them, check a code against a total and apply one to an open deal. */
class CouponController extends ApiController
{
    private function own(int $id): Coupon
    {
        return Coupon::where('user_id', Auth::id())->findOrFail($id);
    }

    private function rules(bool $new): array
    {
        $r = $new ? 'required' : 'sometimes';

        return ['code' => $r . '|string|min:3|max:32', 'description' => 'nullable|string|max:160', 'type' => $r . '|in:percent,fixed', 'value' => $r . '|numeric|gt:0|max:10000000',
            'min_total' => 'nullable|numeric|min:0', 'max_uses' => 'nullable|integer|min:1', 'per_contact' => 'nullable|integer|min:0|max:1000', 'starts_at' => 'nullable|date', 'ends_at' => 'nullable|date', 'active' => 'sometimes|boolean'];
    }

    private function row(Coupon $c): array
    {
        return $c->toArray() + ['discount_given' => round((float) DB::table('coupon_redemptions')->where('coupon_id', $c->id)->sum('amount'), 2)];
    }

    public function index()
    {
        return $this->success(['coupons' => Coupon::where('user_id', Auth::id())->orderByDesc('id')->get()->map(fn ($c) => $this->row($c))->all()]);
    }

    public function store(Request $request)
    {
        $d = $request->validate($this->rules(true));
        $d['code'] = Coupons::normalize($d['code']);
        if (strlen($d['code']) < 3 || Coupon::where('user_id', Auth::id())->where('code', $d['code'])->exists()) {
            return $this->error(__('Choose another code.'), 422);
        }
        if ($d['type'] === 'percent' && $d['value'] > 100) {
            return $this->error(__('A percentage cannot be above 100.'), 422);
        }

        return $this->success($this->row(Coupon::create($d + ['user_id' => Auth::id(), 'min_total' => $d['min_total'] ?? 0, 'per_contact' => $d['per_contact'] ?? 1])), '', 201);
    }

    public function update(Request $request, int $coupon)
    {
        $c = $this->own($coupon);
        $d = $request->validate(array_diff_key($this->rules(false), ['code' => 1]));
        if ((($d['type'] ?? $c->type) === 'percent') && ($d['value'] ?? $c->value) > 100) {
            return $this->error(__('A percentage cannot be above 100.'), 422);
        }
        $c->update($d);

        return $this->success($this->row($c->fresh()));
    }

    public function destroy(int $coupon)
    {
        $c = $this->own($coupon);
        if ($c->used_count > 0) {
            $c->update(['active' => false]); // history stays

            return $this->success($this->row($c->fresh()), __('Coupon turned off (it has uses on record).'));
        }
        $c->delete();

        return $this->success(null, __('Coupon deleted.'));
    }

    /** Checks a code against an order total (and optionally a customer) without using it. */
    public function check(Request $request, Coupons $svc)
    {
        $d = $request->validate(['code' => 'required|string|max:32', 'total' => 'required|numeric|min:0', 'contact_id' => 'nullable|integer']);
        $contact = !empty($d['contact_id']) ? \App\Models\Contact::where('user_id', Auth::id())->find($d['contact_id']) : null;
        $r = $svc->check(Auth::id(), $d['code'], (float) $d['total'], $contact);

        return $this->success(['code' => $r['coupon']->code, 'discount' => $r['discount'], 'total_after' => round($d['total'] - $r['discount'], 2)]);
    }

    /** Applies a coupon to an open deal (every item gets the percentage; once per deal). */
    public function apply(Request $request, Coupons $svc, int $deal)
    {
        $d = $request->validate(['code' => 'required|string|max:32']);
        $deal = Deal::where('user_id', Auth::id())->findOrFail($deal);

        return $this->success($svc->applyToDeal($deal, $d['code']));
    }
}
