<?php

namespace App\Services\Catalog;

use App\Models\Deal;
use App\Models\DealItem;
use App\Models\Product;
use App\Models\StockMovement;
use Illuminate\Support\Facades\DB;

/** Stock of the products that have a quantity filled in. Won deals take their items out; reopening them puts them back. */
class Stock
{
    public function adjust(int $userId, int $productId, float $qty, ?string $reason, ?int $by = null, ?int $dealId = null): Product
    {
        return DB::transaction(function () use ($userId, $productId, $qty, $reason, $by, $dealId) {
            $p = Product::where('user_id', $userId)->lockForUpdate()->findOrFail($productId);
            $p->stock = round((float) $p->stock + $qty, 2);
            $p->save();
            StockMovement::create(['user_id' => $userId, 'product_id' => $p->id, 'deal_id' => $dealId, 'qty' => $qty, 'reason' => $reason, 'created_by' => $by]);

            return $p;
        });
    }

    /** Brings the movements of a deal to what its status asks for, so running it twice changes nothing. */
    public function syncDeal(Deal $deal): void
    {
        $want = $deal->status === 'won'
            ? DealItem::where('deal_id', $deal->id)->whereNotNull('product_id')->get()->groupBy('product_id')->map(fn ($i) => -(float) $i->sum('quantity'))
            : collect();
        $have = StockMovement::where('deal_id', $deal->id)->get()->groupBy('product_id')->map(fn ($m) => (float) $m->sum('qty'));
        foreach ($want->keys()->merge($have->keys())->unique() as $id) {
            $delta = round(($want[$id] ?? 0) - ($have[$id] ?? 0), 2);
            if ($delta != 0 && Product::where('user_id', $deal->user_id)->whereKey($id)->whereNotNull('stock')->exists()) {
                $this->adjust((int) $deal->user_id, (int) $id, $delta, 'deal', null, $deal->id);
            }
        }
    }

    public function list(int $userId): array
    {
        return Product::where('user_id', $userId)->whereNotNull('stock')->orderBy('name')->limit(500)->get()
            ->map(fn ($p) => ['id' => $p->id, 'name' => $p->name, 'sku' => $p->sku, 'stock' => (float) $p->stock, 'min_stock' => $p->min_stock === null ? null : (float) $p->min_stock,
                'low' => $p->min_stock !== null && (float) $p->stock <= (float) $p->min_stock])->all();
    }

    public function setMinimum(int $userId, int $productId, ?float $min): void
    {
        Product::where('user_id', $userId)->findOrFail($productId)->update(['min_stock' => $min]);
    }
}
