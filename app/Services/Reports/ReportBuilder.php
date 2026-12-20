<?php

namespace App\Services\Reports;

use App\Models\PipelineStage;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Custom reports: an object (deals, contacts, tickets, orders, charges, tasks), filters, a grouping and a metric.
 * Everything comes from a whitelist (tables, columns, operators), values are bound parameters, and the aggregation runs in
 * PHP over at most MAX_ROWS rows of one account, so no SQL or column name from the request ever reaches the database.
 */
class ReportBuilder
{
    public const MAX_ROWS = 50000;
    public const OPS = ['eq' => '=', 'ne' => '!=', 'gt' => '>', 'gte' => '>=', 'lt' => '<', 'lte' => '<=', 'null' => 'is null', 'notnull' => 'is not null'];
    public const BUCKETS = ['day' => 'Y-m-d', 'week' => 'o-\WW', 'month' => 'Y-m', 'year' => 'Y'];

    /** entity => [table, date columns, dimension columns, numeric columns] */
    public const ENTITIES = [
        'deals' => ['table' => 'deals', 'dates' => ['created_at', 'closed_at', 'expected_close_date'], 'dims' => ['status', 'source', 'lost_reason', 'assigned_to', 'stage_id', 'pipeline_id', 'contact_id'], 'nums' => ['value']],
        'contacts' => ['table' => 'contacts', 'dates' => ['created_at'], 'dims' => ['status', 'lifecycle_stage', 'consent_status', 'company_id'], 'nums' => ['score']],
        'tickets' => ['table' => 'tickets', 'dates' => ['created_at', 'solved_at', 'due_at'], 'dims' => ['status', 'priority', 'category', 'assigned_to'], 'nums' => []],
        'orders' => ['table' => 'orders', 'dates' => ['created_at', 'paid_at'], 'dims' => ['status'], 'nums' => ['total']],
        'charges' => ['table' => 'charges', 'dates' => ['created_at', 'paid_at', 'due_date'], 'dims' => ['status', 'method'], 'nums' => ['amount']],
        'tasks' => ['table' => 'tasks', 'dates' => ['created_at', 'due_at', 'done_at'], 'dims' => ['assigned_to', 'contact_id', 'deal_id'], 'nums' => []],
    ];

    /** What the editor may offer. */
    public static function meta(): array
    {
        return ['entities' => collect(self::ENTITIES)->map(fn ($e) => ['dates' => $e['dates'], 'dims' => $e['dims'], 'nums' => $e['nums']])->all(),
            'ops' => array_keys(self::OPS), 'buckets' => array_keys(self::BUCKETS), 'metrics' => ['count', 'sum', 'avg']];
    }

    /** @return array clean definition @throws \InvalidArgumentException */
    public static function normalize(array $d): array
    {
        $e = $d['entity'] ?? null;
        if (!isset(self::ENTITIES[$e])) {
            throw new \InvalidArgumentException(__('Choose what to report on.'));
        }
        $spec = self::ENTITIES[$e];
        $cols = array_merge($spec['dates'], $spec['dims'], $spec['nums']);

        $metric = $d['metric'] ?? 'count';
        $field = $d['field'] ?? null;
        if (!in_array($metric, ['count', 'sum', 'avg'], true)) {
            throw new \InvalidArgumentException(__('Unknown metric.'));
        }
        if ($metric !== 'count' && !in_array($field, $spec['nums'], true)) {
            throw new \InvalidArgumentException(__('Choose a numeric field for the sum or average.'));
        }

        $group = $d['group_by'] ?? null;
        $bucket = $d['bucket'] ?? 'month';
        if ($group !== null && $group !== '') {
            if (!in_array($group, array_merge($spec['dims'], $spec['dates']), true)) {
                throw new \InvalidArgumentException(__('You cannot group by that field.'));
            }
            if (in_array($group, $spec['dates'], true) && !isset(self::BUCKETS[$bucket])) {
                throw new \InvalidArgumentException(__('Unknown period.'));
            }
        } else {
            $group = null;
        }

        $filters = [];
        foreach (array_slice((array) ($d['filters'] ?? []), 0, 8) as $f) {
            $col = $f['field'] ?? null;
            $op = $f['op'] ?? 'eq';
            if (!in_array($col, $cols, true) || !isset(self::OPS[$op])) {
                throw new \InvalidArgumentException(__('A filter is invalid.'));
            }
            $filters[] = ['field' => $col, 'op' => $op, 'value' => in_array($op, ['null', 'notnull'], true) ? null : mb_substr((string) ($f['value'] ?? ''), 0, 120)];
        }

        $dateField = $d['date_field'] ?? $spec['dates'][0];
        if (!in_array($dateField, $spec['dates'], true)) {
            throw new \InvalidArgumentException(__('Unknown date field.'));
        }
        $days = isset($d['days']) && $d['days'] !== '' && $d['days'] !== null ? max(1, min(1825, (int) $d['days'])) : null;

        return ['entity' => $e, 'metric' => $metric, 'field' => $metric === 'count' ? null : $field, 'group_by' => $group, 'bucket' => $group && in_array($group, $spec['dates'], true) ? $bucket : null,
            'filters' => $filters, 'date_field' => $dateField, 'days' => $days, 'order' => ($d['order'] ?? 'label') === 'value' ? 'value' : 'label', 'limit' => max(1, min(500, (int) ($d['limit'] ?? 100)))];
    }

