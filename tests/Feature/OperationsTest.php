<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\DealItem;
use App\Models\Product;
use App\Models\Task;
use App\Models\User;
use App\Services\Contacts\Assets;
use App\Services\Pipeline\SalesPipeline;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

class OperationsTest extends TestCase
{
    use CreatesTestSchema;

    private User $owner;
    private Contact $ana;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTestSchema();
        Redis::spy();
        Queue::fake();
        Cache::flush();
        $this->owner = User::create(['name' => 'Dono', 'email' => 'd@t.dev', 'username' => 'd', 'password' => 'x', 'role' => 'admin'])->fresh();
        $this->ana = Contact::create(['user_id' => $this->owner->id, 'name' => 'Ana', 'contact' => '5595999990000']);
        Sanctum::actingAs($this->owner);
    }

    public function test_required_fields_stock_and_points_follow_the_deal(): void
    {
        $sales = app(SalesPipeline::class);
        $pipeline = $sales->defaultFor($this->owner);
        $open = $pipeline->stages()->where('kind', 'open')->first();
        $won = $pipeline->stages()->where('kind', 'won')->first();
        $p = Product::create(['user_id' => $this->owner->id, 'name' => 'Kit', 'price' => 50, 'stock' => 10, 'active' => true]);
        $deal = \App\Models\Deal::create(['user_id' => $this->owner->id, 'pipeline_id' => $pipeline->id, 'stage_id' => $open->id, 'title' => 'D', 'value' => 100, 'status' => 'open', 'contact_id' => $this->ana->id]);
        DealItem::create(['user_id' => $this->owner->id, 'deal_id' => $deal->id, 'product_id' => $p->id, 'name' => 'Kit', 'unit_price' => 50, 'quantity' => 2]);
        $this->putJson('/api/v1/loyalty', ['enabled' => true, 'points_per_unit' => 1])->assertOk();
        $this->putJson("/api/v1/pipeline-stages/{$won->id}/required-fields", ['fields' => ['expected_close_date']])->assertOk();
        try {
            $sales->move($deal->fresh(), $won->fresh());
            $this->fail('moved without the required field');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }
        $deal->update(['expected_close_date' => now()]);
        $sales->move($deal->fresh(), $won->fresh());
        $this->assertEquals(8, $p->fresh()->stock);
        $this->getJson('/api/v1/loyalty')->assertJsonPath('data.balances.0.points', 100);
        $this->postJson('/api/v1/loyalty/redeem', ['contact' => '999990000', 'points' => 101])->assertStatus(422);

        $sales->move($deal->fresh(), $open);
        $this->assertEquals(10, $p->fresh()->stock);
        $this->getJson('/api/v1/loyalty')->assertJsonPath('data.balances.0.points', 0);
    }

    public function test_assets_expenses_and_screens(): void
    {
        $this->postJson('/api/v1/tools/call', ['name' => 'save_asset', 'arguments' => ['contact' => (string) $this->ana->id, 'name' => 'Bomba', 'warranty_until' => now()->addDays(10)->toDateString()]])->assertSuccessful();
        $this->assertSame(1, app(Assets::class)->warnExpiring());
        $this->assertSame(0, app(Assets::class)->warnExpiring());
        $this->assertSame(1, Task::count());

        $id = $this->postJson('/api/v1/expenses', ['category' => 'meals', 'amount' => 30, 'spent_on' => now()->toDateString()])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/expenses/{$id}/decide", ['approve' => true])->assertJsonPath('data.status', 'approved');
        $this->postJson("/api/v1/expenses/{$id}/decide", ['approve' => false])->assertStatus(422);

        $this->actingAs($this->owner);
        app(SalesPipeline::class)->defaultFor($this->owner);
        foreach (['/stock', '/assets', '/loyalty', '/expenses', '/pipeline'] as $url) {
            $this->get($url)->assertOk();
        }
    }
}
