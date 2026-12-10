<?php

namespace App\Services\Analytics;

use App\Models\Deal;

/** Why deals are lost: count and value per reason, biggest first. Deals closed without a reason are grouped apart so the gap is visible. */
class LostReasons
{
    public function report(int $userId, ?int $days = null): array
    {
        $since = Period::since($days);
        $deals = Deal::where('user_id', $userId)->where('status', 'lost')
            ->where(fn ($q) => $q->where('closed_at', '>=', $since)->orWhere(fn ($w) => $w->whereNull('closed_at')->where('created_at', '>=', $since)))
            ->get(['lost_reason', 'value']);
        $groups = $deals->groupBy(fn ($d) => trim((string) $d->lost_reason) === '' ? '' : mb_strtolower(trim($d->lost_reason)));
        $total = $deals->count();
        $value = (float) $deals->sum('value');
        $list = $groups->map(fn ($g, $k) => ['reason' => $k === '' ? null : trim($g->first()->lost_reason), 'deals' => $g->count(), 'value' => round((float) $g->sum('value'), 2), 'share_pct' => round($g->count() / $total * 100, 1)])
            ->sortByDesc(fn ($r) => [$r['deals'], $r['value']])->values();
        $top = $list->first(fn ($r) => $r['reason'] !== null);

        return ['days' => Period::days($days), 'lost' => $total, 'value_lost' => round($value, 2), 'without_reason' => (int) ($groups[''] ?? collect())->count(),
            'top_reason' => $top['reason'] ?? null, 'reasons' => $list->all()];
    }
}
