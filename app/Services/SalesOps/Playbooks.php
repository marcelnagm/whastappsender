<?php

namespace App\Services\SalesOps;

use App\Models\Deal;
use App\Models\PipelineStage;
use App\Models\Playbook;

/** What to say and do: a guide per pipeline stage and/or per competitor. */
class Playbooks
{
    public function save(int $userId, array $input, ?int $id = null): Playbook
    {
        $d = validator($input, ['title' => 'required|string|max:160', 'content' => 'required|string|max:8000', 'stage_id' => 'nullable|integer', 'competitor' => 'nullable|string|max:80'])->validate();
        abort_if(!empty($d['stage_id']) && !PipelineStage::where('user_id', $userId)->whereKey($d['stage_id'])->exists(), 422, __('Stage not found.'));
        $p = $id ? Playbook::where('user_id', $userId)->findOrFail($id) : new Playbook(['user_id' => $userId]);
        $p->fill($d)->save();

        return $p;
    }

    public function delete(int $userId, int $id): void
    {
        Playbook::where('user_id', $userId)->findOrFail($id)->delete();
    }

    /** All guides, or the ones that apply to a deal (its stage, plus the general ones). */
    public function list(int $userId, ?int $dealId = null): array
    {
        $stage = $dealId ? Deal::where('user_id', $userId)->findOrFail($dealId)->stage_id : null;

        return Playbook::where('user_id', $userId)->when($dealId, fn ($q) => $q->where(fn ($w) => $w->where('stage_id', $stage)->orWhereNull('stage_id')))
            ->orderBy('title')->limit(200)->get()->map->only(['id', 'title', 'stage_id', 'competitor', 'content'])->all();
    }
}
