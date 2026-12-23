<?php

namespace App\Services\Analytics;

use App\Models\Deal;
use App\Models\DealStageEntry;
use App\Models\PipelineStage;

/**
 * Where open deals get stuck. For each open stage: the typical stay (median of the stays that ended in the period) and the open deals
 * that already stayed longer than {FACTOR}x that. The bottleneck is the stage holding the most value past its normal time.
 */
class StageBottlenecks
{
    public const FACTOR = 1.5;
    /** a stay of less than this many days is never "late" (a median of 0 would flag everything) */
    public const MIN_DAYS = 1;

    public function report(int $userId, ?int $days = null): array
    {
        $days = Period::days($days, 180);
        $since = now()->subDays($days)->startOfDay();
        $stages = PipelineStage::where('user_id', $userId)->where(fn ($q) => $q->whereNull('kind')->orWhere('kind', 'open'))->orderBy('pipeline_id')->orderBy('position')->get();
        $done = DealStageEntry::where('user_id', $userId)->whereNotNull('left_at')->where('entered_at', '>=', $since)->get(['stage_id', 'entered_at', 'left_at'])
            ->groupBy('stage_id')->map(fn ($g) => $g->map(fn ($e) => max(0, $e->entered_at->floatDiffInDays($e->left_at, true)))->sort()->values());
        $open = Deal::where('user_id', $userId)->where('status', 'open')->get(['id', 'title', 'stage_id', 'value']);
        $enteredAt = DealStageEntry::where('user_id', $userId)->whereNull('left_at')->whereIn('deal_id', $open->pluck('id'))->get(['deal_id', 'stage_id', 'entered_at'])->keyBy(fn ($e) => $e->deal_id . ':' . $e->stage_id);

        $rows = [];
        foreach ($stages as $s) {
            $v = $done->get($s->id);
            $median = $v && $v->count() ? round($v->count() % 2 ? $v[intdiv($v->count(), 2)] : ($v[$v->count() / 2 - 1] + $v[$v->count() / 2]) / 2, 1) : null;
            $limit = $median === null ? null : max(self::MIN_DAYS, $median * self::FACTOR);
            $deals = $open->where('stage_id', $s->id);
            $stuck = [];
            foreach ($deals as $d) {
                $e = $enteredAt->get($d->id . ':' . $s->id);
                $age = $e ? round($e->entered_at->floatDiffInDays(now(), true), 1) : null;
                if ($limit !== null && $age !== null && $age > $limit) {
                    $stuck[] = ['deal_id' => $d->id, 'title' => $d->title, 'value' => round((float) $d->value, 2), 'days_in_stage' => $age];
                }
            }
            usort($stuck, fn ($a, $b) => $b['days_in_stage'] <=> $a['days_in_stage']);
            $rows[] = ['stage_id' => $s->id, 'stage' => $s->name, 'typical_days' => $median, 'stays' => $v ? $v->count() : 0, 'open_deals' => $deals->count(), 'stuck_deals' => count($stuck),
                'stuck_value' => round(array_sum(array_column($stuck, 'value')), 2), 'oldest_days' => $stuck[0]['days_in_stage'] ?? null, 'deals' => array_slice($stuck, 0, 5)];
        }
        $worst = collect($rows)->filter(fn ($r) => $r['stuck_deals'] > 0)->sortByDesc(fn ($r) => [$r['stuck_value'], $r['stuck_deals']])->first();

        return ['days' => $days, 'factor' => self::FACTOR, 'stuck_deals' => array_sum(array_column($rows, 'stuck_deals')), 'stuck_value' => round(array_sum(array_column($rows, 'stuck_value')), 2),
            'bottleneck' => $worst['stage'] ?? null, 'stages' => $rows];
    }
}
