<?php

namespace App\Services\Analytics;

use App\Models\Deal;
use App\Models\User;

/** Who sells: won deals, value, conversion (won / closed) and average ticket per person. Deals nobody owns are listed on their own line. */
class SellerRanking
{
    public function report(int $userId, ?int $days = null, ?\Carbon\Carbon $until = null): array
    {
        $since = Period::since($days, 90, $until);
        $rows = Deal::where('user_id', $userId)->whereIn('status', ['won', 'lost'])
            ->where(fn ($q) => $q->where('closed_at', '>=', $since)->orWhere(fn ($w) => $w->whereNull('closed_at')->where('created_at', '>=', $since)))
            ->when($until, fn ($q) => $q->where(fn ($b) => $b->where('closed_at', '<=', $until)->orWhere(fn ($x) => $x->whereNull('closed_at')->where('created_at', '<=', $until))))
            ->get(['assigned_to', 'status', 'value'])->groupBy(fn ($d) => (int) $d->assigned_to);
        $names = User::whereIn('id', $rows->keys()->filter())->pluck('name', 'id');
        $list = $rows->map(function ($g, $id) use ($names) {
            $won = $g->where('status', 'won');
            $closed = $g->count();

            return ['member_id' => $id ?: null, 'name' => $id ? ($names[$id] ?? '#' . $id) : null, 'won' => $won->count(), 'lost' => $closed - $won->count(), 'value_won' => round((float) $won->sum('value'), 2),
                'conversion_pct' => round($won->count() / $closed * 100, 1), 'avg_ticket' => $won->count() ? round((float) $won->sum('value') / $won->count(), 2) : null];
        })->sortByDesc(fn ($r) => [$r['value_won'], $r['won']])->values();
        $top = $list->first(fn ($r) => $r['member_id'] !== null && $r['won'] > 0);

        return ['days' => Period::days($days), 'closed' => (int) ($list->sum('won') + $list->sum('lost')), 'won' => (int) $list->sum('won'), 'value_won' => round((float) $list->sum('value_won'), 2),
            'top' => $top['name'] ?? null, 'members' => $list->all()];
    }
}
