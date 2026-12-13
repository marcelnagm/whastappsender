<?php

namespace App\Services\Dashboard;

use App\Models\Activity;
use App\Models\Booking;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Pipeline;
use App\Models\PipelineStage;
use App\Models\StaleDealSetting;
use App\Models\Task;
use App\Models\TeamGoal;
use App\Models\User;
use App\Services\Analytics\BestSendWindow;
use App\Services\Analytics\ColdLeads;
use App\Services\Analytics\SendHealth;
use App\Services\Pipeline\StaleDeals;
use App\Services\Team\TeamContext;
use Illuminate\Support\Facades\DB;

/**
 * The reading layer on top of {@see MissionControl}: a plain-language briefing of what needs doing today, a 0-100 health score with
 * the reasons behind it, key numbers with their trend, how the month is going against the goal, deals going cold, the agenda and a
 * feed of what just happened. Everything is counted from the account's own data; nothing is estimated by AI. Each block is only
 * built when the signed-in person may see it ($can: chat, deals, tasks, contacts, campaigns).
 */
class DashboardInsights
{
    public const STALE_DEFAULT_DAYS = 14;
    public const WINDOW = 14; // key numbers compare the last 14 days with the 14 before

    public function build(User $owner, array $can, array $mc, ?int $only = null): array
    {
        $now = now();
        $chat = (bool) ($can['chat'] ?? false);
        $deals = (bool) ($can['deals'] ?? false);
        $tasks = (bool) ($can['tasks'] ?? false);
        $contacts = (bool) ($can['contacts'] ?? false);
        $campaigns = (bool) ($can['campaigns'] ?? false);

        $cold = $chat ? app(ColdLeads::class)->report($owner->id, 30, 24, 5, $only) : null;
        $stale = $deals ? $this->stale($owner, $now) : null;
        $month = $deals ? $this->month($owner, $now) : null;
        $send = $campaigns ? $this->sending($owner) : null;
        $agenda = $tasks ? $this->agenda($owner, $now) : null;

        $out = [
            'greeting' => $this->greeting($now),
            'kpis' => $this->kpis($owner, $now, $can),
            'month' => $month,
            'cold_leads' => $cold,
            'stale_deals' => $stale,
            'funnel' => $deals ? $this->funnel($owner) : null,
            'my_goal' => $deals ? $this->myGoal($owner, $now) : null,
            'agenda' => $agenda,
            'recent' => $this->recent($owner, $now, $deals, $contacts),
            'sending' => $send,
        ];
        $out['health'] = $this->health($mc, $cold, $stale, $agenda, $send, $chat);
        $out['briefing'] = $this->briefing($mc, $out, $chat, $now);

        return $out;
    }

    /**
     * The signed-in person against their own goal of the month (won value / deals won, set in Team performance) and their place among the
     * people who sold this month. Others' figures are shown only to those who may see reports; everyone else sees their own position.
     */
    private function myGoal(User $owner, $now): ?array
    {
        $team = app(TeamContext::class);
        $me = $team->member() ?? $owner;
        $rows = DB::table('deals')->where('user_id', $owner->id)->where('status', 'won')->where('closed_at', '>=', $now->copy()->startOfMonth())->whereNotNull('assigned_to')
            ->groupBy('assigned_to')->selectRaw('assigned_to as id, count(*) as won, sum(value) as won_value')->get()->sortByDesc(fn ($r) => [(float) $r->won_value, (int) $r->won])->values();
        $mine = $rows->firstWhere('id', $me->id);
        $goals = [];
        foreach (TeamGoal::where('user_id', $owner->id)->where('member_id', $me->id)->whereIn('metric', ['won_value', 'deals_won'])->get() as $g) {
            $v = $g->metric === 'won_value' ? (float) ($mine->won_value ?? 0) : (float) ($mine->won ?? 0);
            $goals[] = ['metric' => $g->metric, 'target' => (float) $g->target, 'value' => round($v, 2), 'pct' => $g->target > 0 ? (int) min(100, round($v / $g->target * 100)) : null, 'reached' => $v >= $g->target];
        }
        if (!$goals && !$mine && !($team->can('reports') && $rows->isNotEmpty())) {
            return null;
        }
        $pos = $mine ? $rows->search(fn ($r) => (int) $r->id === (int) $me->id) + 1 : null;
        $names = $team->can('reports') ? User::whereIn('id', $rows->take(3)->pluck('id'))->pluck('name', 'id') : collect();

        return ['goals' => $goals, 'rank' => $mine ? ['position' => $pos, 'of' => $rows->count(), 'won' => (int) $mine->won, 'won_value' => round((float) $mine->won_value, 2)] : null,
            'leaderboard' => $team->can('reports') ? $rows->take(3)->map(fn ($r) => ['name' => $names[$r->id] ?? '#' . $r->id, 'won' => (int) $r->won, 'won_value' => round((float) $r->won_value, 2)])->all() : []];
    }

