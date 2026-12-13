<?php

namespace App\Services\Analytics;

use App\Models\User;
use Carbon\Carbon;
use App\Services\Copilot\CompetitorWatch;
use App\Services\Copilot\ObjectionWatch;
use App\Services\Copilot\RevenueForecast;
use App\Services\Copilot\SentimentTrend;

/**
 * The reports page: every card has a key, a section and a loader that returns one normalised payload
 * {headline, chart:{type,labels,datasets[{label,data}]}|null, columns, rows, note} so the page can draw any of them the same way.
 */
class ReportCatalog
{
    /** key => [section, title, icon]. The order is the order on the page. */
    public const CARDS = [
        'forecast' => ['pipeline', 'Revenue forecast', 'bi-graph-up-arrow'],
        'velocity' => ['pipeline', 'Pipeline velocity', 'bi-speedometer2'],
        'funnel' => ['pipeline', 'Stage funnel', 'bi-funnel'],
        'proposals' => ['pipeline', 'Proposals awaiting an answer', 'bi-file-earmark-text'],
        'ltv' => ['customers', 'Customer lifetime value', 'bi-gem'],
        'cohorts' => ['customers', 'Retention by cohort', 'bi-grid-3x3-gap'],
        'concentration' => ['customers', 'Revenue concentration', 'bi-pie-chart'],
        'sources' => ['acquisition', 'Lead sources', 'bi-signpost-split'],
        'peak' => ['service', 'Peak hours', 'bi-clock-history'],
        'response' => ['service', 'Response time by person', 'bi-stopwatch'],
        'workload' => ['service', 'Team workload', 'bi-people'],
        'objections' => ['voice', 'Objections', 'bi-chat-left-dots'],
        'competitors' => ['voice', 'Competitors mentioned', 'bi-flag'],
        'sentiment' => ['voice', 'Customer sentiment', 'bi-emoji-smile'],
        'campaigns' => ['campaigns', 'Campaign performance', 'bi-megaphone'],
        'health' => ['campaigns', 'Sending health', 'bi-heart-pulse'],
        'window' => ['campaigns', 'Best time to send', 'bi-alarm'],
        'base' => ['customers', 'Contact base health', 'bi-person-lines-fill'],
        'cold' => ['service', 'Leads waiting for an answer', 'bi-hourglass-split'],
        'lost' => ['pipeline', 'Why deals are lost', 'bi-x-octagon'],
        'cycle' => ['pipeline', 'Sales cycle', 'bi-calendar-range'],
        'revenue' => ['billing', 'Platform revenue', 'bi-cash-coin'],
        'sellers' => ['pipeline', 'Salesperson ranking', 'bi-trophy'],
        'ai' => ['service', 'AI resolution', 'bi-robot'],
        'messages' => ['campaigns', 'Messages that get answers', 'bi-chat-heart'],
        'products' => ['pipeline', 'Top products', 'bi-box-seam'],
        'bottlenecks' => ['pipeline', 'Where deals get stuck', 'bi-hourglass-bottom'],
        'source_roi' => ['acquisition', 'Return by lead source', 'bi-cash-stack'],
        'topics' => ['voice', 'What customers talk about', 'bi-tags'],
        'stage_forecast' => ['pipeline', 'Forecast by stage', 'bi-bar-chart-steps'],
        'repurchase' => ['customers', 'Repurchase and win-back', 'bi-arrow-repeat'],
        'quality' => ['service', 'Service quality', 'bi-award'],
    ];

    public const SECTIONS = ['pipeline' => 'Pipeline and revenue', 'customers' => 'Customers', 'acquisition' => 'Acquisition', 'service' => 'Service and team', 'voice' => 'Voice of the customer', 'campaigns' => 'Campaigns and sending', 'billing' => 'Billing (administrators)'];

    /** cards only administrators can see (they describe the whole platform, not one account) */
    public const ADMIN_ONLY = ['revenue'];

    /** cards that can be put side by side with an earlier period (their data has a date of its own to cut on) */
    public const COMPARABLE = ['campaigns', 'messages', 'products', 'lost', 'sellers', 'ai', 'topics', 'quality'];

