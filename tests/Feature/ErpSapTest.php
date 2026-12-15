<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Deal;
use App\Models\DealItem;
use App\Models\ErpConnection;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

class ErpSapTest extends TestCase
{
    use CreatesTestSchema;

    private User $owner;
    private array $conn = ['base_url' => 'https://sap.example.test:50000', 'company_db' => 'SBODEMO', 'username' => 'manager', 'password' => 'secret'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTestSchema();
        $this->owner = User::create(['name' => 'Acme', 'email' => 'o@t.dev', 'username' => 'o', 'password' => 'x'])->fresh();
        $this->owner->forceFill(['role' => 'admin'])->save();
        Sanctum::actingAs($this->owner);
    }

    private function fakeSap(): void
    {
        Http::fake([
            '*/Login' => Http::response(['SessionId' => 'sess-1']),
            '*/Logout' => Http::response('', 204),
            '*Items*' => Http::response(['value' => [
                ['ItemCode' => 'A100', 'ItemName' => 'Widget', 'SalesUnit' => 'un', 'QuantityOnStock' => 12, 'Valid' => 'tYES', 'ItemPrices' => [['PriceList' => 1, 'Price' => 9.5]]],
                ['ItemCode' => 'B200', 'ItemName' => 'Old', 'Valid' => 'tNO', 'ItemPrices' => []],
            ]]),
            '*BusinessPartners*' => Http::response(['value' => [
                ['CardCode' => 'C001', 'CardName' => 'Ana', 'Cellular' => '+55 95 99999-0001', 'EmailAddress' => 'a@x.dev'],
                ['CardCode' => 'C002', 'CardName' => 'No phone'],
            ]]),
            '*/Orders' => Http::response(['DocNum' => 777, 'DocEntry' => 5], 201),
        ]);
    }

    public function test_connect_and_sync_items_customers_and_orders(): void
    {
        $this->fakeSap();
        $this->postJson('/api/v1/erp/connect', $this->conn)->assertOk();
        $this->assertArrayNotHasKey('password', $this->getJson('/api/v1/erp')->json('data.connection') ?? $this->getJson('/api/v1/erp')->json('connection') ?? []);

        $existing = Contact::create(['user_id' => $this->owner->id, 'name' => 'Ana local', 'contact' => '5595999990001']);
        $p = Product::create(['user_id' => $this->owner->id, 'name' => 'Widget', 'sku' => 'A100', 'price' => 1]);
        $deal = Deal::create(['user_id' => $this->owner->id, 'pipeline_id' => 1, 'stage_id' => 1, 'title' => 'Big', 'value' => 95, 'status' => 'won', 'contact_id' => $existing->id]);
        DealItem::create(['user_id' => $this->owner->id, 'deal_id' => $deal->id, 'product_id' => $p->id, 'name' => 'Widget', 'unit_price' => 9.5, 'quantity' => 10]);

        $r = $this->postJson('/api/v1/erp/sync')->assertOk();
        $this->assertEquals(2, $r->json('data.products') ?? $r->json('products'));

        $this->assertEquals(9.5, (float) $p->fresh()->price);
        $this->assertEquals(12, (float) $p->fresh()->stock);
        $this->assertFalse((bool) Product::where('sku', 'B200')->first()->active);
        $this->assertSame('C001', $existing->fresh()->erp_code);
        $this->assertSame('777', $deal->fresh()->erp_order_ref);

        // idempotent: second sync does not create another order
        $this->postJson('/api/v1/erp/sync')->assertOk();
        Http::assertSentCount(count(Http::recorded()));
        $orders = collect(Http::recorded())->filter(fn ($x) => str_ends_with($x[0]->url(), '/Orders'))->count();
        $this->assertSame(1, $orders);
    }

    public function test_bad_credentials_mark_error(): void
    {
        Http::fake(['*/Login' => Http::response(['error' => ['message' => ['value' => 'Invalid password']]], 401)]);
        $this->postJson('/api/v1/erp/connect', $this->conn)->assertStatus(422);
        $this->assertSame('error', ErpConnection::first()->status);
    }

    public function test_push_without_customer_code_records_error(): void
    {
        $this->fakeSap();
        $this->postJson('/api/v1/erp/connect', $this->conn)->assertOk();
        $deal = Deal::create(['user_id' => $this->owner->id, 'pipeline_id' => 1, 'stage_id' => 1, 'title' => 'X', 'value' => 5, 'status' => 'won']);
        $this->postJson("/api/v1/erp/deals/{$deal->id}/push")->assertStatus(502);
        $this->assertNotEmpty($deal->fresh()->erp_error);
    }

    public function test_mcp_tools_registered_and_command_runs(): void
    {
        $names = collect(\App\Services\Api\ToolRegistry::definitions(true))->pluck('function.name');
        foreach (['get_erp_connection', 'connect_erp', 'disconnect_erp', 'sync_erp', 'push_deal_to_erp'] as $t) {
            $this->assertTrue($names->contains($t), $t);
        }
        $this->fakeSap();
        $this->postJson('/api/v1/erp/connect', $this->conn)->assertOk();
        $this->artisan('erp:sync')->assertExitCode(0);
        $this->assertNotNull(ErpConnection::first()->last_sync_at);
        $this->deleteJson('/api/v1/erp')->assertOk();
        $this->assertSame(0, ErpConnection::count());
    }
}