    private function greeting($now): string
    {
        $h = (int) $now->format('G');

        return $h < 12 ? 'Good morning' : ($h < 18 ? 'Good afternoon' : 'Good evening');
    }

    /** Daily totals for the last 2 × WINDOW days: [Y-m-d => [count, sum]]. */
    private function daily(string $table, string $dateCol, int $userId, $now, ?string $sumCol = null, array $where = []): array
    {
        $from = $now->copy()->subDays(self::WINDOW * 2 - 1)->startOfDay();
        $q = DB::table($table)->where('user_id', $userId)->where($dateCol, '>=', $from)->where($dateCol, '<=', $now->copy()->endOfDay());
        foreach ($where as $col => $val) {
            $q->where($col, $val);
        }
        $rows = $q->groupBy(DB::raw("date($dateCol)"))->selectRaw("date($dateCol) as d, count(*) as n" . ($sumCol ? ", sum($sumCol) as v" : ''))->get();
        $byDay = [];
        foreach ($rows as $r) {
            $byDay[(string) $r->d] = [(int) $r->n, (float) ($r->v ?? 0)];
        }
        $out = [];
        for ($i = self::WINDOW * 2 - 1; $i >= 0; $i--) {
            $d = $now->copy()->subDays($i)->toDateString();
            $out[$d] = $byDay[$d] ?? [0, 0.0];
        }

        return $out;
    }

    private function kpi(string $key, string $label, string $format, array $series, int $col): array
    {
        $vals = array_map(fn ($x) => $x[$col], array_values($series));
        $before = array_sum(array_slice($vals, 0, self::WINDOW));
        $nowSum = array_sum(array_slice($vals, self::WINDOW));
        $delta = $before > 0 ? round(($nowSum - $before) / $before * 100, 1) : null;

        return ['key' => $key, 'label' => $label, 'format' => $format, 'now' => round($nowSum, 2), 'before' => round($before, 2), 'delta_pct' => $delta,
            'trend' => $delta === null ? ($nowSum > 0 ? 'new' : null) : ($delta > 0 ? 'up' : ($delta < 0 ? 'down' : 'flat')), 'spark' => array_map(fn ($v) => round($v, 2), array_slice($vals, self::WINDOW))];
    }

    private function kpis(User $owner, $now, array $can): array
    {
        $out = [];
        if ($can['deals'] ?? false) {
            $won = $this->daily('deals', 'closed_at', $owner->id, $now, 'value', ['status' => 'won']);
            $out[] = $this->kpi('revenue', 'Revenue won', 'money', $won, 1);
            $out[] = $this->kpi('deals_won', 'Deals won', 'number', $won, 0);
        }
        if ($can['contacts'] ?? false) {
            $out[] = $this->kpi('new_contacts', 'New contacts', 'number', $this->daily('contacts', 'created_at', $owner->id, $now), 0);
        }
        if ($can['chat'] ?? false) {
            $out[] = $this->kpi('messages_in', 'Messages received', 'number', $this->daily('chat_messages', 'created_at', $owner->id, $now, null, ['from_me' => 0]), 0);
        }

        return $out;
    }

