<?php

namespace Tests\Feature;

use App\Models\CatalogSetting;
use App\Models\Contact;
use App\Models\Coupon;
use App\Models\Deal;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\Pipeline\DealItems;
use App\Services\Pipeline\SalesPipeline;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

/** Discount coupons: rules, catalog checkout, deals, REST/MCP and the tab. */
class CouponTest extends TestCase
{
    use CreatesTestSchema;

    private User $owner;
    private Product $prod;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTestSchema();
        Redis::spy();
        Queue::fake();
        Cache::flush();
        Carbon::setTestNow('2026-12-20 12:00:00');
        $this->owner = User::create(['name' => 'Loja', 'email' => 'd@t.dev', 'username' => 'd', 'password' => 'x', 'role' => 'admin'])->fresh();
        $this->prod = Product::create(['user_id' => $this->owner->id, 'name' => 'Plano', 'price' => 100, 'active' => true]);
        Sanctum::actingAs($this->owner);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function coupon(array $x = []): array
    {
        return $this->postJson('/api/v1/coupons', $x + ['code' => 'ola10', 'type' => 'percent', 'value' => 10])->assertCreated()->json('data');
    }

    public function test_crud_normalises_code_and_blocks_duplicates_and_bad_values(): void
    {
        $c = $this->coupon();
        $this->assertSame('OLA10', $c['code']);
        $this->postJson('/api/v1/coupons', ['code' => 'OLA-10!'.'', 'type' => 'percent', 'value' => 5])->assertCreated(); // different after cleaning
        $this->postJson('/api/v1/coupons', ['code' => 'ola10', 'type' => 'percent', 'value' => 5])->assertStatus(422);
        $this->postJson('/api/v1/coupons', ['code' => 'big', 'type' => 'percent', 'value' => 150])->assertStatus(422);
        $this->putJson('/api/v1/coupons/' . $c['id'], ['value' => 20])->assertOk()->assertJsonPath('data.value', 20);
        $this->deleteJson('/api/v1/coupons/' . $c['id'])->assertOk();
        $this->assertSame(1, Coupon::count());
    }

    public function test_check_enforces_dates_minimum_uses_and_customer_limit(): void
    {
        $this->coupon(['code' => 'MIN', 'type' => 'fixed', 'value' => 30, 'min_total' => 200]);
        $this->postJson('/api/v1/coupons/check', ['code' => 'min', 'total' => 100])->assertStatus(422);
        $this->postJson('/api/v1/coupons/check', ['code' => 'min', 'total' => 250])->assertOk()->assertJsonPath('data.discount', 30)->assertJsonPath('data.total_after', 220);
        $this->coupon(['code' => 'FUTURE', 'starts_at' => '2027-01-01']);
        $this->postJson('/api/v1/coupons/check', ['code' => 'future', 'total' => 100])->assertStatus(422);
        $this->coupon(['code' => 'OLD', 'ends_at' => '2026-12-01']);
        $this->postJson('/api/v1/coupons/check', ['code' => 'old', 'total' => 100])->assertStatus(422);
        $this->coupon(['code' => 'ONE', 'max_uses' => 1]);
        Coupon::where('code', 'ONE')->update(['used_count' => 1]);
        $this->postJson('/api/v1/coupons/check', ['code' => 'one', 'total' => 100])->assertStatus(422);
        $this->postJson('/api/v1/coupons/check', ['code' => 'nope', 'total' => 100])->assertStatus(422)->assertJsonPath('message', 'This coupon is not valid.');
        $this->putJson('/api/v1/coupons/' . Coupon::where('code', 'MIN')->value('id'), ['active' => false])->assertOk();
        $this->postJson('/api/v1/coupons/check', ['code' => 'min', 'total' => 250])->assertStatus(422);
    }

    private function order(string $coupon, string $phone = '95999990002'): \Illuminate\Testing\TestResponse
    {
        $cfg = CatalogSetting::for($this->owner->id);
        $cfg->fill(['enabled' => true, 'title' => 'Loja'])->save();
        auth()->forgetGuards();

        return $this->post('/s/' . $cfg->slug, ['name' => 'Bruno', 'phone' => $phone, 'items' => [$this->prod->id => 2], 'coupon' => $coupon]);
    }

