<?php

namespace App\Services\Analytics;

use App\Models\Deal;

/** Which source brings the deals that close: per deal origin (the channel or source recorded on the deal), the volume, the win rate and the value won. */
class LeadSources
{
    public function report(int $userId, ?int $days = null): array
    {
        $deals = Deal::where('user_id', $userId)->where('created_at', '>=', Period::since($days))->get(['origin', 'source', 'status', 'value']);
        $rows = $deals->groupBy(fn ($d) => trim((string) ($d->origin ?: $d->source)) ?: 'unknown')->map(function ($g, $src) {
            $won = $g->where('status', 'won');
            $closed = $won->count() + $g->where('status', 'lost')->count();

            return ['source' => $src, 'deals' => $g->count(), 'won' => $won->count(), 'lost' => $g->where('status', 'lost')->count(), 'open' => $g->where('status', 'open')->count(),
                'win_rate_pct' => $closed ? (int) round($won->count() / $closed * 100) : null, 'won_value' => round((float) $won->sum('value'), 2)];
        })->sortByDesc('won_value')->values()->all();

        return ['days' => Period::days($days), 'best_source' => $rows[0]['source'] ?? null, 'sources' => $rows];
    }
}
