<?php

namespace App\Services\Analytics;

use App\Models\Deal;
use App\Models\PipelineStage;
use Illuminate\Support\Facades\DB;

/** Conversion between the stages of a pipeline: how many deals reached each stage and what share of the previous stage that is. */
class StageFunnel
{
    public function report(int $userId, ?int $pipelineId = null, ?int $days = null): array
    {
        $since = Period::since($days);
        $q = PipelineStage::where('user_id', $userId)->orderBy('position');
        if ($pipelineId) {
            $q->where('pipeline_id', $pipelineId);
        }
        $reached = DB::table('deal_stage_entries')->where('user_id', $userId)->where('entered_at', '>=', $since)->select('stage_id', DB::raw('count(distinct deal_id) as n'))->groupBy('stage_id')->pluck('n', 'stage_id');
        $rows = [];
        $prev = null;
        foreach ($q->get() as $s) {
            $n = (int) ($reached[$s->id] ?? 0);
            $rows[] = ['stage_id' => $s->id, 'name' => $s->name, 'kind' => $s->kind, 'reached' => $n, 'from_previous_pct' => $prev === null || $prev === 0 ? null : (int) round($n / $prev * 100)];
            $prev = $n;
        }
        $deals = Deal::where('user_id', $userId)->where('created_at', '>=', $since)->when($pipelineId, fn ($x) => $x->where('pipeline_id', $pipelineId));
        $won = (clone $deals)->where('status', 'won')->count();
        $lost = (clone $deals)->where('status', 'lost')->count();

        return ['days' => Period::days($days), 'stages' => $rows, 'created' => (clone $deals)->count(), 'won' => $won, 'lost' => $lost, 'win_rate_pct' => $won + $lost ? (int) round($won / ($won + $lost) * 100) : null];
    }
}
