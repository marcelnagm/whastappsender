<?php

namespace App\Services\Copilot;

use App\Models\Deal;
use App\Models\DealItem;
use App\Models\Product;
use Illuminate\Support\Facades\DB;

/**
 * What to offer a customer next, from the account's own sales: the products that appear in won deals together with what this customer already
 * bought ("bought together"), or the best sellers when the customer has no purchase yet. Products already bought or being negotiated are left
 * out. No AI: counting over the deal items, with the number of deals behind each suggestion so a person can judge how solid it is.
 */
class NextOffer
{
    /** @return array{contact_id:int,bought:array,suggestions:array<int,array<string,mixed>>} */
    public function forContact(int $userId, int $contactId, int $limit = 5): array
    {
        $mine = Deal::where('user_id', $userId)->where('contact_id', $contactId)->get(['id', 'status']);
        $boughtIds = $this->productIds($userId, $mine->where('status', 'won')->pluck('id')->all());
        $skip = array_values(array_unique(array_merge($boughtIds, $this->productIds($userId, $mine->where('status', 'open')->pluck('id')->all()))));
        $limit = min(max($limit, 1), 20);

        $rows = [];
        $basis = 'popular';
        if ($boughtIds) {
            $together = DealItem::where('deal_items.user_id', $userId)->whereNotNull('product_id')
                ->whereIn('deal_id', DealItem::where('user_id', $userId)->whereIn('product_id', $boughtIds)->pluck('deal_id'))
                ->whereIn('deal_id', Deal::where('user_id', $userId)->where('status', 'won')->where('contact_id', '!=', $contactId)->pluck('id'))
                ->whereNotIn('product_id', $skip)->groupBy('product_id')->select('product_id', DB::raw('count(distinct deal_id) as deals'))->orderByDesc('deals')->limit($limit)->get();
            $base = max(1, Deal::where('user_id', $userId)->where('status', 'won')->where('contact_id', '!=', $contactId)->whereIn('id', DealItem::where('user_id', $userId)->whereIn('product_id', $boughtIds)->pluck('deal_id'))->count());
            foreach ($together as $t) {
                $rows[] = ['product_id' => (int) $t->product_id, 'deals' => (int) $t->deals, 'confidence' => (int) round($t->deals / $base * 100)];
            }
            $basis = 'bought_together';
        }
        if (!$rows) {
            $basis = 'popular';
            $pop = DealItem::where('user_id', $userId)->whereNotNull('product_id')->whereIn('deal_id', Deal::where('user_id', $userId)->where('status', 'won')->pluck('id'))
                ->whereNotIn('product_id', $skip)->groupBy('product_id')->select('product_id', DB::raw('count(distinct deal_id) as deals'))->orderByDesc('deals')->limit($limit)->get();
            foreach ($pop as $t) {
                $rows[] = ['product_id' => (int) $t->product_id, 'deals' => (int) $t->deals, 'confidence' => null];
            }
        }

        $products = Product::where('user_id', $userId)->where('active', true)->whereIn('id', array_column($rows, 'product_id'))->get()->keyBy('id');
        $out = [];
        foreach ($rows as $r) {
            if ($p = $products[$r['product_id']] ?? null) {
                $out[] = ['product_id' => $p->id, 'name' => $p->name, 'price' => (float) $p->price, 'reason' => $basis, 'deals' => $r['deals'], 'confidence' => $r['confidence']];
            }
        }

        return ['contact_id' => $contactId, 'bought' => Product::whereIn('id', $boughtIds)->pluck('name', 'id')->map(fn ($n, $id) => ['product_id' => (int) $id, 'name' => $n])->values()->all(), 'suggestions' => $out];
    }

    /** @return array<int,int> */
    private function productIds(int $userId, array $dealIds): array
    {
        return $dealIds ? DealItem::where('user_id', $userId)->whereIn('deal_id', $dealIds)->whereNotNull('product_id')->pluck('product_id')->unique()->map(fn ($i) => (int) $i)->values()->all() : [];
    }
}
