<?php

namespace App\Services\Analytics;

use App\Models\Deal;

/** How dependent the revenue is on a few customers: share of the top 1, 5 and 10 and how many customers make 80% (Pareto). */
class RevenueConcentration
{
    public function report(int $userId, ?int $days = null): array
    {
        $per = Deal::where('user_id', $userId)->where('status', 'won')->whereNotNull('contact_id')
            ->where(fn ($q) => $q->where('closed_at', '>=', Period::since($days, 365))->orWhere(fn ($w) => $w->whereNull('closed_at')->where('created_at', '>=', Period::since($days, 365))))->get(['contact_id', 'value'])
            ->groupBy('contact_id')->map(fn ($g) => (float) $g->sum('value'))->sortDesc()->values();
        $total = (float) $per->sum();
        $share = fn (int $n) => $total > 0 ? round($per->take($n)->sum() / $total * 100, 1) : null;
        $acc = 0;
        $n80 = 0;
        foreach ($per as $v) {
            $acc += $v;
            $n80++;
            if ($total > 0 && $acc >= $total * 0.8) {
                break;
            }
        }
        $top1 = $share(1);
        $risk = $top1 === null ? null : ($top1 >= 40 ? 'high' : ($top1 >= 20 ? 'medium' : 'low'));

        return ['days' => Period::days($days, 365), 'customers' => $per->count(), 'revenue' => round($total, 2), 'top1_pct' => $top1, 'top5_pct' => $share(5), 'top10_pct' => $share(10),
            'customers_for_80pct' => $total > 0 ? $n80 : null, 'risk' => $risk];
    }
}