    /** what a window can be compared with: the window right before it, or the same dates one year earlier */
    public const COMPARE_WITH = ['previous', 'year'];

    public static function comparable(string $key): bool
    {
        return in_array($key, self::COMPARABLE, true);
    }

    /**
     * A card for two windows of the same length: the current one and an earlier one. Besides both payloads it gives the change of the big number
     * and, for every table row that exists in both, the change of each numeric column.
     */
    public function compare(string $key, User $user, ?int $days = null, string $with = 'previous'): array
    {
        abort_unless(self::comparable($key) && in_array($with, self::COMPARE_WITH, true), 422);
        $d = Period::days($days, 30);
        $cur = $this->build($key, $user, $d);
        $until = $with === 'year' ? now()->subYear() : Period::since($d, 30)->subSecond(); // the second before the current window: no event counts in both
        $prev = $this->build($key, $user, $d, $until);
        $num = fn ($v) => is_numeric(str_replace(',', '', preg_replace('/[^\d.,\-]/', '', (string) $v))) && preg_match('/\d/', (string) $v) ? (float) str_replace(',', '', preg_replace('/[^\d.,\-]/', '', (string) $v)) : null;
        $chg = fn (?float $a, ?float $b) => $a !== null && $b !== null && $b != 0.0 ? round(($a - $b) / abs($b) * 100, 1) : null;
        $trend = fn (?float $c) => $c === null ? null : ($c > 0 ? 'up' : ($c < 0 ? 'down' : 'flat'));
        $hc = $num($cur['headline']);
        $hp = $num($prev['headline']);
        $deltas = [];
        $before = [];
        foreach ($prev['rows'] as $r) {
            $before[(string) ($r[0] ?? '')] = $r;
        }
        foreach ($cur['rows'] as $r) {
            $p = $before[(string) ($r[0] ?? '')] ?? null;
            foreach ($cur['columns'] as $i => $col) {
                if ($i === 0 || $p === null) {
                    continue;
                }
                $a = $num($r[$i] ?? null);
                $b = $num($p[$i] ?? null);
                if ($a !== null && $b !== null) {
                    $deltas[] = ['row' => $r[0], 'column' => $col, 'current' => $a, 'previous' => $b, 'change_pct' => $chg($a, $b)];
                }
            }
        }
        $to = $until;

        return ['report' => $key, 'days' => $d, 'with' => $with, 'current' => $cur, 'previous' => $prev,
            'previous_window' => ['from' => $to->copy()->subDays($d)->startOfDay()->toDateString(), 'to' => $to->toDateString()],
            'headline' => ['current' => $cur['headline'], 'previous' => $prev['headline'], 'change_pct' => $chg($hc, $hp), 'trend' => $trend($chg($hc, $hp))], 'deltas' => $deltas];
    }

    public static function has(string $key): bool
    {
        return isset(self::CARDS[$key]);
    }

    /** the cards a person may see */
    public static function visibleTo(User $user): array
    {
        return $user->isAdmin() ? self::CARDS : array_diff_key(self::CARDS, array_flip(self::ADMIN_ONLY));
    }

    public function build(string $key, User $user, ?int $days = null, ?Carbon $until = null): array
    {
        $id = (int) $user->id;
        $d = Period::days($days, 90);

        return match ($key) {
            'forecast' => $this->forecast($user),
            'velocity' => $this->velocity($id, $days),
            'funnel' => $this->funnel($id, $days),
            'proposals' => $this->proposals($id),
            'ltv' => $this->ltv($id),
            'cohorts' => $this->cohorts($id),
            'concentration' => $this->concentration($id),
            'sources' => $this->sources($id, $days),
            'peak' => $this->peak($id, $days),
            'response' => $this->response($id, $days),
            'workload' => $this->workload($id),
            'objections' => $this->objections($id, $d),
            'competitors' => $this->competitors($id, $d),
            'sentiment' => $this->sentiment($id, $d),
            'ai' => $this->ai($id, $days, $until),
            'sellers' => $this->sellers($id, $days, $until),
            'revenue' => $user->isAdmin() ? $this->revenue() : abort(403),
            'cycle' => $this->cycle($id, $days),
            'lost' => $this->lost($id, $days, $until),
            'cold' => $this->cold($id, $days),
            'base' => $this->base($id, $days),
            'window' => $this->window($id, $days),
            'health' => $this->health($id, $days),
            'campaigns' => $this->campaigns($id, $days, $until),
            'messages' => $this->messages($id, $days, $until),
            'products' => $this->products($id, $days, $until),
            'bottlenecks' => $this->bottlenecks($id, $days),
            'source_roi' => $this->sourceRoi($id, $days),
            'topics' => $this->topics($id, $days, $until),
            'stage_forecast' => $this->stageForecast($id, $days),
            'repurchase' => $this->repurchase($id, $days),
            'quality' => $this->quality($id, $days, $until),
        };
    }

