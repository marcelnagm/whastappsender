<?php

namespace Tests\Feature;

use App\Models\Deal;
use App\Models\Pipeline;
use App\Models\PipelineStage;
use App\Models\User;
use App\Services\Currency\Fx;
use App\Services\Pipeline\SalesPipeline;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

/** Multi-currency: base currency, dated rates, foreign-currency deals, revaluation, REST/MCP and the tab. */
class MultiCurrencyTest extends TestCase
{
    use CreatesTestSchema;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTestSchema();
        Redis::spy();
        Queue::fake();
        Cache::flush();
        Carbon::setTestNow('2026-12-21 10:00:00');
        $this->owner = User::create(['name' => 'Dono', 'email' => 'fx@t.dev', 'username' => 'fx', 'password' => 'x', 'role' => 'admin'])->fresh();
        Sanctum::actingAs($this->owner);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function deal(float $value = 0): Deal
    {
        $p = app(SalesPipeline::class)->defaultFor($this->owner);

        return app(SalesPipeline::class)->open($p, ['title' => 'D', 'value' => $value]);
    }

    public function test_base_and_rates_validation(): void
    {
        $this->assertSame('BRL', app(Fx::class)->base($this->owner->id));
        $this->putJson('/api/v1/currencies/base', ['base' => 'usd'])->assertOk()->assertJsonPath('data.base', 'USD');
        $this->putJson('/api/v1/currencies/base', ['base' => 'US'])->assertStatus(422);
        $this->postJson('/api/v1/currencies/rates', ['currency' => 'USD', 'rate' => 1])->assertStatus(422); // base
        $this->postJson('/api/v1/currencies/rates', ['currency' => 'EUR', 'rate' => 0])->assertStatus(422);
        $this->postJson('/api/v1/currencies/rates', ['currency' => 'E1R', 'rate' => 1.1])->assertStatus(422);
        $this->postJson('/api/v1/currencies/rates', ['currency' => 'eur', 'rate' => 1.1])->assertCreated()->assertJsonPath('data.rates.0.currency', 'EUR');
    }

    public function test_rate_by_date_and_convert(): void
    {
        $fx = app(Fx::class);
        $fx->setRate($this->owner->id, 'USD', 5.0, '2026-12-01');
        $fx->setRate($this->owner->id, 'USD', 5.5, '2026-12-15');
        $fx->setRate($this->owner->id, 'EUR', 6.0, '2026-12-20');
        $this->assertSame(5.0, $fx->rateOn($this->owner->id, 'USD', '2026-12-10'));
        $this->assertSame(5.5, $fx->rateOn($this->owner->id, 'USD'));
        $this->assertNull($fx->rateOn($this->owner->id, 'USD', '2026-11-01'));
        $this->getJson('/api/v1/currencies/convert?amount=100&from=USD')->assertOk()->assertJsonPath('data.result', 550);
        $this->getJson('/api/v1/currencies/convert?amount=110&from=USD&to=EUR')->assertOk()->assertJsonPath('data.result', 100.83);
        $this->getJson('/api/v1/currencies/convert?amount=1&from=JPY')->assertStatus(422);
        $this->getJson('/api/v1/currencies/rates/usd')->assertOk()->assertJsonCount(2, 'data.history');
        $fx->setRate($this->owner->id, 'USD', 5.6, '2026-12-15'); // same day replaces
        $this->assertSame(5.6, $fx->rateOn($this->owner->id, 'USD'));
    }

    public function test_deal_in_foreign_currency_keeps_value_in_base(): void
    {
        $d = $this->deal();
        $this->putJson("/api/v1/deals/{$d->id}/currency", ['currency' => 'USD', 'amount' => 1000])->assertStatus(422); // no rate
        app(Fx::class)->setRate($this->owner->id, 'USD', 5.0);
        $this->putJson("/api/v1/deals/{$d->id}/currency", ['currency' => 'USD', 'amount' => 1000])->assertOk()->assertJsonPath('data.value', fn ($v) => (float) $v === 5000.0);
        $d->refresh();
        $this->assertSame('USD', $d->currency);
        $this->assertEquals(1000, $d->original_value);
        $this->putJson("/api/v1/deals/{$d->id}/currency", ['amount' => 300])->assertOk();
        $d->refresh();
        $this->assertNull($d->currency);
        $this->assertEquals(300, $d->value);
    }

