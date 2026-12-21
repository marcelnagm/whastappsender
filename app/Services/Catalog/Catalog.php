<?php

namespace App\Services\Catalog;

use App\Models\CatalogSetting;
use App\Models\Contact;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Notifications\AutomationNotice;
use App\Services\Contacts\ContactDuplicates;
use App\Services\Pipeline\DealItems;
use App\Services\Pipeline\Proposals;
use App\Services\Pipeline\SalesPipeline;
use App\Services\SalesOps\PriceBook;
use App\Services\Webhooks\OutboundWebhooks;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Self-service storefront: a public page lists the active products, the customer fills a cart and the order becomes
 * a contact, a deal with items (source "catalog") and a proposal the customer can still review. Prices follow the
 * customer's price list; a product with a stock number cannot be ordered beyond it.
 */
class Catalog
{
    public const MAX_LINES = 30;
    public const MAX_QTY = 999;

    public function __construct(private DealItems $items, private Proposals $proposals, private SalesPipeline $funnel, private PriceBook $prices)
    {
    }

    public function settings(int $ownerId): CatalogSetting
    {
        return CatalogSetting::for($ownerId);
    }

    public function url(CatalogSetting $s, ?Contact $contact = null): string
    {
        $q = $contact ? ['c' => rtrim(strtr(base64_encode(Crypt::encryptString((string) $contact->id)), '+/', '-_'), '=')] : [];

        return route('catalog.show', $s->slug) . ($q ? '?' . http_build_query($q) : '');
    }

    /** The contact a personal link was made for (null when the link is not valid). */
    public function contactFromLink(CatalogSetting $s, ?string $c): ?Contact
    {
        if (!$c) {
            return null;
        }
        try {
            $id = (int) Crypt::decryptString(base64_decode(strtr($c, '-_', '+/')));
        } catch (\Throwable) {
            return null;
        }

        return Contact::where('user_id', $s->user_id)->find($id);
    }

    public function products(int $ownerId)
    {
        return Product::where('user_id', $ownerId)->where('active', true)->where(fn ($q) => $q->whereNull('stock')->orWhere('stock', '>', 0))->orderBy('name')->limit(300)->get();
    }

    /**
     * @param array<int|string,mixed> $cart product_id => quantity
     * @return array{lines:array<int,array>,total:float}
     */
    public function quote(CatalogSetting $s, array $cart, ?Contact $contact = null): array
    {
        $cart = array_filter(array_map('intval', $cart), fn ($q) => $q > 0);
        abort_if(!$cart, 422, __('Add at least one item.'));
        abort_if(count($cart) > self::MAX_LINES, 422, __('Limit of :n items reached.', ['n' => self::MAX_LINES]));
        $products = Product::where('user_id', $s->user_id)->where('active', true)->whereIn('id', array_keys($cart))->get()->keyBy('id');
        $lines = [];
        $total = 0.0;
        foreach ($cart as $id => $qty) {
            $p = $products->get((int) $id);
            abort_if(!$p, 422, __('A product in your cart is no longer available.'));
            $qty = min($qty, self::MAX_QTY);
            abort_if($p->stock !== null && $qty > (float) $p->stock, 422, __('Only :n of :p in stock.', ['n' => rtrim(rtrim(number_format((float) $p->stock, 2, '.', ''), '0'), '.'), 'p' => $p->name]));
            $price = (float) $this->prices->priceFor($p, $contact, (float) $qty)['price'];
            $lines[] = ['product' => $p, 'qty' => $qty, 'price' => $price, 'total' => round($price * $qty, 2)];
            $total += $price * $qty;
        }
        $total = round($total, 2);
        abort_if($total < (float) $s->min_order, 422, __('The minimum order is :v.', ['v' => number_format((float) $s->min_order, 2)]));

        return ['lines' => $lines, 'total' => $total];
    }

