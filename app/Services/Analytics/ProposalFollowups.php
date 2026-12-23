<?php

namespace App\Services\Analytics;

use App\Models\Deal;
use App\Models\Proposal;

/** Proposals sent and still unanswered after N days: never opened, or opened with no decision. Oldest first, so a person knows whom to chase. */
class ProposalFollowups
{
    public function list(int $userId, int $afterDays = 3, int $limit = 50): array
    {
        $afterDays = min(max($afterDays, 1), 90);
        $rows = Proposal::where('user_id', $userId)->whereNotNull('sent_at')->whereNull('answered_at')->whereIn('status', ['sent', 'viewed'])->where('sent_at', '<=', now()->subDays($afterDays))
            ->orderBy('sent_at')->limit(min(max($limit, 1), 200))->get();
        $deals = Deal::whereIn('id', $rows->pluck('deal_id')->filter())->pluck('title', 'id');
        $items = $rows->map(fn ($p) => ['proposal_id' => $p->id, 'number' => $p->number, 'title' => $p->title, 'deal' => $deals[$p->deal_id] ?? null, 'total' => (float) $p->total,
            'days_waiting' => (int) $p->sent_at->diffInDays(now(), true), 'state' => $p->viewed_at ? 'viewed_no_answer' : 'not_viewed', 'expired' => $p->valid_until ? $p->valid_until->isPast() : false])->all();

        return ['after_days' => $afterDays, 'count' => count($items), 'value_at_stake' => round(array_sum(array_column($items, 'total')), 2), 'proposals' => $items];
    }
}
