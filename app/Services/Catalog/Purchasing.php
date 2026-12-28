<?php

namespace App\Services\Catalog;

use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use Illuminate\Support\Facades\DB;

/** Suppliers and purchase orders. Receiving an order adds its quantities to the stock. */
class Purchasing
{
    public function addSupplier(int $userId, array $input): Supplier
    {
        $d = validator($input, ['name' => 'required|string|max:160', 'email' => 'nullable|email|max:160', 'phone' => 'nullable|string|max:40'])->validate();

        return Supplier::create($d + ['user_id' => $userId]);
    }

    public function order(int $userId, array $input): PurchaseOrder
    {
        $d = validator($input, ['supplier_id' => 'required|integer', 'expected_on' => 'nullable|date', 'items' => 'required|array|min:1|max:100', 'items.*.product_id' => 'required|integer',
            'items.*.qty' => 'required|numeric|min:0.01|max:1000000', 'items.*.cost' => 'nullable|numeric|min:0|max:99999999'])->validate();
        abort_unless(Supplier::where('user_id', $userId)->whereKey($d['supplier_id'])->exists(), 422, __('Supplier not found.'));
        $names = Product::where('user_id', $userId)->whereIn('id', array_column($d['items'], 'product_id'))->pluck('name', 'id');
        $items = array_map(function ($i) use ($names) {
            abort_unless(isset($names[$i['product_id']]), 422, __('Product not found.'));

            return ['product_id' => (int) $i['product_id'], 'name' => $names[$i['product_id']], 'qty' => (float) $i['qty'], 'cost' => (float) ($i['cost'] ?? 0)];
        }, array_values($d['items']));

        return PurchaseOrder::create(['user_id' => $userId, 'supplier_id' => $d['supplier_id'], 'expected_on' => $d['expected_on'] ?? null, 'items' => $items,
            'total' => round(array_sum(array_map(fn ($i) => $i['qty'] * $i['cost'], $items)), 2), 'status' => 'open'])->fresh();
    }

    public function receive(int $userId, int $id, int $by): void
    {
        DB::transaction(function () use ($userId, $id, $by) {
            $o = PurchaseOrder::where('user_id', $userId)->lockForUpdate()->findOrFail($id);
            abort_unless($o->status === 'open', 422, __('This order is already closed.'));
            $o->update(['status' => 'received', 'received_at' => now()]);
            foreach ($o->items as $i) {
                if (Product::where('user_id', $userId)->whereKey($i['product_id'])->exists()) {
                    app(Stock::class)->adjust($userId, $i['product_id'], $i['qty'], 'purchase #' . $o->id, $by);
                }
            }
        });
    }

    public function cancel(int $userId, int $id): void
    {
        PurchaseOrder::where('user_id', $userId)->findOrFail($id);
        abort_unless(PurchaseOrder::whereKey($id)->where('status', 'open')->update(['status' => 'canceled']), 422, __('This order is already closed.'));
    }

    public function report(int $userId): array
    {
        $suppliers = Supplier::where('user_id', $userId)->orderBy('name')->get();
        $names = $suppliers->pluck('name', 'id');

        return ['suppliers' => $suppliers->map->only(['id', 'name', 'email', 'phone'])->all(),
            'orders' => PurchaseOrder::where('user_id', $userId)->latest('id')->limit(100)->get()->map(fn ($o) => ['id' => $o->id, 'supplier' => $names[$o->supplier_id] ?? null,
                'items' => $o->items, 'total' => $o->total, 'status' => $o->status, 'expected_on' => $o->expected_on?->toDateString()])->all()];
    }
}
