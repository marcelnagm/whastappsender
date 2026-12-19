<?php

namespace Tests\Feature;

use App\Models\CatalogSetting;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Order;
use App\Models\Pipeline;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\Bus;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

class CatalogTest extends TestCase
{
    use CreatesTestSchema;

    private User $owner;
    private Product $a;
    private Product $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTestSchema();
        $this->owner = User::create(['name' => 'Acme', 'email' => 'o@t.dev', 'username' => 'o', 'password' => 'x'])->fresh();
        $this->owner->forceFill(['role' => 'admin'])->save();
        $this->a = Product::create(['user_id' => $this->owner->id, 'name' => 'Widget', 'price' => 10, 'active' => true, 'stock' => 5, 'description' => 'Nice']);
        $this->b = Product::create(['user_id' => $this->owner->id, 'name' => 'Gadget', 'price' => 25.5, 'active' => true]);
        Product::create(['user_id' => $this->owner->id, 'name' => 'Hidden', 'price' => 1, 'active' => false]);
        Product::create(['user_id' => $this->owner->id, 'name' => 'SoldOut', 'price' => 1, 'active' => true, 'stock' => 0]);
    }

    private function enable(array $extra = []): CatalogSetting
    {
        $s = CatalogSetting::for($this->owner->id);
        $s->fill(['enabled' => true, 'title' => 'Shop'] + $extra)->save();

        return $s;
    }

    public function test_disabled_catalog_is_a_404_and_enabled_lists_only_sellable_products(): void
    {
        $s = CatalogSetting::for($this->owner->id);
        $s->save();
        $this->get("/s/{$s->slug}")->assertNotFound();
        $this->enable();
        $r = $this->get("/s/{$s->slug}")->assertOk();
        $r->assertSee('Widget')->assertSee('Gadget')->assertDontSee('Hidden')->assertDontSee('SoldOut');
        $this->assertStringContainsString('noindex', $r->headers->get('X-Robots-Tag'));
    }

    public function test_checkout_creates_contact_deal_items_proposal_order_and_decrements_stock(): void
    {
        Bus::fake();
        $s = $this->enable();
        Pipeline::query()->count(); // default pipeline is created on demand
        $res = $this->post("/s/{$s->slug}", ['name' => 'Maria', 'phone' => '+55 95 99999-0001', 'items' => [$this->a->id => 2, $this->b->id => 1]])->assertRedirect();
        $o = Order::first();
        $this->assertSame(1, $o->number);
        $this->assertEquals(45.5, (float) $o->total);
        $this->assertSame('5595999990001', $o->customer_phone);
        $deal = Deal::find($o->deal_id);
        $this->assertSame('catalog', $deal->source);
        $this->assertSame(2, $deal->items()->count());
        $this->assertEquals(45.5, (float) $deal->fresh()->value);
        $this->assertNotNull($o->proposal_id);
        $this->assertEquals(3, (float) $this->a->fresh()->stock);
        $this->assertSame(1, Contact::where('user_id', $this->owner->id)->count());
        $res->assertRedirect(route('catalog.thanks', [$s->slug, $o->token]));
        $this->get("/s/{$s->slug}/thanks/{$o->token}")->assertOk()->assertSee('45.50');
        $this->get("/s/{$s->slug}/thanks/" . str_repeat('a', 40))->assertNotFound();

        // same phone again reuses the contact
        $this->post("/s/{$s->slug}", ['name' => 'Maria', 'phone' => '5595999990001', 'items' => [$this->b->id => 1]])->assertRedirect();
        $this->assertSame(1, Contact::where('user_id', $this->owner->id)->count());
        $this->assertSame(2, Order::max('number'));
    }

    public function test_stock_minimum_and_required_fields_are_enforced(): void
    {
        $s = $this->enable(['min_order' => 50, 'ask_address' => true]);
        $base = ['name' => 'Ana', 'phone' => '5595999990002', 'address' => 'Rua 1'];
        $this->post("/s/{$s->slug}", $base + ['items' => [$this->b->id => 1]])->assertSessionHasErrors();       // below minimum 50
        $this->post("/s/{$s->slug}", $base + ['items' => [$this->a->id => 6]])->assertSessionHasErrors();       // only 5 in stock
        $this->post("/s/{$s->slug}", ['name' => 'Ana', 'phone' => '5595999990002', 'items' => [$this->b->id => 3]])->assertSessionHasErrors('address');
        $this->post("/s/{$s->slug}", $base + ['items' => [999 => 1]])->assertSessionHasErrors();
        $this->assertSame(0, Order::count());
        $this->post("/s/{$s->slug}", $base + ['items' => [$this->b->id => 3]])->assertRedirect();
        $this->assertSame('Rua 1', Order::first()->address);
    }

    public function test_personal_link_applies_the_price_list_and_rejects_forged_links(): void
    {
        Sanctum::actingAs($this->owner);
        $this->putJson('/api/v1/catalog', ['enabled' => true, 'title' => 'Shop'])->assertOk();
        $c = Contact::create(['user_id' => $this->owner->id, 'name' => 'Vip', 'contact' => '5595999990003', 'status' => 'ativo']);
        $list = \App\Models\PriceList::create(['user_id' => $this->owner->id, 'name' => 'VIP', 'discount_pct' => 10]);
        $c->forceFill(['price_list_id' => $list->id])->save();
        $url = $this->postJson('/api/v1/catalog/link', ['contact_id' => $c->id])->assertOk()->json('data.url');
        $this->assertStringContainsString('?c=', $url);
        $page = $this->get($url)->assertOk();
        $page->assertSee('5595999990003');
        $this->get(explode('?', $url)[0] . '?c=forged')->assertOk()->assertDontSee('5595999990003');

        parse_str(parse_url($url, PHP_URL_QUERY), $q);
        $slug = basename(parse_url($url, PHP_URL_PATH));
        $this->post("/s/{$slug}", ['name' => 'Vip', 'phone' => '5595999990003', 'c' => $q['c'], 'items' => [$this->b->id => 2]])->assertRedirect();
        $this->assertEquals(45.9, (float) Order::first()->total); // 25.5 * 2 less 10%
        $this->assertSame($c->id, Order::first()->contact_id);
    }

    public function test_api_orders_status_paid_wins_the_deal_and_mcp_tools_exist(): void
    {
        $s = $this->enable();
        $this->post("/s/{$s->slug}", ['name' => 'Maria', 'phone' => '5595999990001', 'items' => [$this->b->id => 1]])->assertRedirect();
        Sanctum::actingAs($this->owner);
        $o = Order::first();
        $this->getJson('/api/v1/catalog/orders?status=new')->assertOk()->assertJsonCount(1, 'data.orders');
        $this->putJson("/api/v1/catalog/orders/{$o->id}", ['status' => 'bogus'])->assertStatus(422);
        $this->putJson("/api/v1/catalog/orders/{$o->id}", ['status' => 'paid'])->assertOk()->assertJsonPath('data.status', 'paid');
        $this->assertSame('won', Deal::find($o->deal_id)->status);
        $this->assertNotNull($o->fresh()->paid_at);
        $names = collect(\App\Services\Api\ToolRegistry::definitions(true))->pluck('function.name');
        foreach (['get_catalog_settings', 'update_catalog_settings', 'create_catalog_link', 'list_orders', 'update_order'] as $t) {
            $this->assertTrue($names->contains($t), $t);
        }
    }

    public function test_owner_screens_render_and_event_is_a_webhook_event(): void
    {
        $this->enable();
        $this->actingAs($this->owner)->get('/sales-ops/orders')->assertOk()->assertSee('Shop');
        $this->actingAs($this->owner)->post('/sales-ops/do/catalog.update', ['title' => 'My shop', 'enabled' => 1, 'ask_address' => 0, 'min_order' => 0])->assertSessionHas('success');
        $this->assertSame('My shop', CatalogSetting::first()->title);
        $this->actingAs($this->owner)->get('/pipeline/products')->assertOk();
        $this->assertContains('order.created', \App\Services\Webhooks\OutboundWebhooks::EVENTS);
    }
}
