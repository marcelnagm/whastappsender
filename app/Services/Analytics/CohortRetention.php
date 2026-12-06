<?php

namespace App\Services\Analytics;

use App\Models\Deal;

/** Do customers come back: grouped by the month of their first purchase, the share that bought again 0, 1, 2... months later. */
class CohortRetention
{
    public function report(int $userId, int $months = 6): array
    {
        $months = min(max($months, 2), 12);
        $first = [];
        $buys = [];
        foreach (Deal::where('user_id', $userId)->where('status', 'won')->whereNotNull('contact_id')->get(['contact_id', 'closed_at', 'created_at']) as $d) {
            $t = $d->closed_at ?: $d->created_at;
            $buys[$d->contact_id][] = $t->year * 12 + $t->month;
        }
        $cohorts = [];
        foreach ($buys as $cid => $m) {
            $first[$cid] = min($m);
        }
        $now = now()->year * 12 + now()->month;
        $out = [];
        for ($c = $now - $months + 1; $c <= $now; $c++) {
            $members = array_keys(array_filter($first, fn ($f) => $f === $c));
            $row = ['cohort' => sprintf('%04d-%02d', intdiv($c - 1, 12), ($c - 1) % 12 + 1), 'customers' => count($members), 'retention_pct' => []];
            for ($k = 0; $k <= $now - $c; $k++) {
                $back = count(array_filter($members, fn ($cid) => in_array($c + $k, $buys[$cid], true)));
                $row['retention_pct'][] = $members ? (int) round($back / count($members) * 100) : null;
            }
            $out[] = $row;
        }

        return ['months' => $months, 'cohorts' => $out];
    }
}
