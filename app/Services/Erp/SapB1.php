<?php

namespace App\Services\Erp;

use App\Models\Contact;
use App\Models\Deal;
use App\Models\ErpConnection;
use App\Models\Product;
use Illuminate\Support\Facades\Http;

/**
 * SAP Business One connector over the Service Layer (REST/OData v1).
 * Endpoints follow SAP's documented Service Layer (Login, Items, BusinessPartners, Orders); they have been
 * exercised only against fakes here, so validate against your own server before relying on them.
 */
class SapB1
{
    /** Load balancer stickiness cookie returned by Login next to B1SESSION. */
    private ?string $route = null;

    public function __construct(private ErpConnection $c) {}

    private function url(string $path): string
    {
        return rtrim($this->c->base_url, '/') . '/b1s/v1/' . ltrim($path, '/');
    }

    /** Opens a session; returns the B1SESSION cookie value. */
    public function login(): string
    {
        $res = Http::timeout(30)->acceptJson()->post($this->url('Login'), [
            'CompanyDB' => $this->c->company_db, 'UserName' => $this->c->username, 'Password' => $this->c->password,
        ]);
        if (! $res->successful()) {
            throw new \RuntimeException('SAP login failed: ' . ($res->json('error.message.value') ?: 'HTTP ' . $res->status()));
        }
        $sid = $res->json('SessionId');
        if (! $sid) {
            throw new \RuntimeException('SAP login returned no session');
        }
        $cookies = implode("\n", $res->toPsrResponse()->getHeader('Set-Cookie'));
        $this->route = preg_match('/(?:^|\n)ROUTEID=([^;\n]+)/', $cookies, $m) ? $m[1] : null;

        return $sid;
    }

    private function http(string $sid)
    {
        return Http::timeout(60)->acceptJson()->withHeaders(['Cookie' => 'B1SESSION=' . $sid . ($this->route ? '; ROUTEID=' . $this->route : ''), 'Prefer' => 'odata.maxpagesize=200']);
    }

    /** All rows of a collection, following odata.nextLink (bounded). */
    private function all(string $sid, string $path, int $maxPages = 50): \Generator
    {
        $next = $this->url($path);
        for ($i = 0; $next && $i < $maxPages; $i++) {
            $res = $this->http($sid)->get($next);
            if (! $res->successful()) {
                throw new \RuntimeException("SAP {$path} failed: HTTP " . $res->status());
            }
            foreach ((array) $res->json('value') as $row) {
                yield $row;
            }
            $body = (array) $res->json(); // literal keys: json('odata.nextLink') would read the dot as nesting
            $link = $body['odata.nextLink'] ?? $body['@odata.nextLink'] ?? null;
            $next = $link ? (str_starts_with($link, 'http') ? $link : $this->url(preg_replace('~^/?b1s/v1/~', '', $link))) : null; // the link may repeat the service root
        }
    }

    public function syncItems(string $sid): int
    {
        $n = 0;
        foreach ($this->all($sid, "Items?\$select=ItemCode,ItemName,SalesUnit,QuantityOnStock,Valid,ItemPrices") as $it) {
            $code = (string) ($it['ItemCode'] ?? '');
            if ($code === '') {
                continue;
            }
            $price = 0.0;
            foreach ((array) ($it['ItemPrices'] ?? []) as $p) {
                if ((int) ($p['PriceList'] ?? 0) === 1) {
                    $price = (float) ($p['Price'] ?? 0);
                }
            }
            $data = ['name' => mb_substr((string) ($it['ItemName'] ?? $code), 0, 120), 'unit' => mb_substr((string) ($it['SalesUnit'] ?? ''), 0, 20) ?: null,
                'stock' => $it['QuantityOnStock'] ?? null, 'active' => ($it['Valid'] ?? 'tYES') !== 'tNO'];
            if ($price > 0) {
                $data['price'] = $price;
            }
            Product::updateOrCreate(['user_id' => $this->c->user_id, 'sku' => mb_substr($code, 0, 40)], $data);
            $n++;
        }

        return $n;
    }

    public function syncCustomers(string $sid): int
    {
        $n = 0;
        foreach ($this->all($sid, "BusinessPartners?\$filter=CardType eq 'cCustomer'&\$select=CardCode,CardName,Phone1,Cellular,EmailAddress") as $bp) {
            $code = (string) ($bp['CardCode'] ?? '');
            $digits = preg_replace('/\D+/', '', (string) (($bp['Cellular'] ?? '') ?: ($bp['Phone1'] ?? '')));
            if ($code === '') {
                continue;
            }
            $contact = Contact::where('user_id', $this->c->user_id)->where('erp_code', $code)->first()
                ?: ($digits ? Contact::where('user_id', $this->c->user_id)->where('contact', $digits)->first() : null);
            if ($contact) {
                $contact->update(['erp_code' => $code]);
            } elseif ($digits) {
                Contact::create(['user_id' => $this->c->user_id, 'name' => mb_substr((string) ($bp['CardName'] ?? $code), 0, 120), 'contact' => $digits, 'email' => $bp['EmailAddress'] ?? null, 'erp_code' => $code]);
            } else {
                continue; // no phone: cannot be a chat/campaign contact
            }
            $n++;
        }

        return $n;
    }

    /** Pushes a won deal as a sales order; idempotent through deals.erp_order_ref. */
    public function pushOrder(string $sid, Deal $deal): ?string
    {
        if ($deal->erp_order_ref) {
            return $deal->erp_order_ref;
        }
        $contact = $deal->contact_id ? Contact::find($deal->contact_id) : null;
        if (! $contact || ! $contact->erp_code) {
            throw new \RuntimeException('Contact has no ERP customer code (sync customers first)');
        }
        $lines = [];
        foreach ($deal->items()->get() as $i) {
            $code = $i->product_id ? Product::whereKey($i->product_id)->value('sku') : null;
            if ($code) {
                $lines[] = ['ItemCode' => $code, 'Quantity' => (float) $i->quantity, 'UnitPrice' => (float) $i->unit_price, 'DiscountPercent' => (float) $i->discount_pct];
            }
        }
        if (! $lines) {
            throw new \RuntimeException('Deal has no items linked to ERP products');
        }
        $res = $this->http($sid)->post($this->url('Orders'), [
            'CardCode' => $contact->erp_code, 'DocDueDate' => now()->addDays(7)->toDateString(), 'Comments' => 'SAMA deal #' . $deal->id . ' ' . $deal->title, 'DocumentLines' => $lines,
        ]);
        if (! $res->successful()) {
            throw new \RuntimeException('SAP order failed: ' . ($res->json('error.message.value') ?: 'HTTP ' . $res->status()));
        }
        $ref = (string) ($res->json('DocNum') ?? $res->json('DocEntry'));
        $deal->forceFill(['erp_order_ref' => $ref, 'erp_error' => null])->saveQuietly();

        return $ref;
    }

    public function logout(string $sid): void
    {
        try {
            $this->http($sid)->post($this->url('Logout'));
        } catch (\Throwable) {
        }
    }
}
