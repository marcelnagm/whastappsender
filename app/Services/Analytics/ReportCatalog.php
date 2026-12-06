<?php

namespace App\Services\Analytics;

use App\Models\User;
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
    ];

    public const SECTIONS = ['pipeline' => 'Pipeline and revenue', 'customers' => 'Customers', 'acquisition' => 'Acquisition', 'service' => 'Service and team', 'voice' => 'Voice of the customer'];

    public static function has(string $key): bool
    {
        return isset(self::CARDS[$key]);
    }

    public function build(string $key, User $user, ?int $days = null): array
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
        };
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
}
