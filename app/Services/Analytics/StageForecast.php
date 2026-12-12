<?php

namespace App\Services\Analytics;

use App\Models\Deal;
use App\Models\DealStageEntry;
use App\Models\PipelineStage;

/**
 * What the open pipeline is likely to bring, stage by stage, from the account's own history: of the deals that were ever in a stage and have
 * since been closed, the share that was won. Expected revenue = open value in the stage x that share. A stage with fewer than {MIN_CLOSED}
 * closed deals borrows the overall win rate and says so.
 */
class StageForecast
{
    public const MIN_CLOSED = 5;

    public function report(int $userId, ?int $days = null): array
    {
        $days = Period::days($days, 180);
        $since = now()->subDays($days)->startOfDay();
        $closed = Deal::where('user_id', $userId)->whereIn('status', ['won', 'lost'])->where('closed_at', '>=', $since)->pluck('status', 'id');
        $wonAll = $closed->filter(fn ($s) => $s === 'won')->count();
        $overall = $closed->count() ? $wonAll / $closed->count() : null;
        $seen = [];
        foreach (DealStageEntry::where('user_id', $userId)->whereIn('deal_id', $closed->keys())->get(['deal_id', 'stage_id']) as $e) {
            $seen[$e->stage_id][$e->deal_id] = true;
        }
        $open = Deal::where('user_id', $userId)->where('status', 'open')->get(['stage_id', 'value'])->groupBy('stage_id');
        $rows = [];
        foreach (PipelineStage::where('user_id', $userId)->where(fn ($q) => $q->whereNull('kind')->orWhere('kind', 'open'))->orderBy('pipeline_id')->orderBy('position')->get() as $s) {
            $ids = array_keys($seen[$s->id] ?? []);
            $n = count($ids);
            $won = count(array_filter($ids, fn ($id) => ($closed[$id] ?? null) === 'won'));
            $basis = $n >= self::MIN_CLOSED ? 'stage' : ($overall !== null ? 'overall' : 'none');
            $p = $basis === 'stage' ? $won / $n : ($basis === 'overall' ? $overall : null);
            $g = $open->get($s->id, collect());
            $value = round((float) $g->sum('value'), 2);
            $rows[] = ['stage_id' => $s->id, 'stage' => $s->name, 'open_deals' => $g->count(), 'open_value' => $value, 'closed_sample' => $n, 'win_prob_pct' => $p === null ? null : round($p * 100, 1),
                'basis' => $basis, 'expected' => $p === null ? null : round($value * $p, 2)];
        }
        $open_value = round(array_sum(array_column($rows, 'open_value')), 2);
        $expected = round(array_sum(array_map(fn ($r) => $r['expected'] ?? 0, $rows)), 2);

        return ['days' => $days, 'overall_win_pct' => $overall === null ? null : round($overall * 100, 1), 'open_value' => $open_value, 'expected' => $expected,
            'expected_pct' => $open_value > 0 ? round($expected / $open_value * 100, 1) : null, 'stages' => $rows];
    }
}
