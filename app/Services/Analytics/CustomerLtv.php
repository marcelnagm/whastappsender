<?php

namespace App\Services\Analytics;

use App\Models\Contact;
use App\Models\Deal;

/** Lifetime value per customer: everything a contact has bought (won deals), the top ones, the average and the share that came back to buy again. */
class CustomerLtv
{
    public function report(int $userId, int $limit = 10): array
    {
        $by = Deal::where('user_id', $userId)->where('status', 'won')->whereNotNull('contact_id')->get(['contact_id', 'value', 'closed_at', 'created_at'])->groupBy('contact_id');
        $rows = $by->map(fn ($d, $cid) => ['contact_id' => (int) $cid, 'total' => round((float) $d->sum('value'), 2), 'deals' => $d->count(),
            'avg_ticket' => round((float) $d->avg('value'), 2), 'last_purchase' => optional($d->max(fn ($x) => $x->closed_at ?: $x->created_at))->toDateString()])->sortByDesc('total')->values();
        $names = Contact::where('user_id', $userId)->whereIn('id', $rows->take(min(max($limit, 1), 50))->pluck('contact_id'))->pluck('name', 'id');
        $top = $rows->take(min(max($limit, 1), 50))->map(fn ($r) => $r + ['name' => $names[$r['contact_id']] ?? null])->all();

        return ['customers' => $rows->count(), 'revenue' => round((float) $rows->sum('total'), 2), 'avg_ltv' => $rows->isEmpty() ? 0 : round((float) $rows->avg('total'), 2),
            'repeat_customers' => $rows->where('deals', '>', 1)->count(), 'repeat_rate_pct' => $rows->isEmpty() ? null : (int) round($rows->where('deals', '>', 1)->count() / $rows->count() * 100), 'top' => $top];
    }
}
