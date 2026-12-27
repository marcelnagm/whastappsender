<?php

namespace App\Http\Controllers\Api;

use App\Models\PipelineStage;
use App\Services\Catalog\Stock;
use App\Services\Contacts\Assets;
use App\Services\Contacts\Loyalty;
use App\Services\Pipeline\StageFields;
use App\Services\SalesOps\Expenses;
use App\Services\Team\TeamContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** Required stage fields, stock, customer assets, loyalty points and expenses. */
class OperationsController extends ApiController
{
    private function uid(): int
    {
        return (int) Auth::id();
    }

    public function stageFields(Request $r, StageFields $s, int $stage)
    {
        $row = $s->set(PipelineStage::where('user_id', $this->uid())->findOrFail($stage), (array) $r->input('fields', []));

        return $this->success(['stage_id' => $row->id, 'required_fields' => $row->required_fields ?? []]);
    }

    public function stock(Stock $s)
    {
        return $this->success(['products' => $s->list($this->uid())]);
    }

    public function adjustStock(Request $r, Stock $s, int $product)
    {
        $d = $r->validate(['qty' => 'nullable|numeric|between:-1000000,1000000', 'reason' => 'nullable|string|max:160', 'min_stock' => 'nullable|numeric|min:0']);
        if (array_key_exists('min_stock', $d)) {
            $s->setMinimum($this->uid(), $product, $d['min_stock'] === null ? null : (float) $d['min_stock']);
        }
        if (!empty($d['qty'])) {
            $s->adjust($this->uid(), $product, (float) $d['qty'], $d['reason'] ?? null, TeamContext::actor($r)->id);
        }

        return $this->success(['products' => $s->list($this->uid())]);
    }

    public function assets(Request $r, Assets $a)
    {
        return $this->success(['assets' => $a->list($this->uid(), $r->integer('contact_id') ?: null)]);
    }

    public function saveAsset(Request $r, Assets $a, ?int $asset = null)
    {
        return $this->success(['id' => $a->save($this->uid(), $r->all(), $asset)->id], 'Saved.', $asset ? 200 : 201);
    }

    public function deleteAsset(Assets $a, int $asset)
    {
        $a->delete($this->uid(), $asset);

        return $this->success(['id' => $asset]);
    }

    public function loyalty(Loyalty $l)
    {
        return $this->success($l->report($this->uid()));
    }

    public function updateLoyalty(Request $r, Loyalty $l)
    {
        $l->update($this->uid(), $r->all());

        return $this->success($l->report($this->uid()));
    }

    public function redeem(Request $r, Loyalty $l)
    {
        $d = $r->validate(['contact' => 'required|string|max:160', 'points' => 'required|integer', 'reason' => 'nullable|string|max:160']);

        return $this->success(['balance' => $l->redeem($this->uid(), $d['contact'], (int) $d['points'], $d['reason'] ?? null, TeamContext::actor($r)->id)]);
    }

    public function expenses(Request $r, Expenses $e)
    {
        return $this->success(['expenses' => $e->list($this->uid(), app(TeamContext::class)->can('team') ? null : TeamContext::actor($r)->id)]);
    }

    public function addExpense(Request $r, Expenses $e)
    {
        return $this->success($e->add($this->uid(), TeamContext::actor($r), $r->all()), 'Created.', 201);
    }

    public function decideExpense(Request $r, Expenses $e, int $expense)
    {
        $d = $r->validate(['approve' => 'required|boolean']);

        return $this->success($e->decide($this->uid(), TeamContext::actor($r), $expense, (bool) $d['approve']));
    }
}
