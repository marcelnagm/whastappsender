<?php

namespace Tests\Feature;

use App\Models\Chat;
use App\Models\ChatMessage;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Instance;
use App\Models\User;
use App\Services\Analytics\WeeklyReview;
use App\Services\Pipeline\SalesPipeline;
use App\Services\Team\TeamRoles;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

/** The weekly meeting page: windows, change, good/bad reading, highlights, talking points, REST, MCP, access. */
class WeeklyReviewTest extends TestCase
{
    use CreatesTestSchema;

    private User $owner;
    private Instance $inst;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTestSchema();
        Redis::spy();
        Queue::fake();
        Cache::flush();
        $this->owner = User::create(['name' => 'Dono', 'email' => 'd@t.dev', 'username' => 'd', 'password' => 'x']);
        $this->owner->forceFill(['role' => 'admin'])->save();
        $this->owner = $this->owner->fresh();
        $this->inst = Instance::create(['user_id' => $this->owner->id, 'name' => 'n', 'instance_name' => 'i', 'status' => 'connected']);
    }

    private function deal(string $status, float $value, $closed, $created = null): Deal
    {
        $c = Contact::create(['user_id' => $this->owner->id, 'name' => 'C', 'contact' => '55959' . random_int(10000000, 99999999)]);
        $f = app(SalesPipeline::class);
        $d = $f->open($f->defaultFor($this->owner), ['title' => 'D' . $value, 'value' => $value, 'contact_id' => $c->id]);
        $d->forceFill(['status' => $status, 'closed_at' => $closed, 'created_at' => $created ?? $closed ?? now()])->save();

        return $d->fresh();
    }

    private function metric(array $r, string $k): array
    {
        return collect($r['metrics'])->firstWhere('key', $k);
    }

    public function test_windows_change_and_good_or_bad_reading(): void
    {
        $this->deal('won', 300, now()->subDays(2));
        $this->deal('won', 100, now()->subDays(9));
        $this->deal('lost', 50, now()->subDays(2));
        $this->deal('lost', 50, now()->subDays(3));
        $this->deal('lost', 50, now()->subDays(10)); // previous
        $this->deal('won', 9999, now()->subDays(30)); // neither
        $r = app(WeeklyReview::class)->report($this->owner, 7);
        $rev = $this->metric($r, 'revenue_won');
        $this->assertSame([300.0, 100.0, 200.0, 'up', true], [$rev['current'], $rev['previous'], $rev['change_pct'], $rev['trend'], $rev['good']]);
        $lost = $this->metric($r, 'deals_lost');
        $this->assertSame([2, 1, 100.0, true === $lost['good'] ? 'bad' : 'bad'], [$lost['current'], $lost['previous'], $lost['change_pct'], $lost['good'] === false ? 'bad' : 'good'], 'more lost deals is bad news');
        $this->assertSame(now()->subDays(7)->toDateString(), $r['window']['from']);
        $this->assertSame(now()->subDays(8)->toDateString(), $r['previous_window']['to']);
        $this->assertCount(10, $r['metrics']);
    }

    public function test_messages_replies_and_highlights(): void
    {
        $c = Contact::create(['user_id' => $this->owner->id, 'name' => 'Cli', 'contact' => '5595911112222']);
        $chat = Chat::create(['user_id' => $this->owner->id, 'instance_id' => $this->inst->id, 'contact_id' => $c->id, 'remote_jid' => 'x@s.whatsapp.net', 'name' => 'Cli']);
        foreach ([[false, 2 * 1440], [true, 2 * 1440 - 10], [false, 9 * 1440]] as [$mine, $ago]) {
            $m = ChatMessage::create(['chat_id' => $chat->id, 'instance_id' => $this->inst->id, 'user_id' => $this->owner->id, 'message_id' => uniqid(), 'from_me' => $mine, 'type' => 'text', 'body' => 'x']);
            $m->forceFill(['created_at' => now()->subMinutes($ago)])->save();
        }
        $big = $this->deal('won', 700, now()->subDay());
        $this->deal('won', 200, now()->subDays(2));
        $this->deal('lost', 10, now()->subDay())->forceFill(['lost_reason' => 'Preço'])->save();
        $r = app(WeeklyReview::class)->report($this->owner, 7);
        $this->assertSame([1, 1], [$this->metric($r, 'messages_in')['current'], $this->metric($r, 'messages_in')['previous']]);
        $this->assertSame(1, $this->metric($r, 'messages_out')['current']);
        $this->assertSame(10.0, $this->metric($r, 'first_reply_min')['current']);
        $this->assertSame(100.0, $this->metric($r, 'answered_pct')['current']);
        $this->assertSame([$big->id, 700.0], [$r['highlights']['biggest_deal']['deal_id'], $r['highlights']['biggest_deal']['value']]);
        $this->assertSame('Preço', $r['highlights']['top_loss_reason']['reason']);
        $this->assertTrue(collect($r['points'])->contains(fn ($p) => str_contains($p, 'Preço')));
    }

    public function test_an_empty_account_has_no_change_and_no_points(): void
    {
        $r = app(WeeklyReview::class)->report($this->owner, 7);
        foreach ($r['metrics'] as $m) {
            $this->assertNull($m['change_pct'], $m['key']);
            $this->assertNull($m['good'], $m['key']);
        }
        $this->assertSame([], $r['points']);
        $this->assertNull($r['highlights']['top_seller']);
    }

    public function test_days_are_clamped_to_seven_through_twenty_eight(): void
    {
        $this->assertSame(7, app(WeeklyReview::class)->report($this->owner, 1)['days']);
        $this->assertSame(28, app(WeeklyReview::class)->report($this->owner, 90)['days']);
        $this->assertSame(7, app(WeeklyReview::class)->report($this->owner, null)['days']);
    }

    public function test_other_accounts_data_is_never_counted(): void
    {
        $o = User::create(['name' => 'O', 'email' => 'o@t.dev', 'username' => 'o', 'password' => 'x'])->fresh();
        $this->deal('won', 500, now()->subDay());
        $this->assertSame(0.0, (float) $this->metric(app(WeeklyReview::class)->report($o, 7), 'revenue_won')['current']);
    }

    public function test_rest_mcp_page_and_access(): void
    {
        $this->deal('won', 300, now()->subDay());
        Sanctum::actingAs($this->owner);
        $this->getJson('/api/v1/analytics/weekly-review?days=14')->assertOk()->assertJsonPath('data.days', 14)->assertJsonPath('data.metrics.0.key', 'revenue_won');
        $this->assertContains('get_weekly_review', array_column(array_column(\App\Services\Api\ToolRegistry::definitions(true), 'function'), 'name'));
        $this->assertSame('reports', TeamRoles::requiredForTool('get_weekly_review'));
        $this->actingAs($this->owner)->get('/weekly-review?days=28')->assertOk()->assertSee('Weekly meeting')->assertSee('Highlights')->assertSee('300.00');
    }

    public function test_a_role_without_reports_cannot_open_the_page(): void
    {
        $agent = User::create(['name' => 'A', 'email' => 'a@t.dev', 'username' => 'a', 'password' => 'x'])->fresh();
        $agent->forceFill(['team_role' => 'agent', 'parent_user_id' => $this->owner->id, 'active' => true])->save();
        $this->actingAs($agent->fresh())->get('/weekly-review')->assertForbidden();
    }
}
