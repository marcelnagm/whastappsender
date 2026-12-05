<?php

namespace App\Services\Copilot;

use App\Models\Deal;
use App\Models\TeamGoal;
use App\Models\User;
use App\Services\Forecast\DealForecast;
use Illuminate\Support\Carbon;

/**
 * Where the month is heading against the "value won" goals of Team performance. Two readings, both shown: the pace (what was won so far,
 * extended to the end of the month) and the pipeline (what was won plus the open deals expected to close before month end, each weighted by
 * its chance to close). The projection is the higher of the two. Nothing here spends AI: it is arithmetic over the account's own deals.
 */
class RevenueForecast
{
    public function __construct(private DealForecast $deals)
    {
    }

    /** @return array{month:string,days_elapsed:int,days_left:int,team:array,people:array<int,array>} */
    public function forecast(User $owner, ?Carbon $at = null): array
    {
        $at = ($at ?? now())->copy();
        $from = $at->copy()->startOfMonth();
        $to = $at->copy()->endOfMonth();
        $elapsed = max(1, $at->day);
        $total = $from->daysInMonth;

        $won = Deal::where('user_id', $owner->id)->where('status', 'won')->whereBetween('closed_at', [$from, $to])->get(['id', 'assigned_to', 'value']);
        $open = Deal::where('user_id', $owner->id)->where('status', 'open')->whereNotNull('expected_close_date')
            ->whereBetween('expected_close_date', [$at->copy()->startOfDay(), $to->copy()->startOfDay()])->get();
        $scores = $this->deals->scoreMany($open);
        $goals = TeamGoal::where('user_id', $owner->id)->where('metric', 'won_value')->pluck('target', 'member_id');
        $names = \DB::table('users')->pluck('name', 'id');

        $line = function (?int $member) use ($won, $open, $scores, $goals, $elapsed, $total, $at) {
            $w = $member === null ? $won : $won->where('assigned_to', $member);
            $o = $member === null ? $open : $open->where('assigned_to', $member);
            $sum = round((float) $w->sum('value'), 2);
            $pace = round($sum / $elapsed * $total, 2);
            $weighted = $this->deals->weightedValue($o->values(), $scores);
            $projected = round(max($pace, $sum + $weighted), 2);
            $target = isset($goals[$member ?? 0]) ? (float) $goals[$member ?? 0] : null;

            return ['won' => $sum, 'deals_won' => $w->count(), 'pace' => $pace, 'pipeline_weighted' => $weighted, 'open_deals_closing' => $o->count(), 'projected' => $projected, 'target' => $target]
                + self::status($sum, $projected, $target, max(0, $total - $at->day));
        };

        $people = [];
        foreach ($won->pluck('assigned_to')->merge($goals->keys())->filter()->unique() as $id) {
            $people[] = ['member_id' => (int) $id, 'name' => $names[$id] ?? '#' . $id] + $line((int) $id);
        }

        return ['month' => $at->format('Y-m'), 'days_elapsed' => $at->day, 'days_left' => max(0, $total - $at->day), 'team' => $line(null), 'people' => $people];
    }

    /** @return array{status:string,pct:?int,missing:?float,needed_per_day:?float} */
    public static function status(float $won, float $projected, ?float $target, int $daysLeft): array
    {
        if (!$target || $target <= 0) {
            return ['status' => 'no_goal', 'pct' => null, 'missing' => null, 'needed_per_day' => null];
        }
        $missing = round(max(0, $target - $won), 2);
        $status = $won >= $target ? 'reached' : ($projected >= $target * 0.9 ? 'on_track' : 'behind');

        return ['status' => $status, 'pct' => (int) min(100, round($won / $target * 100)), 'missing' => $missing, 'needed_per_day' => $daysLeft > 0 ? round($missing / $daysLeft, 2) : null];
    }

    /** Set (or change) the "value won" goal of the month; member 0 = the whole team. */
    public function setGoal(User $owner, float $target, int $member = 0): TeamGoal
    {
        return TeamGoal::updateOrCreate(['user_id' => $owner->id, 'member_id' => $member, 'metric' => 'won_value'], ['target' => $target]);
    }
}
