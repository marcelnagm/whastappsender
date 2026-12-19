<?php

namespace App\Services\Partners;

use App\Models\Commission;
use App\Models\CommissionSetting;
use App\Models\Deal;
use App\Models\Partner;

/** Commission lines created when a deal is won (partner and/or seller) and cancelled if the deal leaves "won" before payment. */
class Commissions
{
    public function settings(int $ownerId): CommissionSetting
    {
        return CommissionSetting::firstOrCreate(['user_id' => $ownerId], ['seller_pct' => 0])->fresh();
    }

    public function onStatusChange(Deal $deal): void
    {
        if ($deal->status === 'won') {
            $this->generate($deal);
        } elseif ($deal->wasChanged('status')) {
            Commission::where('deal_id', $deal->id)->where('status', 'pending')->update(['status' => 'cancelled']);
        }
    }

    public function generate(Deal $deal): int
    {
        $base = round((float) $deal->value, 2);
        if ($base <= 0) {
            return 0;
        }
        $made = 0;
        $line = function (array $who, float $pct) use ($deal, $base, &$made) {
            if ($pct <= 0 || Commission::where('deal_id', $deal->id)->where($who)->where('status', '!=', 'cancelled')->exists()) {
                return;
            }
            $c = Commission::create($who + ['user_id' => $deal->user_id, 'deal_id' => $deal->id, 'base' => $base, 'pct' => $pct, 'amount' => round($base * $pct / 100, 2), 'status' => 'pending']);
            $made++;
            app(\App\Services\Webhooks\OutboundWebhooks::class)->emit('commission.created', (int) $deal->user_id, ['extra' => ['commission' => ['id' => $c->id, 'deal_id' => $deal->id, 'base' => $base, 'pct' => $pct, 'amount' => (float) $c->amount, 'status' => 'pending']]]);
        };
        if ($deal->partner_id && ($p = Partner::where('user_id', $deal->user_id)->find($deal->partner_id)) && $p->active) {
            $line(['partner_id' => $p->id], (float) $p->commission_pct);
        }
        if ($deal->assigned_to) {
            $line(['seller_id' => $deal->assigned_to], (float) $this->settings((int) $deal->user_id)->seller_pct);
        }

        return $made;
    }

    public function summary(int $ownerId): array
    {
        $rows = Commission::where('user_id', $ownerId)->where('status', '!=', 'cancelled')->get();
        $sum = fn ($c) => round((float) $c->sum('amount'), 2);

        return [
            'pending' => $sum($rows->where('status', 'pending')), 'paid' => $sum($rows->where('status', 'paid')),
            'by_partner' => $rows->whereNotNull('partner_id')->groupBy('partner_id')->map(fn ($g, $id) => ['partner_id' => (int) $id, 'name' => Partner::find($id)?->name, 'pending' => $sum($g->where('status', 'pending')), 'paid' => $sum($g->where('status', 'paid'))])->values()->all(),
            'by_seller' => $rows->whereNotNull('seller_id')->groupBy('seller_id')->map(fn ($g, $id) => ['seller_id' => (int) $id, 'name' => \App\Models\User::find($id)?->name, 'pending' => $sum($g->where('status', 'pending')), 'paid' => $sum($g->where('status', 'paid'))])->values()->all(),
        ];
    }
}