    /** How the month is going: won so far, where it is heading at this pace, last month, and the team goal when there is one. */
    private function month(User $owner, $now): array
    {
        $start = $now->copy()->startOfMonth();
        $won = fn ($a, $b) => Deal::where('user_id', $owner->id)->where('status', 'won')->where('closed_at', '>=', $a)->where('closed_at', '<', $b);
        $sum = (float) $won($start, $now->copy()->addSecond())->sum('value');
        $count = $won($start, $now->copy()->addSecond())->count();
        $lastStart = $start->copy()->subMonthNoOverflow();
        $last = (float) $won($lastStart, $start)->sum('value');
        // the same stretch of last month (day 1 to today's day number), so a month in progress is not compared with a finished one
        $lastSoFar = (float) $won($lastStart, $lastStart->copy()->addDays(min($now->day, $lastStart->daysInMonth))->startOfDay())->sum('value');
        $day = (int) $now->format('j');
        $days = (int) $now->daysInMonth;
        $projected = round($sum / $day * $days, 2);
        $goal = null;
        if ($t = TeamGoal::where('user_id', $owner->id)->where('member_id', 0)->where('metric', 'won_value')->value('target')) {
            $left = $days - $day;
            $remaining = max(0.0, (float) $t - $sum);
            $goal = ['target' => (float) $t, 'pct' => round($sum / (float) $t * 100, 1), 'remaining' => round($remaining, 2), 'days_left' => $left,
                'needed_per_day' => round($left > 0 ? $remaining / $left : $remaining, 2), 'reached' => $sum >= (float) $t, 'on_track' => $projected >= (float) $t];
        }

        return ['won_value' => round($sum, 2), 'won_count' => $count, 'projected' => $projected, 'last_month' => round($last, 2), 'last_month_so_far' => round($lastSoFar, 2),
            'vs_last_month_pct' => $lastSoFar > 0 ? round(($sum - $lastSoFar) / $lastSoFar * 100, 1) : null, 'day' => $day, 'days' => $days, 'goal' => $goal];
    }

    private function stale(User $owner, $now): array
    {
        $days = max(1, (int) (StaleDealSetting::where('user_id', $owner->id)->value('days') ?: self::STALE_DEFAULT_DAYS));
        $rows = app(StaleDeals::class)->stale($owner->id, $days, $now);
        $list = $rows->sortByDesc(fn ($r) => (float) $r['deal']->value)->take(5)->map(fn ($r) => ['deal_id' => $r['deal']->id, 'title' => $r['deal']->title, 'value' => (float) $r['deal']->value,
            'idle_days' => $r['idle'], 'stage' => optional($r['deal']->stage)->name, 'contact' => optional($r['deal']->contact)->name])->values()->all();

        return ['days' => $days, 'count' => $rows->count(), 'value' => round((float) $rows->sum(fn ($r) => (float) $r['deal']->value), 2), 'list' => $list];
    }

    private function funnel(User $owner): array
    {
        $pipe = Pipeline::where('user_id', $owner->id)->orderByDesc('is_default')->orderBy('id')->first();
        if (!$pipe) {
            return ['pipeline' => null, 'stages' => [], 'open_count' => 0, 'open_value' => 0.0];
        }
        $agg = Deal::where('user_id', $owner->id)->where('pipeline_id', $pipe->id)->where('status', 'open')->groupBy('stage_id')
            ->selectRaw('stage_id, count(*) as n, sum(value) as v')->get()->keyBy('stage_id');
        $stages = PipelineStage::where('pipeline_id', $pipe->id)->where(fn ($q) => $q->whereNull('kind')->orWhere('kind', 'open'))->orderBy('position')->orderBy('id')->get()
            ->map(fn ($s) => ['stage' => $s->name, 'count' => (int) ($agg[$s->id]->n ?? 0), 'value' => round((float) ($agg[$s->id]->v ?? 0), 2)])->all();

        return ['pipeline' => $pipe->name, 'stages' => $stages, 'open_count' => array_sum(array_column($stages, 'count')), 'open_value' => round(array_sum(array_column($stages, 'value')), 2)];
    }

    /** Today's tasks and bookings by time, and what is already late. */
    private function agenda(User $owner, $now): array
    {
        $open = Task::where('user_id', $owner->id)->whereNull('done_at')->whereNotNull('due_at');
        $items = (clone $open)->where('due_at', '<=', $now->copy()->endOfDay())->where('due_at', '>=', $now->copy()->startOfDay())->get(['title', 'due_at'])
            ->map(fn ($t) => ['type' => 'task', 'time' => $t->due_at->format('H:i'), 'title' => $t->title, 'late' => $t->due_at->lt($now), 'at' => $t->due_at]);
        $books = Booking::where('user_id', $owner->id)->where('status', 'confirmed')->whereBetween('starts_at', [$now->copy()->startOfDay(), $now->copy()->endOfDay()])->get(['name', 'starts_at'])
            ->map(fn ($b) => ['type' => 'booking', 'time' => $b->starts_at->format('H:i'), 'title' => $b->name, 'late' => false, 'at' => $b->starts_at]);
        $list = $items->concat($books)->sortBy('at')->take(8)->map(fn ($i) => array_diff_key($i, ['at' => 1]))->values()->all();

        return ['overdue' => (clone $open)->where('due_at', '<', $now->copy()->startOfDay())->count(), 'today' => $items->count() + $books->count(), 'items' => $list];
    }