    private function messages(int $id, ?int $days, ?Carbon $until = null): array
    {
        $r = app(MessageEffectiveness::class)->report($id, $days, 10, $until);
        $all = array_merge($r['campaign_messages'], $r['quick_replies']);
        usort($all, fn ($a, $b) => [$b['answer_pct'] ?? -1, $b['sent']] <=> [$a['answer_pct'] ?? -1, $a['sent']]);
        $all = array_slice($all, 0, 10);
        $kind = fn ($k) => $k === 'quick_reply' ? 'quick reply' : 'campaign';

        return $this->out($r['best'] ? $r['best']['answer_pct'] . '%' : '—', $this->chart('bar', array_column($all, 'name'), [['label' => '% answered', 'data' => array_map(fn ($m) => (float) ($m['answer_pct'] ?? 0), $all)]]),
            ['message', 'type', 'sent', 'answered', 'answered_pct'], array_map(fn ($m) => [$m['name'], $kind($m['kind']), $m['sent'], $m['answered'], $m['answer_pct'] === null ? '—' : $m['answer_pct'] . '%'], $all), $r['best']['name'] ?? null);
    }

    private function products(int $id, ?int $days, ?Carbon $until = null): array
    {
        $r = app(TopProducts::class)->report($id, $days, 10, $until);

        return $this->out(number_format($r['revenue'], 2), $this->chart('bar', array_column($r['list'], 'name'), [['label' => 'revenue', 'data' => array_column($r['list'], 'revenue')]]),
            ['product', 'deals', 'quantity', 'revenue', 'share_pct', 'avg_ticket', 'trend'], array_map(fn ($p) => [$p['name'], $p['deals'], $p['quantity'], $p['revenue'], $p['share_pct'], $p['avg_ticket'], $p['trend']], $r['list']), $r['top']);
    }

    private function bottlenecks(int $id, ?int $days): array
    {
        $r = app(StageBottlenecks::class)->report($id, $days);

        return $this->out($r['bottleneck'] ?? '—', $this->chart('bar', array_column($r['stages'], 'stage'), [['label' => 'value past normal time', 'data' => array_column($r['stages'], 'stuck_value')]]),
            ['stage', 'typical_days', 'open_deals', 'stuck_deals', 'stuck_value', 'oldest_days'], array_map(fn ($s) => [$s['stage'], $s['typical_days'] ?? '—', $s['open_deals'], $s['stuck_deals'], $s['stuck_value'], $s['oldest_days'] ?? '—'], $r['stages']),
            $r['stuck_deals'] . ' stuck · ' . number_format($r['stuck_value'], 2));
    }

    private function sourceRoi(int $id, ?int $days): array
    {
        $r = app(SourceRoi::class)->report($id, $days);

        return $this->out($r['roi_pct'] === null ? '—' : $r['roi_pct'] . '%', $this->chart('bar', array_column($r['sources'], 'source'), [['label' => 'won', 'data' => array_column($r['sources'], 'won_value')], ['label' => 'cost', 'data' => array_map(fn ($s) => (float) ($s['cost'] ?? 0), $r['sources'])]]),
            ['source', 'deals', 'won', 'won_value', 'cost', 'cost_per_won', 'roi_pct'], array_map(fn ($s) => [$s['source'], $s['deals'], $s['won'], $s['won_value'], $s['cost'] ?? '—', $s['cost_per_won'] ?? '—', $s['roi_pct'] === null ? '—' : $s['roi_pct'] . '%'], $r['sources']),
            $r['without_cost'] ? $r['without_cost'] . ' source(s) without cost' : null);
    }

