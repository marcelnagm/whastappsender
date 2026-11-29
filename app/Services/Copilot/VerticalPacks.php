<?php

namespace App\Services\Copilot;

use App\Models\ContactField;
use App\Models\LostReason;
use App\Models\Pipeline;
use App\Models\PipelineStage;
use App\Models\QuickReply;
use App\Models\Sequence;
use App\Models\SequenceStep;
use App\Models\User;

/** Industry packs (config/verticals.php): pipeline, custom fields, lost reasons, quick replies and a sequence, added without duplicating or overwriting. */
class VerticalPacks
{
    private const COLORS = ['open' => ['#6c757d', '#0d6efd', '#6f42c1', '#fd7e14', '#20c997'], 'won' => ['#198754'], 'lost' => ['#dc3545']];

    /** "en|pt|es" in the language of the interface (English when missing). */
    public static function t(string $triple): string
    {
        $p = explode('|', $triple);
        $i = match (true) { str_starts_with(app()->getLocale(), 'pt') => 1, str_starts_with(app()->getLocale(), 'es') => 2, default => 0 };

        return trim($p[$i] ?? $p[0]);
    }

    /** @return array<int,array{key:string,name:string,stages:int,fields:int,quick_replies:int}> */
    public function all(): array
    {
        return collect(config('verticals'))->map(fn ($v, $k) => ['key' => $k, 'name' => self::t($v['name']), 'stages' => count($v['stages']), 'fields' => count($v['fields']),
            'quick_replies' => count($v['quick_replies'])])->values()->all();
    }

    /** @return array{pipeline:bool,fields:int,lost_reasons:int,quick_replies:int,sequence:bool} what was added */
    public function apply(User $owner, string $key): array
    {
        $v = config("verticals.{$key}");
        abort_if(!$v, 404, __('Unknown industry pack.'));
        $r = ['pipeline' => false, 'fields' => 0, 'lost_reasons' => 0, 'quick_replies' => 0, 'sequence' => false];

        $pname = self::t($v['pipeline']);
        if (!Pipeline::where('user_id', $owner->id)->where('name', $pname)->exists()) {
            $p = Pipeline::create(['user_id' => $owner->id, 'name' => $pname, 'is_default' => false]);
            $openIdx = 0;
            foreach ($v['stages'] as $i => [$label, $kind]) {
                $color = $kind === 'open' ? self::COLORS['open'][$openIdx++ % 5] : self::COLORS[$kind][0];
                PipelineStage::create(['user_id' => $owner->id, 'pipeline_id' => $p->id, 'name' => self::t($label), 'kind' => $kind, 'color' => $color, 'position' => $i]);
            }
            $r['pipeline'] = true;
        }
        foreach ($v['fields'] as $i => [$fkey, $label, $type, $options]) {
            if (!ContactField::where('user_id', $owner->id)->where('key', $fkey)->exists()) {
                ContactField::create(['user_id' => $owner->id, 'key' => $fkey, 'label' => self::t($label), 'type' => $type, 'options' => $type === 'select' ? $options : null, 'position' => 100 + $i]);
                $r['fields']++;
            }
        }
        foreach ($v['lost_reasons'] as $name) {
            if (!LostReason::where('user_id', $owner->id)->where('name', self::t($name))->exists()) {
                LostReason::create(['user_id' => $owner->id, 'name' => self::t($name)]);
                $r['lost_reasons']++;
            }
        }
        foreach ($v['quick_replies'] as [$short, $title, $body]) {
            if (!QuickReply::where('user_id', $owner->id)->where('shortcut', $short)->exists()) {
                QuickReply::create(['user_id' => $owner->id, 'shortcut' => $short, 'title' => self::t($title), 'body' => self::t($body), 'created_by' => $owner->id, 'uses' => 0]);
                $r['quick_replies']++;
            }
        }
        [$sname, $steps] = [self::t($v['sequence'][0]), $v['sequence'][1]];
        if (!Sequence::where('user_id', $owner->id)->where('name', $sname)->exists()) {
            $seq = Sequence::create(['user_id' => $owner->id, 'name' => $sname, 'active' => false]); // inactive: the account reviews the texts first
            foreach ($steps as $i => [$delay, $text]) {
                SequenceStep::create(['sequence_id' => $seq->id, 'position' => $i + 1, 'delay_minutes' => $delay, 'body' => self::t($text)]);
            }
            $r['sequence'] = true;
        }

        return $r;
    }
}
