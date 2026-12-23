<?php

namespace App\Services\Analytics;

use App\Models\Contact;
use App\Models\Deal;

/**
 * Do customers come back, and who is late: per contact with won deals, the number of purchases and the usual days between them.
 * A customer is "due" when the time since the last purchase is past 1.25x their own usual interval (one-time buyers use the median of everybody).
 */
class Repurchase
{
    public const LATE_FACTOR = 1.25;

    public function report(int $userId, ?int $days = null, int $limit = 20): array
    {
        $days = Period::days($days, 365);
        $since = now()->subDays($days)->startOfDay();
        $by = Deal::where('user_id', $userId)->where('status', 'won')->whereNotNull('contact_id')->whereNotNull('closed_at')->where('closed_at', '>=', $since)->orderBy('closed_at')->get(['contact_id', 'value', 'closed_at'])->groupBy('contact_id');
        $intervals = [];
        $people = [];
        foreach ($by as $cid => $g) {
            $dates = $g->pluck('closed_at')->values();
            $gaps = [];
            for ($i = 1; $i < $dates->count(); $i++) {
                $gaps[] = $dates[$i - 1]->floatDiffInDays($dates[$i], true);
            }
            $intervals = array_merge($intervals, $gaps);
            $people[$cid] = ['purchases' => $g->count(), 'value' => (float) $g->sum('value'), 'last' => $dates->last(), 'avg_gap' => $gaps ? array_sum($gaps) / count($gaps) : null];
        }
        sort($intervals);
        $c = count($intervals);
        $median = $c ? ($c % 2 ? $intervals[intdiv($c, 2)] : ($intervals[$c / 2 - 1] + $intervals[$c / 2]) / 2) : null;
        $names = Contact::whereIn('id', array_keys($people))->pluck('name', 'id');
        $due = [];
        foreach ($people as $cid => $p) {
            $usual = $p['avg_gap'] ?? $median;
            $since_last = $p['last']->floatDiffInDays(now(), true);
            if ($usual !== null && $usual > 0 && $since_last > $usual * self::LATE_FACTOR) {
                $due[] = ['contact_id' => (int) $cid, 'name' => $names[$cid] ?? '#' . $cid, 'purchases' => $p['purchases'], 'total_value' => round($p['value'], 2), 'days_since_last' => (int) round($since_last), 'usual_days' => (int) round($usual), 'late_days' => (int) round($since_last - $usual)];
            }
        }
        usort($due, fn ($a, $b) => [$b['total_value'], $b['late_days']] <=> [$a['total_value'], $a['late_days']]);
        $repeat = count(array_filter($people, fn ($p) => $p['purchases'] >= 2));
        $n = count($people);

        return ['days' => $days, 'customers' => $n, 'repeat_customers' => $repeat, 'repeat_rate_pct' => $n ? round($repeat / $n * 100, 1) : null, 'median_days_between' => $median === null ? null : (int) round($median),
            'due_count' => count($due), 'due_value' => round(array_sum(array_column($due, 'total_value')), 2), 'due' => array_slice($due, 0, max(1, min($limit, 100)))];
    }
}
