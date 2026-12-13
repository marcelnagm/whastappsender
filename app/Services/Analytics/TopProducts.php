<?php

namespace App\Services\Analytics;

use Illuminate\Support\Facades\DB;

/** What actually sells: products on won deals, by revenue, with quantity, deals, average ticket, share and the change against the previous period. */
class TopProducts
{
    public function report(int $userId, ?int $days = null, int $limit = 20, ?\Carbon\Carbon $until = null): array
    {
        $days = Period::days($days, 90);
        $now = $until ?? now();
        $cut = $now->copy()->subDays($days)->startOfDay();
        $from = $now->copy()->subDays($days * 2)->startOfDay();
        $rows = DB::table('deal_items as i')->join('deals as d', 'd.id', '=', 'i.deal_id')
            ->where('d.user_id', $userId)->where('d.status', 'won')->where('d.closed_at', '>=', $from)->when($until, fn ($q) => $q->where('d.closed_at', '<=', $until))
            ->get(['i.deal_id', 'i.product_id', 'i.name', 'i.unit_price', 'i.quantity', 'i.discount_pct', 'd.closed_at', 'd.origin', 'd.source']);
        $cur = [];
        $prev = [];
        foreach ($rows as $r) {
            $key = $r->product_id ? 'p' . $r->product_id : 'n' . mb_strtolower(trim((string) $r->name));
            $rev = (float) $r->unit_price * (float) $r->quantity * (1 - (float) $r->discount_pct / 100);
            if ($r->closed_at >= $cut->format('Y-m-d H:i:s')) {
                $p = &$cur[$key];
                $p['name'] ??= (string) $r->name;
                $p['revenue'] = ($p['revenue'] ?? 0) + $rev;
                $p['quantity'] = ($p['quantity'] ?? 0) + (float) $r->quantity;
                $p['deals'][$r->deal_id] = true;
                $o = trim((string) ($r->origin ?: $r->source)) ?: 'unknown';
                $p['origins'][$o] = ($p['origins'][$o] ?? 0) + 1;
                unset($p);
            } else {
                $prev[$key] = ($prev[$key] ?? 0) + $rev;
            }
        }
        $total = array_sum(array_column($cur, 'revenue'));
        $list = [];
        foreach ($cur as $key => $p) {
            $deals = count($p['deals']);
            $before = $prev[$key] ?? 0;
            arsort($p['origins']);
            $list[] = ['name' => $p['name'], 'deals' => $deals, 'quantity' => round($p['quantity'], 2), 'revenue' => round($p['revenue'], 2), 'share_pct' => $total > 0 ? round($p['revenue'] / $total * 100, 1) : null,
                'avg_ticket' => round($p['revenue'] / $deals, 2), 'top_origin' => (string) array_key_first($p['origins']),
                'change_pct' => $before > 0 ? round(($p['revenue'] - $before) / $before * 100, 1) : null, 'trend' => $before > 0 ? ($p['revenue'] > $before ? 'up' : ($p['revenue'] < $before ? 'down' : 'flat')) : 'new'];
        }
        usort($list, fn ($a, $b) => [$b['revenue'], $a['name']] <=> [$a['revenue'], $b['name']]);

        return ['days' => $days, 'revenue' => round($total, 2), 'products' => count($list), 'top' => $list[0]['name'] ?? null, 'list' => array_slice($list, 0, max(1, min($limit, 100)))];
    }
}
