<?php

namespace App\Support;

/**
 * A tiny PDF writer for tables: A4 landscape, Helvetica, a title block and a table that breaks across pages (the header repeats).
 * No dependency. Text is written in Windows-1252, so Latin scripts (English, Portuguese, Spanish, French, German...) print correctly and
 * characters outside it become "?"; CSV is the format for every script.
 */
class MiniPdf
{
    private const W = 842;
    private const H = 595;
    private const M = 36;
    private const ROW = 15;

    /** @var array<int,string> content streams, one per page */
    private array $pages = [];
    private string $cur = '';
    private float $y = 0;

    public function __construct(private string $title, private string $subtitle = '')
    {
        $this->newPage();
        $this->text(self::M, $this->y, $this->title, 16, true);
        $this->y -= 20;
        if ($this->subtitle !== '') {
            $this->text(self::M, $this->y, $this->subtitle, 9);
            $this->y -= 16;
        }
    }

    public function headline(string $text): self
    {
        $this->text(self::M, $this->y - 8, $text, 22, true);
        $this->y -= 32;

        return $this;
    }

    public function line(string $text): self
    {
        $this->text(self::M, $this->y, $text, 9);
        $this->y -= 14;

        return $this;
    }

    /** @param array<int,string> $columns @param array<int,array<int,mixed>> $rows */
    public function table(array $columns, array $rows): self
    {
        $n = max(1, count($columns));
        $weights = [];
        foreach ($columns as $i => $c) {
            $w = mb_strlen((string) $c);
            foreach ($rows as $r) {
                $w = max($w, mb_strlen((string) ($r[$i] ?? '')));
            }
            $weights[$i] = min(max($w, 6), 40);
        }
        $avail = self::W - 2 * self::M;
        $sum = array_sum($weights) ?: 1;
        $widths = array_map(fn ($w) => $avail * $w / $sum, $weights);
        $this->tableHeader($columns, $widths);
        foreach ($rows as $k => $r) {
            if ($this->y < self::M + self::ROW) {
                $this->newPage();
                $this->tableHeader($columns, $widths);
            }
            if ($k % 2 === 1) {
                $this->cur .= sprintf("0.96 g %.2f %.2f %.2f %.2f re f 0 g\n", self::M, $this->y - 4, $avail, self::ROW);
            }
            $x = self::M;
            for ($i = 0; $i < $n; $i++) {
                $this->text($x + 3, $this->y, $this->fit((string) ($r[$i] ?? ''), $widths[$i] - 6, 9), 9);
                $x += $widths[$i];
            }
            $this->y -= self::ROW;
        }

        return $this;
    }

    public function render(): string
    {
        $pages = array_merge($this->pages, [$this->cur]);
        $count = count($pages);
        $objs = [];
        $objs[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $kids = [];
        for ($i = 0; $i < $count; $i++) {
            $kids[] = (5 + $i * 2) . ' 0 R';
        }
        $objs[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . $count . ' >>';
        $objs[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objs[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        foreach ($pages as $i => $stream) {
            $page = 5 + $i * 2;
            $objs[$page] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' . self::W . ' ' . self::H . '] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents ' . ($page + 1) . ' 0 R >>';
            $objs[$page + 1] = '<< /Length ' . strlen($stream) . " >>\nstream\n" . $stream . "\nendstream";
        }
        $out = "%PDF-1.4\n";
        $off = [];
        foreach ($objs as $id => $body) {
            $off[$id] = strlen($out);
            $out .= $id . " 0 obj\n" . $body . "\nendobj\n";
        }
        $xref = strlen($out);
        $out .= "xref\n0 " . (count($objs) + 1) . "\n0000000000 65535 f \n";
        foreach ($off as $o) {
            $out .= sprintf("%010d 00000 n \n", $o);
        }

        return $out . 'trailer << /Size ' . (count($objs) + 1) . ' /Root 1 0 R >>' . "\nstartxref\n" . $xref . "\n%%EOF\n";
    }

    private function tableHeader(array $columns, array $widths): void
    {
        $this->cur .= sprintf("0.88 g %.2f %.2f %.2f %.2f re f 0 g\n", self::M, $this->y - 4, self::W - 2 * self::M, self::ROW);
        $x = self::M;
        foreach ($columns as $i => $c) {
            $this->text($x + 3, $this->y, $this->fit((string) $c, $widths[$i] - 6, 9), 9, true);
            $x += $widths[$i];
        }
        $this->y -= self::ROW;
    }

    private function newPage(): void
    {
        if ($this->cur !== '') {
            $this->pages[] = $this->cur;
        }
        $this->cur = '';
        $this->y = self::H - self::M - 10;
    }

    private function text(float $x, float $y, string $s, int $size, bool $bold = false): void
    {
        $this->cur .= sprintf("BT /%s %d Tf %.2f %.2f Td (%s) Tj ET\n", $bold ? 'F2' : 'F1', $size, $x, $y, $this->esc($s));
    }

    private function esc(string $s): string
    {
        $c = @iconv('UTF-8', 'CP1252//TRANSLIT//IGNORE', $s);
        $c = $c === false ? preg_replace('/[^\x20-\x7e]/', '?', $s) : $c;

        return str_replace(['\\', '(', ')', "\r", "\n"], ['\\\\', '\\(', '\\)', ' ', ' '], $c);
    }

    /** cut the text so it fits the width (Helvetica averages ~0.5 em per character) */
    private function fit(string $s, float $width, int $size): string
    {
        $max = max(1, (int) floor($width / ($size * 0.52)));

        return mb_strlen($s) > $max ? mb_substr($s, 0, max(1, $max - 1)) . '…' : $s;
    }
}