    private function topics(int $id, ?int $days, ?Carbon $until = null): array
    {
        $r = app(ConversationTopics::class)->report($id, $days, 10, $until);

        return $this->out($r['top'] ?? '—', $this->chart('bar', array_column($r['topics'], 'topic'), [['label' => 'conversations', 'data' => array_column($r['topics'], 'chats')]]),
            ['topic', 'chats', 'share_pct', 'trend'], array_map(fn ($t) => [$t['topic'], $t['chats'], $t['share_pct'], $t['trend']], $r['topics']), $r['rising'] ? implode(', ', $r['rising']) : null);
    }

    private function stageForecast(int $id, ?int $days): array
    {
        $r = app(StageForecast::class)->report($id, $days);

        return $this->out(number_format($r['expected'], 2), $this->chart('bar', array_column($r['stages'], 'stage'), [['label' => 'open value', 'data' => array_column($r['stages'], 'open_value')], ['label' => 'expected', 'data' => array_map(fn ($s) => (float) ($s['expected'] ?? 0), $r['stages'])]]),
            ['stage', 'open_deals', 'open_value', 'win_prob_pct', 'expected', 'basis'], array_map(fn ($s) => [$s['stage'], $s['open_deals'], $s['open_value'], $s['win_prob_pct'] === null ? '—' : $s['win_prob_pct'] . '%', $s['expected'] ?? '—', $s['basis']], $r['stages']),
            $r['expected_pct'] === null ? null : $r['expected_pct'] . '% of the open value');
    }

    private function repurchase(int $id, ?int $days): array
    {
        $r = app(Repurchase::class)->report($id, $days, 10);

        return $this->out($r['repeat_rate_pct'] === null ? '—' : $r['repeat_rate_pct'] . '%', null,
            ['customer', 'purchases', 'total_value', 'days_since_last', 'usual_days', 'late_days'], array_map(fn ($c) => [$c['name'], $c['purchases'], $c['total_value'], $c['days_since_last'], $c['usual_days'], $c['late_days']], $r['due']),
            $r['due_count'] . ' due · ' . number_format($r['due_value'], 2));
    }

    private function quality(int $id, ?int $days, ?Carbon $until = null): array
    {
        $r = app(ServiceQuality::class)->report($id, $days, $until);
        $hours = array_values(array_filter($r['by_hour'], fn ($h) => $h['chats'] > 0));

        return $this->out($r['median_minutes'] === null ? '—' : $r['median_minutes'] . ' min', $this->chart('bar', array_map(fn ($h) => sprintf('%02d:00', $h['hour']), $hours), [['label' => 'median minutes', 'data' => array_map(fn ($h) => (float) ($h['median_minutes'] ?? 0), $hours)]]),
            ['hour', 'chats', 'median_minutes'], array_map(fn ($h) => [sprintf('%02d:00', $h['hour']), $h['chats'], $h['median_minutes'] ?? '—'], $hours),
            $r['answered_pct'] === null ? null : $r['answered_pct'] . '% answered · slowest 10%: ' . ($r['p90_minutes'] ?? '—') . ' min');
    }

    private function out(string $headline, ?array $chart, array $columns, array $rows, ?string $note = null): array
    {
        return ['headline' => $headline, 'chart' => $chart, 'columns' => $columns, 'rows' => $rows, 'note' => $note];
    }

    private function chart(string $type, array $labels, array $datasets): array
    {
        return ['type' => $type, 'labels' => array_values($labels), 'datasets' => $datasets];
    }

    private function forecast(User $u): array
    {
        $f = app(RevenueForecast::class)->forecast($u);
        $t = $f['team'];

        return $this->out(number_format((float) $t['projected'], 2), $this->chart('bar', ['won', 'weighted pipeline', 'projected', 'target'], [['label' => $f['month'], 'data' => [(float) $t['won'], (float) $t['pipeline_weighted'], (float) $t['projected'], (float) ($t['target'] ?? 0)]]]),
            ['member', 'won', 'projected', 'target', 'status'], collect($f['people'])->map(fn ($p) => [$p['name'] ?? '#' . ($p['member_id'] ?? ''), $p['won'], $p['projected'], $p['target'], $p['status'] ?? ''])->all());
    }

