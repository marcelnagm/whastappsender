<?php

namespace App\Services\Analytics;

use Illuminate\Support\Facades\DB;

/** Is the contact base growing and alive: new contacts and people who asked to stop, month by month, plus how many are active, dormant or opted out today. */
class ContactBaseHealth
{
    public function report(int $userId, int $months = 6): array
    {
        $months = min(max($months, 2), 24);
        $from = now()->startOfMonth()->subMonthsNoOverflow($months - 1);
        $list = [];
        for ($i = 0; $i < $months; $i++) {
            $m = $from->copy()->addMonthsNoOverflow($i)->format('Y-m');
            $list[$m] = ['month' => $m, 'new' => 0, 'opted_out' => 0, 'net' => 0];
        }
        $month = fn ($d) => substr((string) $d, 0, 7);
        foreach (DB::table('contacts')->where('user_id', $userId)->where('created_at', '>=', $from)->selectRaw('created_at as d')->cursor() as $c) {
            $list[$month($c->d)]['new']++;
        }
        foreach (DB::table('consent_logs')->where('user_id', $userId)->where('action', 'revoked')->where('created_at', '>=', $from)->selectRaw('created_at as d')->cursor() as $c) {
            $list[$month($c->d)]['opted_out']++;
        }
        foreach ($list as &$l) {
            $l['net'] = $l['new'] - $l['opted_out'];
        }
        unset($l);

        $total = (int) DB::table('contacts')->where('user_id', $userId)->count();
        $out = (int) DB::table('contacts')->where('user_id', $userId)->where(fn ($q) => $q->where('ignore_me', 1)->orWhere('consent_status', 'revoked'))->count();
        $since = now()->subDays(90);
        $active = (int) DB::table('contacts as c')->where('c.user_id', $userId)->whereNull('c.ignore_me')->where('c.consent_status', '!=', 'revoked')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('chats as ch')->whereColumn('ch.contact_id', 'c.id')->where('ch.last_message_at', '>=', $since))->count();
        $dormant = max(0, $total - $out - $active);
        $cur = end($list);

        return ['total' => $total, 'active_90d' => $active, 'dormant' => $dormant, 'opted_out' => $out, 'active_pct' => $total > 0 ? round($active / $total * 100, 1) : null,
            'net_this_month' => $cur['net'], 'months' => array_values($list)];
    }
}