    public function test_revalue_open_only_and_close_fixes_rate(): void
    {
        $fx = app(Fx::class);
        $fx->setRate($this->owner->id, 'USD', 5.0, '2026-12-01');
        $a = $this->deal();
        $b = $this->deal();
        $fx->applyToDeal($a, 'USD', 100);
        $fx->applyToDeal($b, 'USD', 200);
        $fx->setRate($this->owner->id, 'USD', 6.0, '2026-12-20');
        $won = PipelineStage::where('pipeline_id', $a->pipeline_id)->where('kind', 'won')->first();
        app(SalesPipeline::class)->move($b, $won);
        $b->refresh();
        $this->assertEquals(1200, $b->value); // closed at the day's rate (6.0)
        $this->postJson('/api/v1/currencies/revalue')->assertOk()->assertJsonPath('data.revalued', 1);
        $this->assertEquals(600, $a->fresh()->value);
        Carbon::setTestNow('2026-12-25 10:00:00');
        $fx->setRate($this->owner->id, 'USD', 9.0, '2026-12-24');
        $this->postJson('/api/v1/currencies/revalue')->assertOk();
        $this->assertEquals(1200, $b->fresh()->value); // won stays
        $this->assertEquals(900, $a->fresh()->value);
        $this->getJson('/api/v1/currencies')->assertOk()->assertJsonPath('data.open_by_currency.0.in_base', 900);
    }

    public function test_deal_with_items_cannot_change_currency(): void
    {
        app(Fx::class)->setRate($this->owner->id, 'USD', 5.0);
        $d = $this->deal();
        \Illuminate\Support\Facades\DB::table('deal_items')->insert(['user_id' => $this->owner->id, 'deal_id' => $d->id, 'name' => 'X', 'quantity' => 1, 'unit_price' => 10, 'discount_pct' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $this->putJson("/api/v1/deals/{$d->id}/currency", ['currency' => 'USD', 'amount' => 10])->assertStatus(422);
    }

    public function test_cross_account_and_permissions_and_mcp(): void
    {
        $other = User::create(['name' => 'O', 'email' => 'o@t.dev', 'username' => 'o', 'password' => 'x', 'role' => 'admin'])->fresh();
        $od = app(SalesPipeline::class)->open(app(SalesPipeline::class)->defaultFor($other), ['title' => 'Z', 'value' => 1]);
        $this->putJson("/api/v1/deals/{$od->id}/currency", ['amount' => 5])->assertStatus(404);
        $this->postJson('/api/v1/tools/call', ['name' => 'set_exchange_rate', 'arguments' => ['currency' => 'USD', 'rate' => 5]])->assertSuccessful();
        $this->postJson('/api/v1/tools/call', ['name' => 'convert_currency', 'arguments' => ['amount' => 2, 'from' => 'USD']])->assertSuccessful()->assertSee('10');
        $this->postJson('/api/v1/tools/call', ['name' => 'get_currency_settings', 'arguments' => []])->assertSuccessful();
        $agent = User::create(['name' => 'Ag', 'email' => 'ag@t.dev', 'username' => 'ag', 'password' => 'x', 'role' => 'user'])->fresh();
        $agent->forceFill(['parent_user_id' => $this->owner->id, 'team_role' => 'agent', 'active' => true])->save();
        Sanctum::actingAs($agent->fresh());
        $this->getJson('/api/v1/currencies')->assertOk();
        $this->postJson('/api/v1/currencies/rates', ['currency' => 'EUR', 'rate' => 6])->assertStatus(403);
        $this->putJson('/api/v1/currencies/base', ['base' => 'EUR'])->assertStatus(403);
    }

    public function test_web_deal_form_and_tab(): void
    {
        app(Fx::class)->setRate($this->owner->id, 'USD', 5.0);
        $p = app(SalesPipeline::class)->defaultFor($this->owner);
        $this->actingAs($this->owner)->post(route("pipeline.deals.store", $p->id), ['title' => 'Intl', 'value' => 100, 'currency' => 'USD'])->assertRedirect();
        $d = Deal::where('title', 'Intl')->first();
        $this->assertSame('USD', $d->currency);
        $this->assertEquals(500, $d->value);
        $this->actingAs($this->owner)->post(route("pipeline.deals.store", $p->id), ['title' => 'NoRate', 'value' => 1, 'currency' => 'JPY'])->assertSessionHasErrors('currency');
        $this->assertNull(Deal::where('title', 'NoRate')->first());
        $this->actingAs($this->owner)->get('/sales-ops/currencies')->assertOk()->assertSee('USD');
        $this->actingAs($this->owner)->get("/pipeline?pipeline={$p->id}")->assertOk();
    }
}
