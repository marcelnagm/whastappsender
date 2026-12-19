<?php

namespace App\Services\SalesOps;

use App\Models\Deal;
use App\Models\DiscountApproval;
use App\Models\DiscountPolicy;
use App\Models\User;

/** Discounts above the account's limit need an approval before the proposal can be sent. */
class DiscountGuard
{
    public function policy(int $ownerId): DiscountPolicy
    {
        return DiscountPolicy::firstOrCreate(['user_id' => $ownerId], ['max_pct' => 10])->fresh();
    }

    public function maxDiscount(Deal $deal): float
    {
        return (float) $deal->items()->max('discount_pct');
    }

    /** Reason text when the deal cannot go out, null when it can. */
    public function blocked(Deal $deal): ?string
    {
        $max = $this->maxDiscount($deal);
        $limit = (float) $this->policy((int) $deal->user_id)->max_pct;
        if ($max <= $limit) {
            return null;
        }
        $ok = DiscountApproval::where('deal_id', $deal->id)->where('status', 'approved')->where('discount_pct', '>=', $max)->exists();

        return $ok ? null : __('A discount of :pct% needs approval (limit :limit%). Ask for it first.', ['pct' => rtrim(rtrim(number_format($max, 2), '0'), '.'), 'limit' => rtrim(rtrim(number_format($limit, 2), '0'), '.')]);
    }

    public function request(User $actor, Deal $deal, ?float $pct = null, ?string $reason = null): DiscountApproval
    {
        $pct = $pct ?? $this->maxDiscount($deal);
        abort_if($pct <= 0 || $pct > 100, 422, __('Invalid discount.'));

        $existing = DiscountApproval::where('deal_id', $deal->id)->where('status', 'pending')->first();
        $data = ['discount_pct' => $pct, 'reason' => $reason ? mb_substr($reason, 0, 500) : null, 'requested_by' => $actor->id];
        if ($existing) {
            $existing->update($data);

            return $existing;
        }

        $a = DiscountApproval::create($data + ['user_id' => $deal->user_id, 'deal_id' => $deal->id, 'status' => 'pending']);
        app(\App\Services\Webhooks\OutboundWebhooks::class)->emit('discount.requested', (int) $deal->user_id, ['deal' => $deal, 'extra' => ['approval' => ['id' => $a->id, 'deal_id' => $deal->id, 'discount_pct' => $pct, 'reason' => $a->reason]]]);

        return $a;
    }

    public function decide(User $actor, DiscountApproval $a, bool $approve, ?string $note = null): DiscountApproval
    {
        abort_if($a->status !== 'pending', 422, __('This request was already decided.'));
        $a->update(['status' => $approve ? 'approved' : 'rejected', 'decided_by' => $actor->id, 'decided_at' => now(), 'decision_note' => $note ? mb_substr($note, 0, 500) : null]);

        return $a;
    }
}
