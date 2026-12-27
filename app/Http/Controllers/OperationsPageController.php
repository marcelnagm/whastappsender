<?php

namespace App\Http\Controllers;

use App\Models\PipelineStage;
use App\Services\Catalog\Stock;
use App\Services\Contacts\Assets;
use App\Services\Contacts\Loyalty;
use App\Services\Pipeline\StageFields;
use App\Services\SalesOps\Expenses;
use App\Services\Team\TeamContext;
use Illuminate\Http\Request;

/** Screens "Stock", "Customer assets", "Loyalty" and "Expenses", and the required fields of a stage. */
class OperationsPageController extends Controller
{
    public function stageFields(Request $r, StageFields $s, int $stage)
    {
        $s->set(PipelineStage::where('user_id', $r->user()->id)->findOrFail($stage), (array) $r->input('fields', []));

        return back()->with('success', __('Settings saved.'));
    }

    public function stock(Request $r, Stock $s)
    {
        return view('operations.stock', ['products' => $s->list($r->user()->id)]);
    }

    public function adjustStock(Request $r, Stock $s, int $product)
    {
        $d = $r->validate(['qty' => 'nullable|numeric|between:-1000000,1000000', 'reason' => 'nullable|string|max:160', 'min_stock' => 'nullable|numeric|min:0']);
        $s->setMinimum($r->user()->id, $product, isset($d['min_stock']) ? (float) $d['min_stock'] : null);
        if (!empty($d['qty'])) {
            $s->adjust($r->user()->id, $product, (float) $d['qty'], $d['reason'] ?? null, TeamContext::actor($r)->id);
        }

        return back()->with('success', __('Settings saved.'));
    }

    public function assets(Request $r, Assets $a)
    {
        return view('operations.assets', ['assets' => $a->list($r->user()->id)]);
    }

    public function storeAsset(Request $r, Assets $a)
    {
        $a->save($r->user()->id, $r->all());

        return back()->with('success', __('Saved.'));
    }

    public function deleteAsset(Request $r, Assets $a, int $asset)
    {
        $a->delete($r->user()->id, $asset);

        return back()->with('success', __('Removed.'));
    }

    public function loyalty(Request $r, Loyalty $l)
    {
        return view('operations.loyalty', ['report' => $l->report($r->user()->id)]);
    }

    public function updateLoyalty(Request $r, Loyalty $l)
    {
        $l->update($r->user()->id, ['enabled' => $r->boolean('enabled')] + $r->only(['points_per_unit', 'reward']));

        return back()->with('success', __('Settings saved.'));
    }

    public function redeem(Request $r, Loyalty $l)
    {
        $d = $r->validate(['contact' => 'required|string|max:160', 'points' => 'required|integer', 'reason' => 'nullable|string|max:160']);
        $l->redeem($r->user()->id, $d['contact'], (int) $d['points'], $d['reason'] ?? null, TeamContext::actor($r)->id);

        return back()->with('success', __('Saved.'));
    }

    public function expenses(Request $r, Expenses $e)
    {
        $admin = app(TeamContext::class)->can('team');

        return view('operations.expenses', ['expenses' => $e->list($r->user()->id, $admin ? null : TeamContext::actor($r)->id), 'admin' => $admin]);
    }

    public function storeExpense(Request $r, Expenses $e)
    {
        $e->add($r->user()->id, TeamContext::actor($r), $r->all());

        return back()->with('success', __('Saved.'));
    }

    public function decideExpense(Request $r, Expenses $e, int $expense)
    {
        $e->decide($r->user()->id, TeamContext::actor($r), $expense, $r->boolean('approve'));

        return back()->with('success', __('Saved.'));
    }
}