    private function velocity(int $id, ?int $days): array
    {
        $r = app(PipelineVelocity::class)->report($id, $days);

        return $this->out($r['won_cycle_days'] === null ? '—' : $r['won_cycle_days'] . ' d', $this->chart('bar', array_column($r['stages'], 'name'), [['label' => 'avg days', 'data' => array_column($r['stages'], 'avg_days')]]),
            ['stage', 'deals', 'avg_days'], array_map(fn ($s) => [$s['name'], $s['deals'], $s['avg_days']], $r['stages']));
    }

    private function funnel(int $id, ?int $days): array
    {
        $r = app(StageFunnel::class)->report($id, null, $days);

        return $this->out($r['win_rate_pct'] === null ? '—' : $r['win_rate_pct'] . '%', $this->chart('bar', array_column($r['stages'], 'name'), [['label' => 'reached', 'data' => array_column($r['stages'], 'reached')]]),
            ['stage', 'reached', 'from_previous_pct'], array_map(fn ($s) => [$s['name'], $s['reached'], $s['from_previous_pct']], $r['stages']));
    }

    private function proposals(int $id): array
    {
        $r = app(ProposalFollowups::class)->list($id);

        return $this->out((string) $r['count'], null, ['number', 'title', 'deal', 'total', 'days_waiting', 'state'], array_map(fn ($p) => [$p['number'], $p['title'], $p['deal'], $p['total'], $p['days_waiting'], $p['state']], $r['proposals']),
            number_format($r['value_at_stake'], 2));
    }

    private function ltv(int $id): array
    {
        $r = app(CustomerLtv::class)->report($id, 10);

        return $this->out(number_format($r['avg_ltv'], 2), $this->chart('bar', array_map(fn ($t) => $t['name'] ?? '#' . $t['contact_id'], $r['top']), [['label' => 'total', 'data' => array_column($r['top'], 'total')]]),
            ['customer', 'total', 'deals', 'avg_ticket', 'last_purchase'], array_map(fn ($t) => [$t['name'] ?? '#' . $t['contact_id'], $t['total'], $t['deals'], $t['avg_ticket'], $t['last_purchase']], $r['top']),
            $r['repeat_rate_pct'] === null ? null : $r['repeat_rate_pct'] . '%');
    }

    private function cohorts(int $id): array
    {
        $r = app(CohortRetention::class)->report($id, 6);
        $max = max(1, ...array_map(fn ($c) => count($c['retention_pct']), $r['cohorts']));
        $sets = array_map(fn ($c) => ['label' => $c['cohort'], 'data' => $c['retention_pct']], $r['cohorts']);
        $latest = collect($r['cohorts'])->filter(fn ($c) => $c['customers'] > 0 && count($c['retention_pct']) > 1)->last();

        return $this->out($latest ? ($latest['retention_pct'][1] ?? 0) . '%' : '—', $this->chart('line', range(0, $max - 1), $sets), ['cohort', 'customers', 'retention_pct'], array_map(fn ($c) => [$c['cohort'], $c['customers'], implode(' / ', array_map(fn ($v) => $v === null ? '—' : $v . '%', $c['retention_pct']))], $r['cohorts']));
    }

    private function concentration(int $id): array
    {
        $r = app(RevenueConcentration::class)->report($id);
        $a = (float) ($r['top1_pct'] ?? 0);
        $b = max(0, (float) ($r['top5_pct'] ?? 0) - $a);
        $c = max(0, (float) ($r['top10_pct'] ?? 0) - $a - $b);

        return $this->out($r['top1_pct'] === null ? '—' : $r['top1_pct'] . '%', $r['top1_pct'] === null ? null : $this->chart('doughnut', ['top 1', 'top 2-5', 'top 6-10', 'others'], [['label' => '%', 'data' => [$a, round($b, 1), round($c, 1), round(max(0, 100 - $a - $b - $c), 1)]]]),
            ['customers', 'revenue', 'top1_pct', 'top5_pct', 'top10_pct', 'customers_for_80pct', 'risk'], [[$r['customers'], $r['revenue'], $r['top1_pct'], $r['top5_pct'], $r['top10_pct'], $r['customers_for_80pct'], $r['risk']]]);
    }