    public function place(CatalogSetting $s, array $customer, array $cart, ?Contact $linked = null): Order
    {
        $owner = User::findOrFail($s->user_id);
        $phone = \App\Services\Forms\ContactFormFields::normalizePhone((string) $customer['phone']);
        $key = $phone ? ContactDuplicates::phoneKey($phone) : null;
        abort_if(!$phone || !$key, 422, __('Invalid phone number.'));

        return DB::transaction(function () use ($s, $owner, $customer, $cart, $linked, $key, $phone) {
            $found = $linked ?: Contact::where('user_id', $s->user_id)->get(['id', 'contact'])->first(fn ($c) => ContactDuplicates::phoneKey($c->contact) === $key);
            $contact = $found ? Contact::find($found->id) : null;
            $contact ??= Contact::create(['user_id' => $s->user_id, 'contact' => $phone, 'name' => mb_substr((string) $customer['name'], 0, 120), 'email' => $customer['email'] ?? null, 'status' => 'ativo']);

            $q = $this->quote($s, $cart, $contact);
            $coupon = null;
            $pct = 0.0;
            if (trim((string) ($customer['coupon'] ?? '')) !== '') {
                $coupon = app(\App\Services\Coupons\Coupons::class)->check((int) $s->user_id, (string) $customer['coupon'], $q['total'], $contact);
                $pct = $coupon['pct'];
            }
            $number = 1 + (int) Order::where('user_id', $s->user_id)->lockForUpdate()->max('number');
            $deal = $this->funnel->open($this->funnel->defaultFor($owner), ['title' => __('Order #:n', ['n' => $number]) . ' · ' . $contact->name, 'contact_id' => $contact->id, 'source' => 'catalog']);
            foreach ($q['lines'] as $l) {
                $this->items->add($deal, ['product_id' => $l['product']->id, 'quantity' => $l['qty'], 'unit_price' => $l['price']] + ($pct > 0 ? ['discount_pct' => $pct] : []));
                if ($l['product']->stock !== null) {
                    $l['product']->decrement('stock', $l['qty']); // until the next ERP sync brings the real number
                }
            }
            $deal = $deal->fresh();
            $final = $pct > 0 ? $this->items->total($deal) : $q['total'];
            $proposal = $this->proposals->createFor($deal, $owner->id);
            $order = Order::create([
                'user_id' => $s->user_id, 'number' => $number, 'token' => Str::lower(Str::random(40)), 'deal_id' => $deal->id, 'proposal_id' => $proposal->id, 'contact_id' => $contact->id,
                'status' => 'new', 'total' => $final, 'coupon_code' => $coupon['coupon']->code ?? null, 'discount' => round($q['total'] - $final, 2), 'customer_name' => mb_substr((string) $customer['name'], 0, 120), 'customer_phone' => $phone, 'customer_email' => $customer['email'] ?? null,
                'address' => $s->ask_address ? ($customer['address'] ?? null) : null, 'note' => $customer['note'] ?? null,
            ]);
            if ($coupon) {
                abort_unless(app(\App\Services\Coupons\Coupons::class)->redeem($coupon['coupon'], $contact->id, round($q['total'] - $final, 2), $deal->id, $order->id), 422, __('This coupon is not valid.'));
            }
            $owner->notify(new AutomationNotice(__('New order #:n from :name: :t', ['n' => $number, 'name' => $order->customer_name, 't' => number_format($q['total'], 2)]), route('salesops.index', 'orders')));
            app(OutboundWebhooks::class)->emit('order.created', $s->user_id, ['deal' => $deal, 'extra' => ['order' => $this->row($order)]]);

            return $order;
        });
    }

    public function row(Order $o): array
    {
        return ['id' => $o->id, 'number' => $o->number, 'status' => $o->status, 'total' => (float) $o->total, 'coupon' => $o->coupon_code, 'discount' => (float) $o->discount, 'customer_name' => $o->customer_name, 'customer_phone' => $o->customer_phone,
            'customer_email' => $o->customer_email, 'address' => $o->address, 'note' => $o->note, 'deal_id' => $o->deal_id, 'paid_at' => optional($o->paid_at)->toIso8601String(), 'created_at' => optional($o->created_at)->toIso8601String()];
    }

    public function setStatus(Order $o, string $status): Order
    {
        abort_if(!in_array($status, Order::STATUSES, true), 422, __('Invalid status.'));
        $o->update(['status' => $status, 'paid_at' => $status === 'paid' ? ($o->paid_at ?? now()) : $o->paid_at]);
        if ($status === 'paid' && $o->deal_id && ($d = \App\Models\Deal::find($o->deal_id)) && $d->status === 'open') {
            app(\App\Services\Copilot\ChatCheckout::class)->confirmPayment($d); // a paid order closes its deal as won
        }

        return $o->fresh();
    }
}
