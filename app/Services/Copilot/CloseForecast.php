<?php

namespace App\Services\Copilot;

use App\Models\Deal;
use App\Services\Forecast\DealForecast;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * When each open deal is likely to close. The date comes from the best evidence available: the expected close date typed on the deal, or else
 * the account's own history (the median time from creation to win of the deals won in the last year, needing at least MIN_WON of them), shifted to
 * "today + a few days" when the deal is already older than that. Together with the chance to close of DealForecast. No AI: it is arithmetic over
 * the account's own deals, and says so in `basis`.
 */
class CloseForecast
{
    public const MIN_WON = 3;

    public function __construct(private DealForecast $deals)
    {
    }

    /** Median days from creation to win, or null with too little history. */
    public function typicalCycleDays(int $userId): ?int
    {
        return Cache::remember("close-cycle:{$userId}", 600, function () use ($userId) {
            $d = Deal::where('user_id', $userId)->where('status', 'won')->whereNotNull('closed_at')->where('closed_at', '>=', now()->subYear())->get(['created_at', 'closed_at'])
                ->map(fn ($x) => max(0, (int) $x->created_at->diffInDays($x->closed_at, true)))->sort()->values();
            if ($d->count() < self::MIN_WON) {
                return null;
            }
            $mid = intdiv($d->count(), 2);

            return (int) ($d->count() % 2 ? $d[$mid] : round(($d[$mid - 1] + $d[$mid]) / 2));
        });
    }

    /** @return array<int,array<string,mixed>> open deals, soonest first (deals without a date last) */
    public function forecast(int $userId, int $limit = 50, ?int $dealId = null): array
    {
        $q = Deal::where('user_id', $userId)->where('status', 'open');
        if ($dealId) {
            $q->where('id', $dealId);
        }
        $deals = $q->orderByDesc('value')->limit(min(max($limit, 1), 200))->get();
        $scores = $this->deals->scoreMany($deals);
        $cycle = $this->typicalCycleDays($userId);
        $today = now()->startOfDay();

        $out = $deals->map(function (Deal $d) use ($scores, $cycle, $today) {
            [$date, $basis] = $this->date($d, $cycle, $today);

            return ['deal_id' => $d->id, 'title' => $d->title, 'value' => (float) $d->value, 'chance' => $scores[$d->id]['score'] ?? null, 'level' => $scores[$d->id]['level'] ?? null,
                'estimated_close' => $date?->toDateString(), 'basis' => $basis, 'days_open' => (int) $d->created_at->copy()->startOfDay()->diffInDays($today, true),
                'overdue' => $d->expected_close_date ? $d->expected_close_date->lt($today) : false, 'cycle_days' => $cycle];
        })->all();
        usort($out, fn ($a, $b) => [$a['estimated_close'] === null, $a['estimated_close']] <=> [$b['estimated_close'] === null, $b['estimated_close']]);

        return $out;
    }

    /** @return array{0:?Carbon,1:string} */
    private function date(Deal $d, ?int $cycle, Carbon $today): array
    {
        if ($d->expected_close_date) {
            return [$d->expected_close_date->copy()->startOfDay(), 'expected_date'];
        }
        if ($cycle === null) {
            return [null, 'none'];
        }
        $at = $d->created_at->copy()->startOfDay()->addDays($cycle);

        return [$at->lt($today) ? $today->copy()->addDays(max(1, (int) ceil($cycle * 0.25))) : $at, 'history'];
    }
}