    private function sources(int $id, ?int $days): array
    {
        $r = app(LeadSources::class)->report($id, $days);

        return $this->out((string) ($r['best_source'] ?? '—'), $this->chart('bar', array_column($r['sources'], 'source'), [['label' => 'won value', 'data' => array_column($r['sources'], 'won_value')]]),
            ['source', 'deals', 'won', 'lost', 'win_rate_pct', 'won_value'], array_map(fn ($s) => [$s['source'], $s['deals'], $s['won'], $s['lost'], $s['win_rate_pct'], $s['won_value']], $r['sources']));
    }

    private function peak(int $id, ?int $days): array
    {
        $r = app(PeakHours::class)->report($id, $days);

        return $this->out($r['busiest_hour'] === null ? '—' : sprintf('%02d:00', $r['busiest_hour']), $this->chart('bar', array_map(fn ($h) => sprintf('%02d', $h), range(0, 23)), [['label' => 'messages', 'data' => $r['by_hour']]]),
            ['weekday', 'hour', 'messages'], array_map(fn ($s) => [$s['weekday'], sprintf('%02d:00', $s['hour']), $s['messages']], $r['top_slots']));
    }

    private function response(int $id, ?int $days): array
    {
        $r = app(ResponseLeaderboard::class)->report($id, $days);

        return $this->out($r['members'] ? $r['members'][0]['avg_minutes'] . ' min' : '—', $this->chart('bar', array_map(fn ($m) => $m['name'] ?? '—', $r['members']), [['label' => 'avg minutes', 'data' => array_column($r['members'], 'avg_minutes')]]),
            ['member', 'replies', 'avg_minutes', 'median_minutes'], array_map(fn ($m) => [$m['name'] ?? '—', $m['replies'], $m['avg_minutes'], $m['median_minutes']], $r['members']), (string) $r['unanswered_turns']);
    }

    private function workload(int $id): array
    {
        $r = app(AgentWorkload::class)->report($id);
        $names = array_merge(array_column($r['members'], 'name'), ['—']);
        $all = array_merge($r['members'], [$r['unassigned']]);

        return $this->out((string) array_sum(array_column($all, 'open_chats')), $this->chart('bar', $names, [['label' => 'open chats', 'data' => array_column($all, 'open_chats')], ['label' => 'open deals', 'data' => array_column($all, 'open_deals')]]),
            ['member', 'open_chats', 'unread', 'open_deals', 'open_value'], array_map(fn ($m) => [$m['name'] ?? '—', $m['open_chats'], $m['unread'], $m['open_deals'], $m['open_value']], $all));
    }

    private function objections(int $id, int $d): array
    {
        $r = app(ObjectionWatch::class)->report($id, $d);

        return $this->out((string) $r['total'], $this->chart('bar', array_column($r['objections'], 'label'), [['label' => 'mentions', 'data' => array_column($r['objections'], 'count')]]),
            ['objection', 'count', 'customers', 'deals_won', 'deals_lost'], array_map(fn ($o) => [$o['label'], $o['count'], $o['customers'], $o['deals_won'], $o['deals_lost']], $r['objections']));
    }

    private function competitors(int $id, int $d): array
    {
        $r = app(CompetitorWatch::class)->report($id, $d);

        return $this->out((string) $r['total_mentions'], $this->chart('bar', array_column($r['competitors'], 'competitor'), [['label' => 'mentions', 'data' => array_column($r['competitors'], 'mentions')]]),
            ['competitor', 'mentions', 'conversations', 'customers'], array_map(fn ($o) => [$o['competitor'], $o['mentions'], $o['conversations'], $o['customers']], $r['competitors']));
    }

