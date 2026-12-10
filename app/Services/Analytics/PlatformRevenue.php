<?php

namespace App\Services\Analytics;

use Illuminate\Support\Facades\DB;

/**
 * Platform revenue and billing health (administrators only): recurring revenue today, cash received per month and the change against the
 * previous month, new and canceled subscriptions, and overdue invoices by gateway. Amounts are in the main currency unit; when more than
 * one currency was billed, the figures are for the one with the most revenue and the others are listed in `other_currencies`.
 */
class PlatformRevenue
{
    public function report(int $months = 6): array
    {
        $months = min(max($months, 2), 24);
        $from = now()->startOfMonth()->subMonthsNoOverflow($months - 1);
        $paid = DB::table('invoices')->where('status', 'paid')->whereNotNull('paid_at')->where('paid_at', '>=', $from)->get(['paid_at', 'amount_cents', 'credit_cents', 'currency']);
        $totals = [];
        foreach ($paid as $i) {
            $totals[$i->currency ?: 'BRL'] = ($totals[$i->currency ?: 'BRL'] ?? 0) + max(0, (int) $i->amount_cents - (int) $i->credit_cents);
        }
        $subs = DB::table('subscriptions as s')->join('plans as p', 'p.id', '=', 's.plan_id')->where('s.status', 'active')->get(['s.cycle', 'p.price_cents', 'p.yearly_price_cents', 'p.currency']);
        $mrrBy = [];
        foreach ($subs as $s) {
            $cents = $s->cycle === 'yearly' && $s->yearly_price_cents ? $s->yearly_price_cents / 12 : $s->price_cents;
            $mrrBy[$s->currency ?: 'BRL'] = ($mrrBy[$s->currency ?: 'BRL'] ?? 0) + $cents;
        }
        $weight = $totals;
        foreach ($mrrBy as $c => $v) {
            $weight[$c] = ($weight[$c] ?? 0) + $v;
        }
        arsort($weight);
        $currency = array_key_first($weight) ?? 'BRL';
        $others = array_values(array_diff(array_keys($weight), [$currency]));

        $list = [];
        for ($i = 0; $i < $months; $i++) {
            $m = $from->copy()->addMonthsNoOverflow($i)->format('Y-m');
            $list[$m] = ['month' => $m, 'revenue' => 0.0, 'invoices' => 0, 'new_subscriptions' => 0, 'canceled' => 0];
        }
        foreach ($paid as $i) {
            if (($i->currency ?: 'BRL') === $currency) {
                $m = substr((string) $i->paid_at, 0, 7);
                $list[$m]['revenue'] += max(0, (int) $i->amount_cents - (int) $i->credit_cents) / 100;
                $list[$m]['invoices']++;
            }
        }
        foreach (DB::table('subscriptions')->where('started_at', '>=', $from)->whereNotIn('status', ['pending'])->pluck('started_at') as $d) {
            $list[substr((string) $d, 0, 7)]['new_subscriptions']++;
        }
        foreach (DB::table('subscriptions')->where('canceled_at', '>=', $from)->pluck('canceled_at') as $d) {
            $list[substr((string) $d, 0, 7)]['canceled']++;
        }
        foreach ($list as &$l) {
            $l['revenue'] = round($l['revenue'], 2);
        }
        unset($l);
        $list = array_values($list);
        $cur = $list[$months - 1];
        $prev = $list[$months - 2];
        $change = $prev['revenue'] > 0 ? round(($cur['revenue'] - $prev['revenue']) / $prev['revenue'] * 100, 1) : null;

        $overdue = DB::table('invoices')->where('status', 'open')->whereNotNull('due_at')->where('due_at', '<', now())->get(['gateway', 'amount_cents', 'credit_cents', 'currency']);
        $byGateway = [];
        foreach ($overdue as $i) {
            if (($i->currency ?: 'BRL') !== $currency) {
                continue;
            }
            $g = $i->gateway ?: 'manual';
            $byGateway[$g] ??= ['gateway' => $g, 'invoices' => 0, 'amount' => 0.0];
            $byGateway[$g]['invoices']++;
            $byGateway[$g]['amount'] += max(0, (int) $i->amount_cents - (int) $i->credit_cents) / 100;
        }
        $byGateway = array_map(fn ($g) => $g + [], array_values($byGateway));
        usort($byGateway, fn ($a, $b) => $b['amount'] <=> $a['amount']);
        foreach ($byGateway as &$g) {
            $g['amount'] = round($g['amount'], 2);
        }
        unset($g);

        return ['currency' => $currency, 'other_currencies' => $others, 'mrr' => round(($mrrBy[$currency] ?? 0) / 100, 2), 'active_subscriptions' => count($subs),
            'revenue_this_month' => $cur['revenue'], 'revenue_last_month' => $prev['revenue'], 'change_pct' => $change,
            'trend' => $change === null ? null : ($change > 0 ? 'up' : ($change < 0 ? 'down' : 'flat')),
            'new_this_month' => $cur['new_subscriptions'], 'canceled_this_month' => $cur['canceled'],
            'overdue_invoices' => array_sum(array_column($byGateway, 'invoices')), 'overdue_amount' => round(array_sum(array_column($byGateway, 'amount')), 2), 'overdue_by_gateway' => $byGateway, 'months' => $list];
    }
}