    private function sending(User $owner): ?array
    {
        $h = app(SendHealth::class)->report($owner->id);
        $w = app(BestSendWindow::class)->report($owner->id, 90);
        if ($h['latest_failure_pct'] === null && $w['best_hour'] === null) {
            return null;
        }

        return ['failure_pct' => $h['latest_failure_pct'], 'risk' => $h['risk'], 'trend' => $h['trend'], 'best_weekday' => $w['best_weekday'], 'best_hour' => $w['best_hour']];
    }

    /** What happened in the last 7 days, newest first. */
    private function recent(User $owner, $now, bool $deals, bool $contacts): array
    {
        $since = $now->copy()->subDays(7);
        $ev = collect();
        if ($deals) {
            Deal::where('user_id', $owner->id)->whereIn('status', ['won', 'lost'])->where('closed_at', '>=', $since)->orderByDesc('closed_at')->limit(8)->get(['title', 'value', 'status', 'closed_at'])
                ->each(fn ($d) => $ev->push(['type' => 'deal_' . $d->status, 'title' => $d->title, 'value' => (float) $d->value, 'at' => $d->closed_at]));
        }
        if ($contacts) {
            Contact::where('user_id', $owner->id)->where('created_at', '>=', $since)->orderByDesc('created_at')->limit(8)->get(['name', 'created_at'])
                ->each(fn ($c) => $ev->push(['type' => 'contact', 'title' => $c->name, 'value' => null, 'at' => $c->created_at]));
        }
        if ($deals || $contacts) {
            Activity::where('user_id', $owner->id)->where('occurred_at', '>=', $since)->orderByDesc('occurred_at')->limit(8)->get(['type', 'notes', 'occurred_at'])
                ->each(fn ($a) => $ev->push(['type' => 'activity_' . $a->type, 'title' => (string) $a->notes, 'value' => null, 'at' => $a->occurred_at]));
        }

        return $ev->sortByDesc('at')->take(8)->map(fn ($e) => ['type' => $e['type'], 'title' => $e['title'], 'value' => $e['value'], 'at' => $e['at']->toIso8601String(), 'ago' => $e['at']->diffForHumans()])->values()->all();
    }

    /**
     * 0-100, weighted over the parts that apply to this person. Each factor says why it scores what it does and where to fix it.
     *
     * @return array{score:?int,status:?string,factors:array}
     */
    private function health(array $mc, ?array $cold, ?array $stale, ?array $agenda, ?array $send, bool $chat): array
    {
        $f = [];
        $add = function (string $key, string $label, int $weight, float $score, string $detail, string $url) use (&$f) {
            $f[] = ['key' => $key, 'label' => $label, 'weight' => $weight, 'score' => (int) round(max(0, min(100, $score))), 'detail' => $detail, 'url' => $url];
        };
        if ($chat) {
            $waiting = (int) ($mc['counts']['waiting'] ?? 0);
            $late = (int) ($mc['counts']['late'] ?? 0);
            $add('response', 'Answering on time', 30, $waiting > 0 ? 100 - $late / $waiting * 100 : 100, __('Late replies: :late of :waiting', ['late' => $late, 'waiting' => $waiting]), route('chat.index'));
            $add('leads', 'Leads not left waiting', 25, 100 - ($cold['count'] ?? 0) * 10, __('Waiting more than a day: :count', ['count' => $cold['count'] ?? 0]), route('chat.index'));
            $tiles = array_filter($mc['channels'] ?? [], fn ($c) => ($c['instances'] ?? 0) > 0);
            if ($tiles) {
                $total = array_sum(array_column($tiles, 'instances'));
                $down = array_sum(array_map(fn ($c) => count($c['down'] ?? []), $tiles));
                $add('channels', 'Channels online', 15, 100 - $down / max(1, $total) * 100, __('Offline: :down of :total', ['down' => $down, 'total' => $total]), route('instances.index'));
            }
        }
        if ($agenda) {
            $add('tasks', 'Tasks up to date', 15, 100 - $agenda['overdue'] * 10, __('Overdue tasks: :count', ['count' => $agenda['overdue']]), route('tasks.index'));
        }
        if ($stale) {
            $add('deals', 'Deals moving', 15, 100 - $stale['count'] * 10, __('Idle deals: :count', ['count' => $stale['count']]), route('pipeline.index'));
        }
        if ($send && $send['failure_pct'] !== null) {
            $add('sending', 'Healthy sending', 10, 100 - $send['failure_pct'] * 5, __('Failed last week: :pct%', ['pct' => $send['failure_pct']]), route('campaigns.index'));
        }
        $w = array_sum(array_column($f, 'weight'));
        $score = $w > 0 ? (int) round(array_sum(array_map(fn ($x) => $x['score'] * $x['weight'], $f)) / $w) : null;
        usort($f, fn ($a, $b) => [$a['score'], -$a['weight']] <=> [$b['score'], -$b['weight']]);

        return ['score' => $score, 'status' => $score === null ? null : ($score >= 85 ? 'great' : ($score >= 65 ? 'good' : ($score >= 40 ? 'attention' : 'critical'))), 'factors' => $f];
    }

