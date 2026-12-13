<?php

namespace App\Services\Analytics;

use App\Models\User;
use App\Support\MiniPdf;

/** A report as a file: CSV (UTF-8, opens in Excel) or PDF (A4 landscape table). Same numbers as the card. */
class ReportExport
{
    public const FORMATS = ['csv', 'pdf'];

    public function __construct(private ReportCatalog $catalog)
    {
    }

    /** @return array{filename:string,mime:string,content:string,title:string} */
    public function make(string $key, User $user, string $format, ?int $days = null, ?string $compare = null): array
    {
        abort_unless(isset(ReportCatalog::visibleTo($user)[$key]) && in_array($format, self::FORMATS, true), 404);
        $d = Period::days($days, 90);
        $c = $compare && ReportCatalog::comparable($key) && in_array($compare, ReportCatalog::COMPARE_WITH, true) ? $this->catalog->compare($key, $user, $d, $compare) : null;
        $p = $c ? $c['current'] : $this->catalog->build($key, $user, $d);
        $title = __(ReportCatalog::CARDS[$key][1]);
        $name = $key . '-' . now()->format('Ymd') . '-' . $d . 'd.' . $format;
        $sub = __(':n days', ['n' => $d]) . ' · ' . now()->format('Y-m-d H:i') . ($c ? ' · ' . __('vs :value', ['value' => $c['headline']['previous'] . ($c['headline']['change_pct'] === null ? '' : ' (' . ($c['headline']['change_pct'] > 0 ? '+' : '') . $c['headline']['change_pct'] . '%)')]) . ' ' . $c['previous_window']['from'] . ' → ' . $c['previous_window']['to'] : '');

        return $format === 'csv'
            ? ['filename' => $name, 'mime' => 'text/csv; charset=UTF-8', 'content' => $this->csv($p), 'title' => $title]
            : ['filename' => $name, 'mime' => 'application/pdf', 'content' => $this->pdf($p, $title, $sub), 'title' => $title];
    }

    public function csv(array $p): string
    {
        $out = "\xEF\xBB\xBF"; // BOM: Excel reads UTF-8
        $out .= $this->line(array_map(fn ($c) => $this->human($c), $p['columns']));
        foreach ($p['rows'] as $r) {
            $out .= $this->line($r);
        }

        return $out;
    }

    public function pdf(array $p, string $title, string $subtitle): string
    {
        $pdf = new MiniPdf($title, $subtitle);
        $pdf->headline((string) $p['headline']);
        if (!empty($p['note'])) {
            $pdf->line((string) $p['note']);
        }
        $pdf->table(array_map(fn ($c) => $this->human($c), $p['columns']), $p['rows']);

        return $pdf->render();
    }

    private function human(string $k): string
    {
        return ucfirst(str_replace('_', ' ', $k));
    }

    /** one CSV line; a text that starts with = + - @ would run as a formula in a spreadsheet, so it gets a leading quote */
    private function line(array $cells): string
    {
        return implode(',', array_map(function ($v) {
            $s = $v === null ? '' : (string) $v;
            if ($s !== '' && !is_numeric($s) && str_contains('=+-@', $s[0])) {
                $s = "'" . $s;
            }

            return '"' . str_replace('"', '""', $s) . '"';
        }, $cells)) . "\r\n";
    }
}
