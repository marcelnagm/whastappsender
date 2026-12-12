<?php

namespace App\Services\Analytics;

use App\Models\Deal;
use Illuminate\Support\Facades\DB;

/**
 * Return by lead source: the deals each source brought, what was won, and — when the account told us what it spent — cost, cost per won deal and ROI.
 * Costs are optional and entered per source and month (REST / MCP / the report card). Without a cost the source shows revenue only.
 */
class SourceRoi
{
    public function report(int $userId, ?int $days = null): array
    {
        $days = Period::days($days, 90);
        $since = Period::since($days);
        $deals = Deal::where('user_id', $userId)->where('created_at', '>=', $since)->get(['origin', 'source', 'status', 'value']);
        $groups = $deals->groupBy(fn ($d) => $this->key((string) ($d->origin ?: $d->source)));
        $costs = $this->costsFor($userId, $since->format('Y-m'));
        $rows = [];
        foreach ($groups->keys()->merge(array_keys($costs))->unique() as $src) {
            $g = $groups->get($src, collect());
            $won = $g->where('status', 'won');
            $revenue = round((float) $won->sum('value'), 2);
            $cost = isset($costs[$src]) ? round($costs[$src], 2) : null;
            $rows[] = ['source' => $src, 'deals' => $g->count(), 'won' => $won->count(), 'won_value' => $revenue, 'cost' => $cost,
                'cost_per_deal' => $cost !== null && $g->count() ? round($cost / $g->count(), 2) : null, 'cost_per_won' => $cost !== null && $won->count() ? round($cost / $won->count(), 2) : null,
                'roi_pct' => $cost !== null && $cost > 0 ? round(($revenue - $cost) / $cost * 100, 1) : null];
        }
        usort($rows, fn ($a, $b) => [$b['roi_pct'] ?? -INF, $b['won_value'], $a['source']] <=> [$a['roi_pct'] ?? -INF, $a['won_value'], $b['source']]);
        $withCost = array_filter($rows, fn ($r) => $r['roi_pct'] !== null);
        $spent = array_sum(array_column($withCost, 'cost'));
        $back = array_sum(array_column($withCost, 'won_value'));

        return ['days' => $days, 'spent' => round($spent, 2), 'roi_pct' => $spent > 0 ? round(($back - $spent) / $spent * 100, 1) : null, 'best_source' => $withCost ? array_values($withCost)[0]['source'] : null,
            'without_cost' => count($rows) - count($withCost), 'sources' => $rows];
    }

    public function key(string $source): string
    {
        return mb_strtolower(trim($source)) ?: 'unknown';
    }

    /** source => amount spent from the given month on */
    private function costsFor(int $userId, string $fromMonth): array
    {
        $out = [];
        foreach (DB::table('lead_source_costs')->where('user_id', $userId)->where('month', '>=', $fromMonth)->get(['source', 'amount']) as $r) {
            $out[$r->source] = ($out[$r->source] ?? 0) + (float) $r->amount;
        }

        return $out;
    }

    /** @return array<int,array{source:string,month:string,amount:float}> */
    public function costs(int $userId): array
    {
        return DB::table('lead_source_costs')->where('user_id', $userId)->orderByDesc('month')->orderBy('source')->get(['source', 'month', 'amount'])
            ->map(fn ($r) => ['source' => $r->source, 'month' => $r->month, 'amount' => (float) $r->amount])->all();
    }

    /** amount 0 removes the entry */
    public function setCost(int $userId, string $source, string $month, float $amount): void
    {
        $source = $this->key(mb_substr($source, 0, 60));
        $w = ['user_id' => $userId, 'source' => $source, 'month' => $month];
        if ($amount <= 0) {
            DB::table('lead_source_costs')->where($w)->delete();

            return;
        }
        DB::table('lead_source_costs')->updateOrInsert($w, ['amount' => round($amount, 2), 'updated_at' => now(), 'created_at' => now()]);
    }
}
