<?php

namespace App\Services\Analytics;

use App\Models\Deal;

/** How long it takes to close: days from creation to win, per month, with the median and the change against the previous period. */
class SalesCycle
{
    public function report(int $userId, ?int $days = null): array
    {
        $days = Period::days($days, 180);
        $now = now();
        $from = $now->copy()->subDays($days * 2)->startOfDay();
        $cut = $now->copy()->subDays($days)->startOfDay();
        $cur = [];
        $prev = [];
        $months = [];
        foreach (Deal::where('user_id', $userId)->where('status', 'won')->whereNotNull('closed_at')->where('closed_at', '>=', $from)->get(['created_at', 'closed_at']) as $d) {
            $n = max(0, $d->created_at->floatDiffInDays($d->closed_at, true));
            if ($d->closed_at >= $cut) {
                $cur[] = $n;
                $months[$d->closed_at->format('Y-m')][] = $n;
            } else {
                $prev[] = $n;
            }
        }
        $median = function (array $v) {
            if (!$v) {
                return null;
            }
            sort($v);
            $c = count($v);

            return round($c % 2 ? $v[intdiv($c, 2)] : ($v[$c / 2 - 1] + $v[$c / 2]) / 2, 1);
        };
        $avg = fn (array $v) => $v ? round(array_sum($v) / count($v), 1) : null;
        ksort($months);
        $list = [];
        foreach ($months as $m => $v) {
            $list[] = ['month' => $m, 'won' => count($v), 'avg_days' => $avg($v), 'median_days' => $median($v)];
        }
        $mc = $median($cur);
        $mp = $median($prev);
        $change = $mc !== null && $mp !== null && $mp > 0 ? round(($mc - $mp) / $mp * 100, 1) : null;

        return ['days' => $days, 'won' => count($cur), 'median_days' => $mc, 'avg_days' => $avg($cur), 'previous_median_days' => $mp, 'change_pct' => $change,
            'trend' => $change === null ? null : ($change <= -5 ? 'faster' : ($change >= 5 ? 'slower' : 'stable')), 'months' => $list];
    }
}
