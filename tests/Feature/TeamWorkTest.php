<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

class TeamWorkTest extends TestCase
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
        $this->owner = User::create(['name' => 'Dono', 'email' => 'd@t.dev', 'username' => 'd', 'password' => 'x', 'role' => 'admin'])->fresh();
        Sanctum::actingAs($this->owner);
    }

    private function tool(string $name, array $args = [])
    {
        return $this->postJson('/api/v1/tools/call', ['name' => $name, 'arguments' => $args])->assertSuccessful();
    }

    public function test_orders_time_and_purchases(): void
    {
        $c = Contact::create(['user_id' => $this->owner->id, 'name' => 'Ana', 'contact' => '5595999990000']);
        $this->tool('create_work_order', ['contact' => (string) $c->id, 'title' => 'Instalar']);
        $id = \App\Models\WorkOrder::first()->id;
        $this->tool('update_work_order', ['order_id' => $id, 'status' => 'done', 'price' => 80]);
        $this->assertNotNull(\App\Models\WorkOrder::first()->done_at);

        $this->postJson('/api/v1/time-entries', ['minutes' => 90, 'worked_on' => now()->toDateString()])->assertCreated();
        $this->getJson('/api/v1/time-entries')->assertJsonPath('data.total_minutes', 90);

        $p = Product::create(['user_id' => $this->owner->id, 'name' => 'Kit', 'price' => 1, 'stock' => 1, 'active' => true]);
        $s = $this->postJson('/api/v1/suppliers', ['name' => 'F'])->assertCreated()->json('data.id');
        $o = $this->postJson('/api/v1/purchase-orders', ['supplier_id' => $s, 'items' => [['product_id' => $p->id, 'qty' => 5, 'cost' => 2]]])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/purchase-orders/{$o}/receive")->assertOk();
        $this->postJson("/api/v1/purchase-orders/{$o}/receive")->assertStatus(422);
        $this->assertEquals(6, $p->fresh()->stock);
    }

    public function test_playbooks_announcements_and_screens(): void
    {
        $this->tool('save_playbook', ['title' => 'Preço', 'content' => 'Valor antes de desconto.']);
        $id = $this->postJson('/api/v1/announcements', ['title' => 'Meta', 'body' => 'Nova meta'])->assertCreated()->json('data.id');
        $this->tool('mark_announcement_read', ['announcement_id' => $id]);
        $this->getJson('/api/v1/announcements')->assertJsonPath('data.announcements.0.read', true);

        $this->actingAs($this->owner);
        foreach (['/work-orders', '/time', '/purchasing', '/playbooks', '/announcements'] as $u) {
            $this->get($u)->assertOk();
        }
    }
}