    public function test_catalog_order_gets_the_discount_everywhere_and_uses_are_counted_once_per_customer(): void
    {
        $c = $this->coupon(['code' => 'BEMVINDO', 'type' => 'percent', 'value' => 10]);
        $this->order('bemvindo')->assertRedirect();
        $o = Order::first();
        $this->assertSame(180.0, (float) $o->total);
        $this->assertSame(20.0, (float) $o->discount);
        $this->assertSame('BEMVINDO', $o->coupon_code);
        $this->assertSame(180.0, (float) Deal::first()->value);
        $this->assertSame(1, Coupon::find($c['id'])->used_count);
        $this->assertSame(20.0, (float) DB::table('coupon_redemptions')->value('amount'));

        $this->order('bemvindo')->assertSessionHasErrors('items'); // same customer, limit 1
        $this->assertSame(1, Order::count());
        $this->assertSame(1, Coupon::find($c['id'])->used_count);
    }

    public function test_fixed_coupon_and_unknown_code_leaves_no_order(): void
    {
        $this->coupon(['code' => 'DEZ', 'type' => 'fixed', 'value' => 10]);
        $this->order('dez', '95999990003')->assertRedirect();
        $this->assertSame(190.0, (float) Order::first()->total);
        $this->order('xxxx', '95999990004')->assertSessionHasErrors('items');
        $this->assertSame(1, Order::count());
        $this->assertSame(1, Contact::count(), 'a refused coupon rolls the contact back too');
    }

    public function test_apply_to_a_deal_once(): void
    {
        $this->coupon(['code' => 'VIP', 'type' => 'percent', 'value' => 25]);
        $pipe = app(SalesPipeline::class);
        $contact = Contact::create(['user_id' => $this->owner->id, 'name' => 'Ana', 'contact' => '5595999990001']);
        $deal = $pipe->open($pipe->defaultFor($this->owner), ['title' => 'Venda', 'contact_id' => $contact->id]);
        $this->postJson("/api/v1/deals/{$deal->id}/coupon", ['code' => 'vip'])->assertStatus(422); // no items yet
        app(DealItems::class)->add($deal, ['product_id' => $this->prod->id, 'quantity' => 2, 'unit_price' => 100]);
        $this->postJson("/api/v1/deals/{$deal->id}/coupon", ['code' => 'vip'])->assertOk()->assertJsonPath('data.discount', 50)->assertJsonPath('data.total', 150);
        $this->assertSame(150.0, (float) $deal->fresh()->value);
        $this->postJson("/api/v1/deals/{$deal->id}/coupon", ['code' => 'vip'])->assertStatus(422);
        $other = User::create(['name' => 'O', 'email' => 'o@t.dev', 'username' => 'o', 'password' => 'x', 'role' => 'admin']);
        $od = Deal::create(['user_id' => $other->id, 'pipeline_id' => 1, 'stage_id' => 1, 'title' => 'x', 'value' => 1, 'status' => 'open']);
        $this->postJson("/api/v1/deals/{$od->id}/coupon", ['code' => 'vip'])->assertNotFound();
    }

    public function test_mcp_tools_permissions_and_tab(): void
    {
        $this->postJson('/api/v1/tools/call', ['name' => 'create_coupon', 'arguments' => ['code' => 'mcp5', 'type' => 'percent', 'value' => 5]])->assertSuccessful();
        $this->postJson('/api/v1/tools/call', ['name' => 'check_coupon', 'arguments' => ['code' => 'mcp5', 'total' => 100]])->assertSuccessful();
        $this->assertSame('automations', \App\Services\Team\TeamRoles::requiredForTool('create_coupon'));
        $this->assertSame('deals', \App\Services\Team\TeamRoles::requiredForTool('apply_coupon_to_deal'));
        $this->actingAs($this->owner)->get('/sales-ops/coupons')->assertOk()->assertSee('MCP5');
        $this->post('/sales-ops/do/coupon.create', ['code' => 'tela', 'type' => 'fixed', 'value' => 5])->assertRedirect();
        $id = Coupon::where('code', 'TELA')->value('id');
        $this->post('/sales-ops/do/coupon.update', ['coupon' => $id, 'active' => 0])->assertRedirect();
        $this->assertFalse(Coupon::find($id)->active);
        $this->post('/sales-ops/do/coupon.delete', ['coupon' => $id])->assertRedirect();
        $this->assertNull(Coupon::find($id));
    }
}
