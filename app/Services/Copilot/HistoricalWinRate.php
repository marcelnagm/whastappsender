<?php

namespace App\Services\Copilot;

use App\Models\Contact;
use App\Models\Deal;
use App\Services\Contacts\ContactScorer;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Learns from the account's own closed deals: win rate by lead origin and by engagement tier of the contact (smoothed, and
 * ignored until there are enough closed deals). The predictive part of the lead score: the transparent rules of DealForecast are
 * blended with what really happened in this business, and the blend is explained in the reasons.
 */
class HistoricalWinRate
{
    public const MIN_SAMPLES = 5;     // closed deals needed in a group before it is trusted
    public const WEIGHT = 0.35;       // share of the history in the final chance

    /** @return array{origin:array<string,array{rate:float,n:int}>,tier:array<string,array{rate:float,n:int}>,total:int} */
    public function model(int $userId): array
    {
        return Cache::remember("win-rate-model:{$userId}", 600, function () use ($userId) {
            $closed = Deal::where('user_id', $userId)->whereIn('status', ['won', 'lost'])->with('contact:id,score')->get(['id', 'contact_id', 'status', 'origin']);
            $group = function (Collection $rows) {
                return $rows->filter(fn ($r) => $r['key'] !== null)->groupBy('key')->map(fn ($g) => ['n' => $g->count(), 'rate' => ($g->where('won', true)->count() + 1) / ($g->count() + 2)])
                    ->filter(fn ($g) => $g['n'] >= self::MIN_SAMPLES)->all();
            };
            $by = fn (callable $key) => $group($closed->map(fn ($d) => ['key' => $key($d), 'won' => $d->status === 'won']));

            return [
                'origin' => $by(fn ($d) => $d->origin ? mb_strtolower($d->origin) : null),
                'tier' => $by(fn ($d) => $d->contact && $d->contact->score !== null ? ContactScorer::tier((int) $d->contact->score) : null),
                'total' => $closed->count(),
            ];
        });
    }

    /**
     * @param Collection<int,Deal> $deals
     * @param array<int,array> $forecasts from DealForecast::scoreMany, by deal id
     * @return array<int,array> same shape; open deals with usable history get a blended score and one extra reason
     */
    public function blend(Collection $deals, array $forecasts): array
    {
        if (!config('copilot.history.enabled', true)) {
            return $forecasts;
        }
        foreach ($deals->where('status', 'open')->groupBy('user_id') as $userId => $group) {
            $m = $this->model((int) $userId);
            if (!$m['origin'] && !$m['tier']) {
                continue;
            }
            foreach ($group as $d) {
                $f = $forecasts[$d->id] ?? null;
                if (!$f || $f['score'] === null) {
                    continue;
                }
                $rates = [];
                $notes = [];
                $o = $d->origin ? ($m['origin'][mb_strtolower($d->origin)] ?? null) : null;
                if ($o) {
                    $rates[] = $o['rate'];
                    $notes[] = __('origin :o won :p% of :n closed deals', ['o' => $d->origin, 'p' => (int) round($o['rate'] * 100), 'n' => $o['n']]);
                }
                $score = $d->contact?->score;
                $t = $score !== null ? ($m['tier'][ContactScorer::tier((int) $score)] ?? null) : null;
                if ($t) {
                    $rates[] = $t['rate'];
                    $notes[] = __('contacts of this engagement level won :p% of :n closed deals', ['p' => (int) round($t['rate'] * 100), 'n' => $t['n']]);
                }
                if (!$rates) {
                    continue;
                }
                $hist = array_sum($rates) / count($rates) * 100;
                $new = (int) max(1, min(99, round((1 - self::WEIGHT) * $f['score'] + self::WEIGHT * $hist)));
                $forecasts[$d->id]['reasons'][] = ['delta' => $new - $f['score'], 'text' => __('History of this account') . ': ' . implode('; ', $notes)];
                $forecasts[$d->id]['score'] = $new;
                $forecasts[$d->id]['level'] = $new >= 66 ? 'hot' : ($new >= 36 ? 'warm' : 'cold');
            }
        }

        return $forecasts;
    }
}
