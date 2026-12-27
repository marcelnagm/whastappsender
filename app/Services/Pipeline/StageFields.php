<?php

namespace App\Services\Pipeline;

use App\Models\Deal;
use App\Models\PipelineStage;

/** Fields a deal must have filled in before it can enter a stage. Sending a deal to "lost" is always allowed. */
class StageFields
{
    public const FIELDS = ['value' => 'Value', 'contact_id' => 'Contact', 'company_id' => 'Company', 'expected_close_date' => 'Expected close date',
        'assigned_to' => 'Owner', 'source' => 'Source', 'items' => 'Products'];

    public function set(PipelineStage $stage, array $fields): PipelineStage
    {
        $stage->required_fields = array_values(array_intersect(array_keys(self::FIELDS), $fields)) ?: null;
        $stage->save();

        return $stage;
    }

    public function guard(Deal $deal, PipelineStage $target): void
    {
        if ($deal->stage_id === $target->id || $target->kind === 'lost') {
            return;
        }
        $missing = array_filter((array) $target->required_fields, fn ($f) => match ($f) {
            'items' => $deal->items()->doesntExist(),
            'value' => (float) $deal->value <= 0,
            default => !$deal->{$f},
        });
        abort_if($missing !== [], 422, __('Fill in these fields before moving to ":stage": :fields', ['stage' => $target->name, 'fields' => implode(', ', array_map(fn ($f) => __(self::FIELDS[$f]), $missing))]));
    }
}