    private function sentiment(int $id, int $d): array
    {
        $r = app(SentimentTrend::class)->report($id, $d);
        $n = count($r['negative']);

        return $this->out($r['average'] === null ? '—' : (string) $r['average'], $this->chart('bar', ['negative', 'worsening', 'improving'], [['label' => 'conversations', 'data' => [$n, count($r['worsening']), count($r['improving'])]]]),
            ['group', 'conversations'], [['negative', $n], ['worsening', count($r['worsening'])], ['improving', count($r['improving'])]], (string) $r['read']);
    }

    private function campaigns(int $id, ?int $days, ?Carbon $until = null): array
    {
        $r = app(CampaignPerformance::class)->report($id, $days, 10, $until);
        $p = fn ($v) => $v === null ? '—' : $v . '%';

        return $this->out($p($r['answer_pct']), $this->chart('bar', array_column($r['list'], 'name'), [['label' => '% answered', 'data' => array_map(fn ($c) => (float) ($c['answer_pct'] ?? 0), $r['list'])]]),
            ['campaign', 'messages', 'delivered', 'read', 'answered', 'failed', 'answered_pct'], array_map(fn ($c) => [$c['name'], $c['messages'], $c['delivered'], $c['read'], $c['answered'], $c['failed'], $p($c['answer_pct'])], $r['list']),
            $r['best'] ? $r['best'] : null);
    }

    private function health(int $id, ?int $days): array
    {
        $r = app(SendHealth::class)->report($id, $days);

        return $this->out($r['latest_failure_pct'] === null ? '—' : $r['latest_failure_pct'] . '%', $this->chart('line', array_column($r['weeks'], 'week'), [['label' => '% failed', 'data' => array_map(fn ($w) => (float) ($w['failure_pct'] ?? 0), $r['weeks'])]]),
            ['week', 'messages', 'failed', 'no_whatsapp', 'opted_out', 'revoked', 'failure_pct'], array_map(fn ($w) => [$w['week'], $w['messages'], $w['failed'], $w['no_whatsapp'], $w['opted_out'], $w['revoked'], $w['failure_pct'] === null ? null : $w['failure_pct'] . '%'], $r['weeks']),
            $r['risk'] === null ? null : $r['risk'] . ($r['trend'] ? ' · ' . $r['trend'] : ''));
    }

    private function window(int $id, ?int $days): array
    {
        $r = app(BestSendWindow::class)->report($id, $days);
        $day = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];
        $hour = $r['best_hour'] === null ? null : sprintf('%02d:00', $r['best_hour']);
        $headline = $hour === null ? '—' : (($r['best_weekday'] ? $day[$r['best_weekday']] . ' ' : '') . $hour);
        $slots = array_values(array_filter($r['by_hour'], fn ($h) => $h['sent'] > 0));

