<?php

namespace App\Services\Analytics;

use Illuminate\Support\Facades\DB;

/**
 * Early warning for number blocking: per week, how many messages failed, how many contacts had no WhatsApp,
 * how many were held back for opt-out and how many people asked to stop. Counting only.
 */
class SendHealth
{
    public function report(int $userId, ?int $days = null): array
    {
        $days = Period::days($days, 28);
        $since = now()->subDays($days)->startOfDay();
        $weeks = [];
        $week = fn ($d) => \Carbon\Carbon::parse($d)->startOfWeek()->toDateString();
        $slot = function (string $w) use (&$weeks) {
            return $weeks[$w] ??= ['week' => $w, 'messages' => 0, 'failed' => 0, 'no_whatsapp' => 0, 'opted_out' => 0, 'revoked' => 0, 'failure_pct' => null];
        };
        for ($d = $since->copy()->startOfWeek(); $d->lte(now()); $d->addWeek()) {
            $slot($d->toDateString());
        }

        $jobs = DB::table('whatsapp_job')->where('user_id', $userId)->where('created_at', '>=', $since)
            ->groupBy(DB::raw('date(created_at)'))
            ->selectRaw('date(created_at) as d, count(*) as n')
            ->selectRaw("sum(case when status = 'erro' then 1 else 0 end) as failed")
            ->selectRaw("sum(case when status = 'erro' and erro_mensagem like '%no WhatsApp%' then 1 else 0 end) as nowa")
            ->selectRaw("sum(case when status = 'erro' and erro_mensagem like '%opted out%' then 1 else 0 end) as optout")
            ->get();
        foreach ($jobs as $j) {
            $w = &$weeks[$week($j->d)];
            $w['messages'] += (int) $j->n;
            $w['failed'] += (int) $j->failed;
            $w['no_whatsapp'] += (int) $j->nowa;
            $w['opted_out'] += (int) $j->optout;
            unset($w);
        }
        $rev = DB::table('consent_logs')->where('user_id', $userId)->where('action', 'revoked')->where('created_at', '>=', $since)
            ->groupBy(DB::raw('date(created_at)'))->selectRaw('date(created_at) as d, count(*) as n')->get();
        foreach ($rev as $r) {
            $weeks[$week($r->d)]['revoked'] += (int) $r->n;
        }

        ksort($weeks);
        foreach ($weeks as &$w) {
            $w['failure_pct'] = $w['messages'] > 0 ? round($w['failed'] / $w['messages'] * 100, 1) : null;
        }
        unset($w);
        $list = array_values($weeks);
        // a long window on a young account would open with a screen of empty weeks: start at the first week with anything in it (keeping the last 4)
        $first = count($list);
        foreach ($list as $i => $w) {
            if ($w['messages'] > 0 || $w['revoked'] > 0) {
                $first = $i;
                break;
            }
        }
        $list = array_slice($list, min($first, max(0, count($list) - 4)));
        $with = array_values(array_filter($list, fn ($w) => $w['failure_pct'] !== null));
        $last = $with ? end($with) : null;
        $prev = count($with) > 1 ? $with[count($with) - 2] : null;
        $trend = null;
        if ($last && $prev) {
            $diff = $last['failure_pct'] - $prev['failure_pct'];
            $trend = $diff > 2 ? 'worsening' : ($diff < -2 ? 'improving' : 'stable');
        }
        $risk = $last === null ? null : ($last['failure_pct'] >= 10 ? 'high' : ($last['failure_pct'] >= 5 ? 'medium' : 'low'));

        return ['days' => $days, 'messages' => array_sum(array_column($list, 'messages')), 'failed' => array_sum(array_column($list, 'failed')),
            'latest_failure_pct' => $last['failure_pct'] ?? null, 'trend' => $trend, 'risk' => $risk, 'weeks' => $list];
    }
}
