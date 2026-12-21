<?php

namespace Tests\Feature;

use App\Jobs\GenerateCampaignItemJobsJob;
use App\Models\AbTest;
use App\Models\Campaign;
use App\Models\CampaignItem;
use App\Models\Chat;
use App\Models\ChatMessage;
use App\Models\Contact;
use App\Models\User;
use App\Services\Campaigns\AbTests;
use App\Services\Campaigns\CampaignAudience;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

/** A/B tests of campaign messages: split, isolation of slices, results, significance, winner to the rest, REST/MCP. */
class AbTestTest extends TestCase
{
    use CreatesTestSchema;

    private User $owner;
    private array $items = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTestSchema();
        Redis::spy();
        Queue::fake();
        Cache::flush();
        Carbon::setTestNow('2026-12-21 10:00:00');
        $this->owner = User::create(['name' => 'Dono', 'email' => 'ab@t.dev', 'username' => 'ab', 'password' => 'x', 'role' => 'admin'])->fresh();
        Sanctum::actingAs($this->owner);
        $camp = Campaign::create(['name' => 'C', 'user_id' => $this->owner->id]);
        foreach (['A', 'B'] as $n) {
            $this->items[$n] = CampaignItem::create(['name' => "Msg $n", 'text' => "Text $n", 'user_id' => $this->owner->id, 'campaign_id' => $camp->id]);
        }
        for ($i = 1; $i <= 100; $i++) {
            Contact::create(['user_id' => $this->owner->id, 'contact' => '55119999' . str_pad((string) $i, 5, '0', STR_PAD_LEFT), 'name' => "C$i", 'status' => 'ativo']);
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function make(array $over = []): AbTest
    {
        return app(AbTests::class)->create($this->owner, $over + ['name' => 'Teste', 'variants' => [$this->items['A']->id, $this->items['B']->id], 'sample_pct' => 40]);
    }

    public function test_validation(): void
    {
        $other = User::create(['name' => 'O', 'email' => 'o@t.dev', 'username' => 'o', 'password' => 'x', 'role' => 'admin'])->fresh();
        $foreign = CampaignItem::create(['name' => 'F', 'text' => 'x', 'user_id' => $other->id]);
        $this->postJson('/api/v1/ab-tests', ['name' => 'Test', 'variants' => [$this->items['A']->id]])->assertStatus(422);
        $this->postJson('/api/v1/ab-tests', ['name' => 'Test', 'variants' => [$this->items['A']->id, $foreign->id]])->assertStatus(422);
        $this->postJson('/api/v1/ab-tests', ['name' => 'Test', 'variants' => [$this->items['A']->id, $this->items['B']->id], 'metric' => 'luck'])->assertStatus(422);
        $this->postJson('/api/v1/ab-tests', ['name' => 'Test', 'variants' => [$this->items['A']->id, $this->items['B']->id], 'sample_pct' => 2])->assertStatus(422);
        $this->postJson('/api/v1/ab-tests', ['name' => 'Test', 'variants' => [$this->items['A']->id, $this->items['B']->id]])->assertCreated()->assertJsonPath('data.status', 'draft');
    }

    public function test_start_splits_sample_without_overlap_and_launches_slices(): void
    {
        $t = app(AbTests::class)->start($this->make());
        $this->assertSame('running', $t->status);
        $rows = DB::table('ab_assignments')->where('ab_test_id', $t->id)->get();
        $this->assertCount(40, $rows);
        $this->assertSame(40, $rows->pluck('contact_id')->unique()->count());
        $this->assertSame(20, $rows->where('item_id', $this->items['A']->id)->count());
        foreach (['A', 'B'] as $n) {
            $item = $this->items[$n]->fresh();
            $this->assertNotNull($item->launched_at);
            $this->assertSame(20, (int) $item->audience_count);
            $ids = app(CampaignAudience::class)->query($this->owner->id, $item->audience, 'whatsapp')->pluck('contacts.id')->all();
            $this->assertEqualsCanonicalizing($rows->where('item_id', $item->id)->pluck('contact_id')->all(), $ids);
        }
        Queue::assertPushed(GenerateCampaignItemJobsJob::class, 2);
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(AbTests::class)->start($t);
    }

    public function test_results_leader_and_significance(): void
    {
        $t = app(AbTests::class)->start($this->make(['metric' => 'reply']));
        $seen = [];
        foreach (DB::table('ab_assignments')->where('ab_test_id', $t->id)->get() as $a) {
            DB::table('whatsapp_job')->insert(['user_id' => $this->owner->id, 'contact_id' => $a->contact_id, 'campaign_item_id' => $a->item_id, 'status' => 'processado', 'evolution_status' => 'READ', 'endpoint' => '', 'created_at' => now(), 'updated_at' => now()]);
            // A: 15 of 20 reply, B: 3 of 20
            $replies = $a->item_id === $this->items['A']->id ? 15 : 3;
            $seen[$a->item_id] = ($seen[$a->item_id] ?? 0) + 1;
            if ($seen[$a->item_id] <= $replies) {
                $this->reply($a->contact_id, now()->addHours(2));
            }
        }
        $r = app(AbTests::class)->results($t->fresh());
        $this->assertSame($this->items['A']->id, $r['leader']);
        $this->assertSame(75.0, $r['variants'][0]['rate_pct']);
        $this->assertFalse($r['significant']); // 20 per variant < 30 people: not enough data
        $this->assertFalse($r['ready']);
        $this->assertLessThan(0.01, AbTests::pValue(150, 200, 30, 200));
        $this->assertEqualsWithDelta(1.0, AbTests::pValue(10, 100, 10, 100), 0.001);
    }

    private function reply(int $contactId, $at): void
    {
        $chat = Chat::firstOrCreate(['user_id' => $this->owner->id, 'contact_id' => $contactId], ['instance_id' => 1, 'remote_jid' => $contactId . '@s.whatsapp.net', 'name' => 'x']);
        DB::table('chat_messages')->insert(['chat_id' => $chat->id, 'instance_id' => 1, 'user_id' => $this->owner->id, 'message_id' => uniqid(), 'from_me' => false, 'message_timestamp' => $at, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_reply_outside_window_does_not_count(): void
    {
        $t = app(AbTests::class)->start($this->make(['window_hours' => 24]));
        $a = DB::table('ab_assignments')->where('ab_test_id', $t->id)->first();
        DB::table('whatsapp_job')->insert(['user_id' => $this->owner->id, 'contact_id' => $a->contact_id, 'campaign_item_id' => $a->item_id, 'status' => 'processado', 'evolution_status' => 'READ', 'endpoint' => '', 'created_at' => now(), 'updated_at' => now()]);
        $this->reply($a->contact_id, now()->addHours(30));
        $r = app(AbTests::class)->results($t->fresh());
        $this->assertSame(0, array_sum(array_column($r['variants'], 'replied')));
    }

    public function test_send_winner_reaches_only_those_outside_the_sample(): void
    {
        $t = app(AbTests::class)->start($this->make());
        $res = app(AbTests::class)->sendWinner($t, $this->items['B']->id);
        $this->assertSame('completed', $res->status);
        $this->assertSame(60, $res->rest_count);
        $copy = CampaignItem::find($res->rest_item_id);
        $this->assertSame('Text B', $copy->text);
        $ids = app(CampaignAudience::class)->query($this->owner->id, $copy->audience, 'whatsapp')->pluck('contacts.id')->all();
        $this->assertCount(60, $ids);
        $this->assertSame([], array_intersect($ids, DB::table('ab_assignments')->where('ab_test_id', $t->id)->pluck('contact_id')->all()));
        Queue::assertPushed(GenerateCampaignItemJobsJob::class, 3);
        $this->postJson("/api/v1/ab-tests/{$t->id}/winner")->assertStatus(422); // already finished
    }

    public function test_auto_send_only_when_ready_and_significant(): void
    {
        $t = app(AbTests::class)->start($this->make(['auto_send_winner' => true, 'sample_pct' => 100, 'window_hours' => 1]));
        $this->assertSame(0, app(AbTests::class)->autoSend()); // window still open
        Carbon::setTestNow('2026-12-21 12:00:00');
        $this->assertSame(0, app(AbTests::class)->autoSend()); // no data: no winner
        $this->assertSame('running', $t->fresh()->status);
    }

    public function test_rest_mcp_permissions_and_cross_account(): void
    {
        $id = $this->postJson('/api/v1/ab-tests', ['name' => 'Rest', 'variants' => [$this->items['A']->id, $this->items['B']->id]])->json('data.id');
        $this->postJson("/api/v1/ab-tests/$id/start")->assertOk()->assertJsonPath('data.status', 'running');
        $this->getJson("/api/v1/ab-tests/$id")->assertOk()->assertJsonCount(2, 'data.results.variants');
        $this->getJson('/api/v1/ab-tests')->assertOk()->assertJsonCount(1, 'data.tests');
        $this->postJson('/api/v1/tools/call', ['name' => 'list_ab_tests', 'arguments' => []])->assertSuccessful();
        $this->postJson('/api/v1/tools/call', ['name' => 'get_ab_test', 'arguments' => ['test_id' => $id]])->assertSuccessful();
        $this->postJson('/api/v1/tools/call', ['name' => 'cancel_ab_test', 'arguments' => ['test_id' => $id]])->assertSuccessful();
        $this->assertSame('cancelled', AbTest::find($id)->status);
        $other = User::create(['name' => 'O', 'email' => 'o2@t.dev', 'username' => 'o2', 'password' => 'x', 'role' => 'admin'])->fresh();
        $foreign = AbTest::create(['user_id' => $other->id, 'name' => 'Z', 'variants' => [1, 2]]);
        $this->getJson("/api/v1/ab-tests/{$foreign->id}")->assertStatus(404);
        $this->postJson("/api/v1/ab-tests/{$foreign->id}/start")->assertStatus(404);
        $analyst = User::create(['name' => 'An', 'email' => 'an@t.dev', 'username' => 'an', 'password' => 'x', 'role' => 'user'])->fresh();
        $analyst->forceFill(['parent_user_id' => $this->owner->id, 'team_role' => 'analyst', 'active' => true])->save();
        Sanctum::actingAs($analyst->fresh());
        $this->getJson('/api/v1/ab-tests')->assertOk();
        $this->postJson('/api/v1/ab-tests', ['name' => 'X', 'variants' => [1, 2]])->assertStatus(403);
    }

    public function test_tab_renders(): void
    {
        $this->make();
        $this->actingAs($this->owner)->get('/sales-ops/abtests')->assertOk()->assertSee('Teste');
    }
}