        return $this->out($headline, $this->chart('bar', array_map(fn ($h) => sprintf('%02d:00', $h['hour']), $slots), [['label' => '% answered', 'data' => array_map(fn ($h) => (float) $h['answer_pct'], $slots)]]),
            ['hour', 'sent', 'answered', 'answered_pct'], array_map(fn ($h) => [sprintf('%02d:00', $h['hour']), $h['sent'], $h['answered'], $h['answer_pct'] . '%'], $slots),
            $hour === null ? null : '≥ ' . $r['min_sample']);
    }

    private function base(int $id, ?int $days): array
    {
        $r = app(ContactBaseHealth::class)->report($id, 6);
        $net = $r['net_this_month'];

        return $this->out(($net > 0 ? '+' : '') . $net, $this->chart('bar', array_column($r['months'], 'month'), [['label' => 'new', 'data' => array_column($r['months'], 'new')], ['label' => 'opted out', 'data' => array_column($r['months'], 'opted_out')]]),
            ['month', 'new', 'opted_out', 'net'], array_map(fn ($m) => [$m['month'], $m['new'], $m['opted_out'], $m['net']], $r['months']),
            $r['total'] . ' · ' . ($r['active_pct'] === null ? '—' : $r['active_pct'] . '%') . ' · ' . $r['dormant'] . ' · ' . $r['opted_out']);
    }

    private function cold(int $id, ?int $days): array
    {
        $r = app(ColdLeads::class)->report($id, $days, 24, 25);

        return $this->out((string) $r['count'], null, ['customer', 'phone', 'hours_waiting', 'assigned_to', 'last_message'],
            array_map(fn ($l) => [$l['name'], $l['phone'], $l['hours_waiting'], $l['assigned_to'], $l['last_message']], $r['leads']),
            $r['longest_wait_hours'] === null ? null : (string) $r['longest_wait_hours']);
    }

    private function lost(int $id, ?int $days, ?Carbon $until = null): array
    {
        $r = app(LostReasons::class)->report($id, $days, $until);
        $name = fn ($x) => $x['reason'] ?? '—';

        return $this->out($r['top_reason'] ?? '—', $this->chart('bar', array_map($name, $r['reasons']), [['label' => 'deals', 'data' => array_column($r['reasons'], 'deals')]]),
            ['reason', 'deals', 'value', 'share_pct'], array_map(fn ($x) => [$name($x), $x['deals'], $x['value'], $x['share_pct'] . '%'], $r['reasons']),
            number_format($r['value_lost'], 2));
    }

    private function cycle(int $id, ?int $days): array
    {
        $r = app(SalesCycle::class)->report($id, $days);

        return $this->out($r['median_days'] === null ? '—' : $r['median_days'] . ' d', $this->chart('line', array_column($r['months'], 'month'), [['label' => 'median days', 'data' => array_map(fn ($m) => (float) $m['median_days'], $r['months'])]]),
            ['month', 'won', 'median_days', 'avg_days'], array_map(fn ($m) => [$m['month'], $m['won'], $m['median_days'], $m['avg_days']], $r['months']),
            $r['change_pct'] === null ? null : ($r['change_pct'] > 0 ? '+' : '') . $r['change_pct'] . '% · ' . $r['trend']);
    }

    private function sellers(int $id, ?int $days, ?Carbon $until = null): array
    {
        $r = app(SellerRanking::class)->report($id, $days, $until);
        $name = fn ($m) => $m['name'] ?? '—';

        return $this->out($r['top'] ?? '—', $this->chart('bar', array_map($name, $r['members']), [['label' => 'value won', 'data' => array_column($r['members'], 'value_won')]]),
            ['person', 'won', 'lost', 'value_won', 'conversion_pct', 'avg_ticket'], array_map(fn ($m) => [$name($m), $m['won'], $m['lost'], $m['value_won'], $m['conversion_pct'] . '%', $m['avg_ticket']], $r['members']),
            number_format($r['value_won'], 2));
    }

    private function ai(int $id, ?int $days, ?Carbon $until = null): array
    {
        $r = app(AiResolution::class)->report($id, $days, $until);
        $f = $r['followups'];

        return $this->out($r['resolved_pct'] === null ? '—' : $r['resolved_pct'] . '%', $this->chart('doughnut', ['handled by AI', 'handed to a person'], [['label' => 'conversations', 'data' => [$r['handled_by_ai'], $r['handed_to_human']]]]),
            ['measure', 'value'], [['conversations', $r['conversations']], ['ai_replies', $r['ai_replies']], ['ai_failures', $r['ai_failures']], ['followups_sent', $f['sent']], ['followups_rejected', $f['rejected']], ['followups_blocked', $f['blocked']], ['followups_pending', $f['pending']]],
            $f['approval_pct'] === null ? null : $f['approval_pct'] . '%');
    }

    private function revenue(): array
    {
        $r = app(PlatformRevenue::class)->report();

        return $this->out(number_format($r['mrr'], 2) . ' ' . $r['currency'], $this->chart('bar', array_column($r['months'], 'month'), [['label' => 'revenue', 'data' => array_column($r['months'], 'revenue')]]),
            ['month', 'revenue', 'invoices', 'new_subscriptions', 'canceled'], array_map(fn ($m) => [$m['month'], $m['revenue'], $m['invoices'], $m['new_subscriptions'], $m['canceled']], $r['months']),
            $r['change_pct'] === null ? null : ($r['change_pct'] > 0 ? '+' : '') . $r['change_pct'] . '% · ' . $r['trend']);
    }
}
