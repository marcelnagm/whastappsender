<?php

namespace App\Services\Coupons;

use App\Models\Contact;
use App\Models\Coupon;
use App\Models\Deal;
use App\Models\DealItem;
use Illuminate\Support\Facades\DB;

/**
 * Discount codes. A coupon is checked against the order total (active, dates, minimum, uses, uses per customer) and becomes a
 * percentage applied to every line of the deal, so proposals, orders and charges all carry the same discounted numbers.
 * One generic message is shown for any invalid code: the page never says why or which codes exist.
 */
class Coupons
{
    public static function normalize(string $code): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9_-]/', '', trim($code)));
    }

    /**
     * @return array{coupon:Coupon,discount:float,pct:float}
     *
     * @throws \Symfony\Component\HttpKernel\Exception\HttpException with a generic message
     */
    public function check(int $uid, string $code, float $total, ?Contact $contact = null): array
    {
        $bad = fn (string $m = null) => abort(422, $m ?? __('This coupon is not valid.'));
        $coupon = Coupon::where('user_id', $uid)->where('code', self::normalize($code))->first();
        if (!$coupon || !$coupon->active || ($coupon->starts_at && $coupon->starts_at->isFuture()) || ($coupon->ends_at && $coupon->ends_at->isPast())
            || ($coupon->max_uses !== null && $coupon->used_count >= $coupon->max_uses)) {
            $bad();
        }
        if ($total < $coupon->min_total) {
            $bad(__('This coupon needs an order of at least :v.', ['v' => number_format($coupon->min_total, 2)]));
        }
        if ($contact && $coupon->per_contact > 0 && DB::table('coupon_redemptions')->where('coupon_id', $coupon->id)->where('contact_id', $contact->id)->count() >= $coupon->per_contact) {
            $bad();
        }
        $discount = $coupon->type === 'percent' ? round($total * min(100, $coupon->value) / 100, 2) : min($total, $coupon->value);
        $discount = round(max(0, $discount), 2);
        abort_if($discount <= 0 || $total <= 0, 422, __('This coupon is not valid.'));

        return ['coupon' => $coupon, 'discount' => $discount, 'pct' => round($discount / $total * 100, 4)];
    }

    /** Counts the use; false when the last use was taken meanwhile. */
    public function redeem(Coupon $c, ?int $contactId, float $amount, ?int $dealId = null, ?int $orderId = null): bool
    {
        $ok = Coupon::where('id', $c->id)->where(fn ($q) => $q->whereNull('max_uses')->orWhereColumn('used_count', '<', 'max_uses'))->increment('used_count');
        if (!$ok) {
            return false;
        }
        DB::table('coupon_redemptions')->insert(['user_id' => $c->user_id, 'coupon_id' => $c->id, 'contact_id' => $contactId, 'deal_id' => $dealId, 'order_id' => $orderId, 'amount' => $amount, 'created_at' => now()]);

        return true;
    }

    /** Staff applies a coupon to an open deal: every item gets the percentage (once per deal). @return array{discount:float,total:float} */
    public function applyToDeal(Deal $deal, string $code): array
    {
        abort_unless($deal->status === 'open', 422, __('Only an open deal can receive a coupon.'));
        abort_if(DB::table('coupon_redemptions')->where('deal_id', $deal->id)->exists(), 422, __('This deal already has a coupon.'));
        $items = DealItem::where('deal_id', $deal->id)->get();
        abort_if($items->isEmpty(), 422, __('Add items to the deal first.'));
        $contact = $deal->contact_id ? Contact::find($deal->contact_id) : null;
        $total = round((float) $items->sum(fn ($i) => $i->total()), 2);
        $r = $this->check((int) $deal->user_id, $code, $total, $contact);

        return DB::transaction(function () use ($r, $items, $deal, $contact, $total) {
            abort_unless($this->redeem($r['coupon'], $contact?->id, $r['discount'], $deal->id), 422, __('This coupon is not valid.'));
            foreach ($items as $i) {
                $i->update(['discount_pct' => min(100, round((float) $i->discount_pct + (100 - (float) $i->discount_pct) * $r['pct'] / 100, 2))]);
            }
            app(\App\Services\Pipeline\DealItems::class)->recalc($deal->fresh());

            return ['discount' => $r['discount'], 'total' => round($total - $r['discount'], 2)];
        });
    }
}
