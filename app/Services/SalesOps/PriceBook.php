<?php

namespace App\Services\SalesOps;

use App\Models\Contact;
use App\Models\PriceList;
use App\Models\PriceListItem;
use App\Models\Product;

/** Price of a product for a customer: the customer's price list (or the default one), volume tiers, else the catalog price. */
class PriceBook
{
    /** @return array{price:float,list:?string,source:string} */
    public function priceFor(Product $product, ?Contact $contact = null, float $qty = 1): array
    {
        $list = $contact?->price_list_id ? PriceList::where('user_id', $product->user_id)->find($contact->price_list_id) : null;
        $list ??= PriceList::where('user_id', $product->user_id)->where('is_default', true)->first();
        if (!$list) {
            return ['price' => (float) $product->price, 'list' => null, 'source' => 'catalog'];
        }

        $row = PriceListItem::where('price_list_id', $list->id)->where('product_id', $product->id)->where('min_qty', '<=', max($qty, 0.0001))->orderByDesc('min_qty')->first();
        if ($row) {
            return ['price' => round((float) $row->price, 2), 'list' => $list->name, 'source' => (float) $row->min_qty > 1 ? 'tier' : 'list'];
        }
        if ((float) $list->discount_pct > 0) {
            return ['price' => round((float) $product->price * (1 - (float) $list->discount_pct / 100), 2), 'list' => $list->name, 'source' => 'list_discount'];
        }

        return ['price' => (float) $product->price, 'list' => $list->name, 'source' => 'catalog'];
    }
}
