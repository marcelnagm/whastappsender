<?php

namespace App\Services\Analytics;

use App\Models\Deal;
use App\Models\PipelineStage;
use Illuminate\Support\Facades\DB;

/** How fast deals move: the sales cycle (creation to close) and the average days a deal sits in each stage. Counting only, no AI. */
class PipelineVelocity
{
    public function report(int $userId, ?int $days = null): array
    {
        $since = Period::since($days);
        $cycle = fn (string $status) => Deal::where('user_id', $userId)->where('status', $status)->whereNotNull('closed_at')->where('closed_at', '>=', $since)->get(['created_at', 'closed_at'])
            ->map(fn ($d) => max(0, (int) $d->created_at->diffInSeconds($d->closed_at, true) / 86400));
        $won = $cycle('won');
        $lost = $cycle('lost');

        $names = PipelineStage::where('user_id', $userId)->orderBy('position')->pluck('name', 'id');
        $entries = DB::table('deal_stage_entries')->where('user_id', $userId)->where('entered_at', '>=', $since)->get(['stage_id', 'deal_id', 'entered_at', 'left_at']);
        $stages = [];
        foreach ($entries->groupBy('stage_id') as $sid => $rows) {
            $spent = $rows->map(fn ($e) => max(0, (strtotime($e->left_at ?: now()) - strtotime($e->entered_at)) / 86400));
            $stages[] = ['stage_id' => (int) $sid, 'name' => $names[$sid] ?? '#' . $sid, 'deals' => $rows->pluck('deal_id')->unique()->count(), 'avg_days' => round($spent->avg(), 1)];
        }
        usort($stages, fn ($a, $b) => $b['avg_days'] <=> $a['avg_days']);

        return ['days' => Period::days($days), 'won_cycle_days' => $won->isEmpty() ? null : round($won->avg(), 1), 'won_deals' => $won->count(),
            'lost_cycle_days' => $lost->isEmpty() ? null : round($lost->avg(), 1), 'lost_deals' => $lost->count(), 'slowest_stage' => $stages[0]['name'] ?? null, 'stages' => $stages];
    }
}
