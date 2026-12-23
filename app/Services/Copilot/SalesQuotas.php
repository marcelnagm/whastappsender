<?php

namespace App\Services\Copilot;

use App\Models\Deal;
use App\Models\SalesQuota;
use App\Models\TeamGoal;
use App\Models\User;
use App\Services\Forecast\DealForecast;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Sales quotas per person and per period (a month "2026-12" or a quarter "2026-Q4"), with attainment and forecast against each one.
 * Value won counts deals won in the period, by the person they are assigned to. The projection is the best of the pace so far and
 * what is won plus the weighted open pipeline closing in the rest of the period. A period without its own quota uses the flat monthly
 * goal of Team performance (months only); the team quota is its own figure when set, otherwise the sum of the people's quotas.
 */
class SalesQuotas
{
    public function __construct(private DealForecast $deals)
    {
    }

    /** @return array{0:Carbon,1:Carbon,2:string} start, end, normalized key */
    public static function range(string $period): array
    {
        $p = strtoupper(trim($period));
        if (preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $p, $m)) {
            $s = Carbon::create((int) $m[1], (int) $m[2], 1)->startOfDay();

            return [$s, $s->copy()->endOfMonth(), $m[1] . '-' . $m[2]];
        }
        if (preg_match('/^(\d{4})-Q([1-4])$/', $p, $m)) {
            $s = Carbon::create((int) $m[1], ((int) $m[2] - 1) * 3 + 1, 1)->startOfDay();

            return [$s, $s->copy()->addMonths(2)->endOfMonth(), $m[1] . '-Q' . $m[2]];
        }
        throw ValidationException::withMessages(['period' => __('Use a month (2026-12) or a quarter (2026-Q4).')]);
    }

    public static function current(?Carbon $at = null): string
    {
        return ($at ?? now())->format('Y-m');
    }

    private function member(User $owner, int $id): void
    {
        if ($id !== 0 && $id !== (int) $owner->id && !User::where('parent_user_id', $owner->id)->whereKey($id)->exists()) {
            throw ValidationException::withMessages(['member_id' => __('Choose someone from your team.')]);
        }
    }

    public function set(User $owner, int $member, string $period, float $target): SalesQuota
    {
        $key = self::range($period)[2];
        $this->member($owner, $member);
        if (!($target > 0 && $target <= 9999999999)) {
            throw ValidationException::withMessages(['target' => __('The target must be greater than zero.')]);
        }

        return SalesQuota::updateOrCreate(['user_id' => $owner->id, 'member_id' => $member, 'period' => $key], ['target' => round($target, 2)]);
    }

    public function list(User $owner, ?string $period = null): array
    {
        $names = User::where(fn ($q) => $q->where('id', $owner->id)->orWhere('parent_user_id', $owner->id))->pluck('name', 'id');
        $q = SalesQuota::where('user_id', $owner->id)->orderByDesc('period')->orderBy('member_id');
        if ($period) {
            $q->where('period', self::range($period)[2]);
        }

        return $q->limit(500)->get()->map(fn (SalesQuota $s) => ['id' => $s->id, 'member_id' => $s->member_id, 'name' => $s->member_id ? ($names[$s->member_id] ?? '#' . $s->member_id) : null, 'period' => $s->period, 'target' => $s->target])->all();
    }

    /** @return array{period:string,from:string,to:string,days_elapsed:int,days_left:int,team:array,people:array} */
    public function attainment(User $owner, string $period, ?Carbon $at = null): array
    {
        [$from, $to, $key] = self::range($period);
        $at = ($at ?? now())->copy();
        $days = (int) $from->diffInDays($to, true) + 1;
        $elapsed = $at->lt($from) ? 0 : ($at->gt($to) ? $days : (int) $from->diffInDays($at->copy()->startOfDay(), true) + 1);
        $left = $days - $elapsed;

        $won = Deal::where('user_id', $owner->id)->where('status', 'won')->whereBetween('closed_at', [$from, $to->copy()->endOfDay()])->get(['id', 'assigned_to', 'value']);
        $open = $left > 0 ? Deal::where('user_id', $owner->id)->where('status', 'open')->whereNotNull('expected_close_date')
            ->whereBetween('expected_close_date', [max($at->copy()->startOfDay(), $from)->toDateString(), $to->toDateString()])->get() : collect();
        $scores = $open->isEmpty() ? [] : $this->deals->scoreMany($open);

        $quotas = SalesQuota::where('user_id', $owner->id)->where('period', $key)->pluck('target', 'member_id');
        if (strlen($key) === 7 && !str_contains($key, 'Q')) { // months fall back to the flat monthly goal
            foreach (TeamGoal::where('user_id', $owner->id)->where('metric', 'won_value')->pluck('target', 'member_id') as $m => $t) {
                $quotas[$m] ??= (float) $t;
            }
        }
        $names = User::where(fn ($q) => $q->where('id', $owner->id)->orWhere('parent_user_id', $owner->id))->pluck('name', 'id');

        $line = function (?int $member, ?float $target) use ($won, $open, $scores, $elapsed, $days, $left) {
            $w = $member === null ? $won : $won->where('assigned_to', $member);
            $o = $member === null ? $open : $open->where('assigned_to', $member);
            $sum = round((float) $w->sum('value'), 2);
            $pace = $elapsed > 0 ? round($sum / $elapsed * $days, 2) : 0.0;
            $weighted = $o->isEmpty() ? 0.0 : $this->deals->weightedValue($o->values(), $scores);
            $projected = $left <= 0 ? $sum : round(max($pace, $sum + $weighted), 2);

            return ['won' => $sum, 'deals_won' => $w->count(), 'pace' => $pace, 'pipeline_weighted' => $weighted, 'projected' => $projected, 'target' => $target] + RevenueForecast::status($sum, $projected, $target, $left);
        };

        $ids = $won->pluck('assigned_to')->merge($quotas->keys())->filter()->unique()->values();
        $people = [];
        $sumTargets = 0.0;
        foreach ($ids as $id) {
            $t = isset($quotas[$id]) ? (float) $quotas[$id] : null;
            $sumTargets += $t ?? 0;
            $people[] = ['member_id' => (int) $id, 'name' => $names[$id] ?? '#' . $id] + $line((int) $id, $t);
        }
        $teamTarget = isset($quotas[0]) ? (float) $quotas[0] : ($sumTargets > 0 ? round($sumTargets, 2) : null);

        return ['period' => $key, 'from' => $from->toDateString(), 'to' => $to->toDateString(), 'days_elapsed' => $elapsed, 'days_left' => $left,
            'team' => $line(null, $teamTarget) + ['target_source' => isset($quotas[0]) ? 'team_quota' : ($sumTargets > 0 ? 'sum_of_people' : null)], 'people' => $people];
    }

    /** Attainment % of one person (null = team) over the last $n months, oldest first. */
    public function history(User $owner, ?int $member, int $n = 6, ?Carbon $at = null): array
    {
        $at = ($at ?? now())->copy()->startOfMonth();
        $out = [];
        for ($i = $n - 1; $i >= 0; $i--) {
            $p = $at->copy()->subMonths($i)->format('Y-m');
            $a = $this->attainment($owner, $p, $at->copy()->subMonths($i)->endOfMonth());
            $row = $member === null ? $a['team'] : (collect($a['people'])->firstWhere('member_id', $member) ?? ['won' => 0.0, 'target' => null]);
            $out[] = ['period' => $p, 'won' => $row['won'], 'target' => $row['target'], 'pct' => $row['target'] ? (int) round($row['won'] / $row['target'] * 100) : null];
        }

        return $out;
    }
}