    /** The day in a few lines, most urgent first. */
    private function briefing(array $mc, array $o, bool $chat, $now): array
    {
        $b = [];
        $add = function (string $level, string $icon, string $text, string $url) use (&$b) {
            $b[] = compact('level', 'icon', 'text', 'url');
        };
        $m = fn ($v) => number_format((float) $v, 2);
        if ($chat) {
            if (($n = (int) ($o['cold_leads']['count'] ?? 0)) > 0) {
                $add('warning', 'bi-hourglass-split', __('Leads waiting more than a day: :count', ['count' => $n]), route('chat.index'));
            }
        }
        if ($o['agenda'] && $o['agenda']['overdue'] > 0) {
            $add('warning', 'bi-check2-square', __('Overdue tasks: :count', ['count' => $o['agenda']['overdue']]), route('tasks.index'));
        }
        if ($o['agenda'] && $o['agenda']['today'] > 0) {
            $add('info', 'bi-calendar-day', __('On today\'s agenda: :count', ['count' => $o['agenda']['today']]), route('tasks.index'));
        }
        if ($o['stale_deals'] && $o['stale_deals']['count'] > 0) {
            $add('warning', 'bi-snow', __('Deals idle for :days days or more: :count (:value)', ['days' => $o['stale_deals']['days'], 'count' => $o['stale_deals']['count'], 'value' => $m($o['stale_deals']['value'])]), route('pipeline.index'));
        }
        if ($o['sending'] && in_array($o['sending']['risk'], ['medium', 'high'], true)) {
            $add($o['sending']['risk'] === 'high' ? 'danger' : 'warning', 'bi-heart-pulse', __('Sending failures last week: :pct%', ['pct' => $o['sending']['failure_pct']]), route('campaigns.index'));
        }
        if ($g = $o['month']['goal'] ?? null) {
            if ($g['reached']) {
                $add('success', 'bi-trophy', __('Month goal reached: :pct%', ['pct' => $g['pct']]), route('pipeline.index'));
            } elseif (!$g['on_track']) {
                $add('warning', 'bi-bullseye', __('Month goal: :pct% — needs :needed per day', ['pct' => $g['pct'], 'needed' => $m($g['needed_per_day'])]), route('pipeline.index'));
            } else {
                $add('info', 'bi-bullseye', __('Month goal: :pct%, on track', ['pct' => $g['pct']]), route('pipeline.index'));
            }
        }
        $wonToday = collect($o['recent'])->filter(fn ($e) => $e['type'] === 'deal_won' && \Illuminate\Support\Carbon::parse($e['at'])->isSameDay($now));
        if ($wonToday->isNotEmpty()) {
            $add('success', 'bi-emoji-smile', __('Won today: :count (:value)', ['count' => $wonToday->count(), 'value' => $m($wonToday->sum('value'))]), route('pipeline.index'));
        }
        if ($o['sending'] && $o['sending']['best_hour'] !== null) {
            $day = $o['sending']['best_weekday'] ? ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'][$o['sending']['best_weekday'] - 1] . ' ' : '';
            $add('info', 'bi-alarm', __('Best time to send: :when', ['when' => $day . sprintf('%02d:00', $o['sending']['best_hour'])]), route('campaigns.index'));
        }
        if (!$mc['alerts'] && !array_filter($b, fn ($x) => in_array($x['level'], ['danger', 'warning'], true))) {
            array_unshift($b, ['level' => 'success', 'icon' => 'bi-check-circle', 'text' => __('All clear: nothing needs you right now'), 'url' => route('chat.index')]);
        }
        $order = ['danger' => 0, 'warning' => 1, 'success' => 2, 'info' => 3];
        usort($b, fn ($x, $y) => $order[$x['level']] <=> $order[$y['level']]);

        return $b;
    }
}