    /** @return array{rows:list<array{label:string,value:float,count:int}>,total:float,count:int,truncated:bool,definition:array} */
    public function run(User|int $owner, array $definition): array
    {
        $uid = $owner instanceof User ? $owner->id : $owner;
        $d = self::normalize($definition);
        $spec = self::ENTITIES[$d['entity']];

        $q = DB::table($spec['table'])->where('user_id', $uid);
        foreach ($d['filters'] as $f) {
            $op = self::OPS[$f['op']];
            $f['op'] === 'null' ? $q->whereNull($f['field']) : ($f['op'] === 'notnull' ? $q->whereNotNull($f['field']) : $q->where($f['field'], $op, $f['value']));
        }
        if ($d['days']) {
            $q->where($d['date_field'], '>=', now()->subDays($d['days'])->startOfDay());
        }
        $select = array_values(array_unique(array_filter([$d['group_by'], $d['field']])));
        $rows = $q->limit(self::MAX_ROWS + 1)->get($select ?: ['id']);
        $truncated = $rows->count() > self::MAX_ROWS;
        $rows = $rows->take(self::MAX_ROWS);

        $isDate = $d['group_by'] && in_array($d['group_by'], $spec['dates'], true);
        $groups = [];
        foreach ($rows as $r) {
            $key = '';
            if ($d['group_by']) {
                $raw = $r->{$d['group_by']};
                $key = $raw === null || $raw === '' ? '' : ($isDate ? date(self::BUCKETS[$d['bucket']], strtotime((string) $raw)) : (string) $raw);
            }
            $g = &$groups[$key];
            $g ??= ['n' => 0, 'sum' => 0.0];
            $g['n']++;
            $g['sum'] += $d['field'] ? (float) $r->{$d['field']} : 0;
            unset($g);
        }
        $labels = $d['group_by'] && !$isDate ? $this->labels($uid, $d['group_by'], array_keys($groups)) : [];
        $out = [];
        foreach ($groups as $key => $g) {
            $value = $d['metric'] === 'count' ? $g['n'] : ($d['metric'] === 'sum' ? $g['sum'] : ($g['n'] ? $g['sum'] / $g['n'] : 0));
            $out[] = ['label' => $d['group_by'] ? ($key === '' ? __('(empty)') : ($labels[$key] ?? $key)) : __('Total'), 'value' => round($value, 2), 'count' => $g['n']];
        }
        usort($out, $d['order'] === 'value' ? fn ($a, $b) => $b['value'] <=> $a['value'] : fn ($a, $b) => strcmp($a['label'], $b['label']));
        $out = array_slice($out, 0, $d['limit']);
        $all = $rows->count();
        $sum = array_sum(array_column($groups, 'sum'));
        $total = $d['metric'] === 'count' ? $all : ($d['metric'] === 'sum' ? $sum : ($all ? $sum / $all : 0));

        return ['rows' => $out, 'total' => round((float) $total, 2), 'count' => $all, 'truncated' => $truncated, 'definition' => $d];
    }

    /** Names for ids (people, stages, pipelines, contacts). */
    private function labels(int $uid, string $col, array $keys): array
    {
        $ids = array_filter(array_map('intval', $keys));
        if (!$ids) {
            return [];
        }

        return match ($col) {
            'assigned_to' => User::whereIn('id', $ids)->pluck('name', 'id')->all(),
            'stage_id' => PipelineStage::whereIn('id', $ids)->pluck('name', 'id')->all(),
            'pipeline_id' => DB::table('pipelines')->where('user_id', $uid)->whereIn('id', $ids)->pluck('name', 'id')->all(),
            'contact_id' => DB::table('contacts')->where('user_id', $uid)->whereIn('id', $ids)->pluck('name', 'id')->all(),
            default => [],
        };
    }

    public static function csv(array $result): string
    {
        $h = fopen('php://temp', 'w+');
        fputcsv($h, [__('Group'), __('Value'), __('Records')]);
        foreach ($result['rows'] as $r) {
            $cell = (string) $r['label'];
            fputcsv($h, [preg_match('/^[=+\-@\t\r]/', $cell) ? "'" . $cell : $cell, $r['value'], $r['count']]);
        }
        rewind($h);

        return (string) stream_get_contents($h);
    }
}
