<?php

namespace Tests\Feature;

use App\Models\Chat;
use App\Models\ChatMessage;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Instance;
use App\Models\User;
use App\Services\Analytics\ReportCatalog;
use App\Services\Pipeline\SalesPipeline;
use App\Services\Team\TeamRoles;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

/** The ten reports added to the catalogue: data correctness, empty state, isolation between accounts, REST, MCP and page card. */
class NewReportsTest extends TestCase
{
    use CreatesTestSchema;

    private User $owner;
    private User $other;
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
        $this->other = User::create(['name' => 'Outro', 'email' => 'o@t.dev', 'username' => 'o', 'password' => 'x'])->fresh();
        $this->inst = Instance::create(['user_id' => $this->owner->id, 'name' => 'n', 'instance_name' => 'i', 'status' => 'connected']);
    }

    private function contact(string $n = 'Ana', ?User $u = null, array $extra = []): Contact
    {
        return Contact::create(array_merge(['user_id' => ($u ?? $this->owner)->id, 'name' => $n, 'contact' => '55959' . random_int(10000000, 99999999)], $extra));
    }

    private function deal(Contact $c, string $status, float $value, array $extra = [], ?User $u = null): Deal
    {
        $u ??= $this->owner;
        $f = app(SalesPipeline::class);
        $d = $f->open($f->defaultFor($u), ['title' => 'D', 'value' => $value, 'contact_id' => $c->id]);
        $d->forceFill(array_merge(['status' => $status, 'closed_at' => $status === 'open' ? null : now()], $extra))->save();

        return $d->fresh();
    }

    private function chat(Contact $c, array $extra = []): Chat
    {
        return Chat::create(array_merge(['user_id' => $c->user_id, 'instance_id' => $this->inst->id, 'contact_id' => $c->id, 'remote_jid' => $c->contact . '@s.whatsapp.net', 'name' => $c->name], $extra));
    }

    private function msg(Chat $chat, bool $fromMe, $at, array $extra = []): ChatMessage
    {
        $m = ChatMessage::create(array_merge(['chat_id' => $chat->id, 'instance_id' => $this->inst->id, 'user_id' => $chat->user_id, 'message_id' => uniqid(), 'from_me' => $fromMe, 'type' => 'text', 'body' => 'x', 'message_timestamp' => $at], $extra));
        $m->forceFill(['created_at' => $at])->save();

        return $m;
    }

    private function job(int $campaign, Contact $c, string $status, ?string $evo, $at = null, ?User $u = null): int
    {
        return DB::table('whatsapp_job')->insertGetId(['endpoint' => 'sendText', 'status' => $status, 'evolution_status' => $evo, 'user_id' => ($u ?? $this->owner)->id, 'contact_id' => $c->id, 'campaign_id' => $campaign, 'created_at' => $at ?? now()->subDay(), 'updated_at' => now()]);
    }

    private function card(string $key, ?int $days = null, ?User $u = null): array
    {
        return app(ReportCatalog::class)->build($key, $u ?? $this->owner, $days);
    }

    private function api(string $path)
    {
        Sanctum::actingAs($this->owner);

        return $this->getJson('/api/v1/analytics/' . $path);
    }

    private function tool(string $name, array $args = [])
    {
        Sanctum::actingAs($this->owner);

        return $this->postJson('/api/v1/tools/call', ['name' => $name, 'arguments' => $args]);
    }

    // 1 ─ campaign performance ───────────────────────────────────────────────

    protected function tearDown(): void
    {
        \Illuminate\Support\Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_campaign_performance_counts_each_stage_and_who_answered(): void
    {
        DB::table('campaign')->insert([['id' => 1, 'name' => 'Black Friday', 'user_id' => $this->owner->id], ['id' => 2, 'name' => 'Aviso', 'user_id' => $this->owner->id]]);
        [$a, $b, $c, $d] = [$this->contact('A'), $this->contact('B'), $this->contact('C'), $this->contact('D')];
        $this->job(1, $a, 'processado', 'READ');
        $this->job(1, $b, 'processado', 'DELIVERY_ACK');
        $this->job(1, $c, 'processado', 'sent');
        $this->job(1, $d, 'erro', 'error');
        $this->job(2, $a, 'processado', 'DELIVERED_ACK');
        $this->msg($this->chat($a), false, now()); // A answered
        $chatB = $this->chat($b);
        $this->msg($chatB, false, now()->subDays(3)); // B wrote BEFORE the message: not an answer
        $this->msg($chatB, true, now()); // our own message is not an answer either

        $r = app(\App\Services\Analytics\CampaignPerformance::class)->report($this->owner->id);
        $this->assertSame(5, $r['messages']);
        $this->assertSame(1, $r['failed']);
        $this->assertSame(2, $r['answered'], 'only A wrote back, and counts once in each of the two campaigns that reached A');
        $bf = collect($r['list'])->firstWhere('name', 'Black Friday');
        $this->assertSame([4, 1, 2, 1, 1], [$bf['messages'], $bf['failed'], $bf['delivered'], $bf['read'], $bf['answered']]);
        $this->assertSame(66.7, $bf['delivery_pct'], '2 delivered out of the 3 that left');
        $this->assertSame(33.3, $bf['answer_pct']);
        $this->assertSame(25.0, $bf['failure_pct']);
        $this->assertSame('Aviso', $r['best'], 'Aviso: 1 of 1 answered (100%), Black Friday 33%');
        $this->assertSame('Aviso', $r['list'][0]['name'], 'best answer rate first');
        $card = $this->card('campaigns');
        $this->assertSame('50%', $card['headline'], '2 answers out of the 4 messages that left');
        $this->assertSame('Aviso', $card['note']);
        $this->assertSame(['Aviso', 'Black Friday'], $card['chart']['labels']);
        $this->assertSame(['Black Friday', 4, 2, 1, 1, 1, '33.3%'], $card['rows'][1]);
    }

    public function test_campaign_performance_window_isolation_and_empty(): void
    {
        $this->assertSame('—', $this->card('campaigns')['headline'], 'nothing sent yet: no rate to quote');
        $this->assertSame([], $this->card('campaigns')['rows']);
        DB::table('campaign')->insert(['id' => 5, 'name' => 'Velha', 'user_id' => $this->owner->id]);
        $c = $this->contact();
        $this->job(5, $c, 'processado', 'READ', now()->subDays(40));
        $this->job(5, $this->contact('X', $this->other), 'processado', 'READ', now()->subDay(), $this->other);
        $svc = app(\App\Services\Analytics\CampaignPerformance::class);
        $this->assertSame(0, $svc->report($this->owner->id, 30)['messages'], 'the 40-day-old message is outside 30 days');
        $this->assertSame(1, $svc->report($this->owner->id, 90)['messages'], "the other account's message is never counted");
        $this->assertSame(1, $svc->report($this->owner->id, 90, 0)['campaigns'], 'limit is clamped to at least 1 row');
    }

    // 2 ─ sending health ─────────────────────────────────────────────────────

    public function test_send_health_weekly_failures_trend_and_risk(): void
    {
        \Illuminate\Support\Carbon::setTestNow('2026-12-09 12:00:00'); // mid-week: week-boundary independent
        $c = $this->contact();
        $last = now()->subWeek();
        for ($i = 0; $i < 4; $i++) {
            $this->job(1, $c, 'processado', 'READ', $last);
        }
        for ($i = 0; $i < 8; $i++) {
            $this->job(1, $c, 'processado', 'sent');
        }
        $a = $this->job(1, $c, 'erro', 'error');
        DB::table('whatsapp_job')->where('id', $a)->update(['erro_mensagem' => 'Contact has no WhatsApp — stopping']);
        $b = $this->job(1, $c, 'erro', null);
        DB::table('whatsapp_job')->where('id', $b)->update(['erro_mensagem' => 'Contact opted out or has no consent - not sent']);
        $this->job(1, $this->contact('X', $this->other), 'erro', 'error', now(), $this->other); // another account
        DB::table('consent_logs')->insert(['user_id' => $this->owner->id, 'contact_id' => $c->id, 'action' => 'revoked', 'source' => 'keyword', 'created_at' => now()]);
        DB::table('consent_logs')->insert(['user_id' => $this->owner->id, 'contact_id' => $c->id, 'action' => 'granted', 'source' => 'form', 'created_at' => now()]);

        $r = app(\App\Services\Analytics\SendHealth::class)->report($this->owner->id);
        $this->assertSame(14, $r['messages']);
        $this->assertSame(2, $r['failed']);
        $w = end($r['weeks']);
        $this->assertSame(now()->startOfWeek()->toDateString(), $w['week']);
        $this->assertSame([10, 2, 1, 1, 1, 20.0], [$w['messages'], $w['failed'], $w['no_whatsapp'], $w['opted_out'], $w['revoked'], $w['failure_pct']]);
        $this->assertSame(0.0, $r['weeks'][count($r['weeks']) - 2]['failure_pct']);
        $this->assertSame(20.0, $r['latest_failure_pct']);
        $this->assertSame('worsening', $r['trend']);
        $this->assertSame('high', $r['risk']);
        $card = $this->card('health');
        $this->assertSame('20%', $card['headline']);
        $this->assertSame('high · worsening', $card['note']);
    }

    public function test_send_health_risk_levels_trend_and_empty(): void
    {
        \Illuminate\Support\Carbon::setTestNow('2026-12-09 12:00:00'); // mid-week: week-boundary independent
        $this->assertSame('—', $this->card('health')['headline']);
        $this->assertNull(app(\App\Services\Analytics\SendHealth::class)->report($this->owner->id)['risk']);
        $c = $this->contact();
        foreach ([[now()->subWeek(), 1, 20], [now(), 1, 20]] as [$at, $failed, $ok]) { // 1 of 21 = 4.8% both weeks: low and stable
            for ($i = 0; $i < $ok; $i++) {
                $this->job(1, $c, 'processado', 'sent', $at);
            }
            $this->job(1, $c, 'erro', 'error', $at);
        }
        $r = app(\App\Services\Analytics\SendHealth::class)->report($this->owner->id);
        $this->assertSame([4.8, 'low', 'stable'], [$r['latest_failure_pct'], $r['risk'], $r['trend']]);
        for ($i = 0; $i < 2; $i++) {
            $this->job(1, $c, 'erro', 'error'); // now 3 of 23 = 13% this week
        }
        $r = app(\App\Services\Analytics\SendHealth::class)->report($this->owner->id);
        $this->assertSame(['high', 'worsening'], [$r['risk'], $r['trend']]);
    }

    // 3 ─ best time to send ──────────────────────────────────────────────────

    public function test_best_send_window_picks_the_best_slot_with_enough_messages(): void
    {
        $nine = now()->subDay()->setTime(9, 0);
        $three = now()->subDay()->setTime(15, 0);
        $eight = now()->subDay()->setTime(20, 0);
        $answers = [];
        foreach ([[$nine, 3, 2], [$three, 3, 1], [$eight, 2, 2]] as [$at, $sent, $answered]) {
            for ($i = 0; $i < $sent; $i++) {
                $c = $this->contact();
                $this->job(1, $c, 'processado', 'sent', $at);
                if ($i < $answered) {
                    $this->msg($this->chat($c), false, now());
                }
            }
        }
        $this->job(1, $this->contact(), 'erro', 'error', $nine); // failed sends say nothing about the hour

        $r = app(\App\Services\Analytics\BestSendWindow::class)->report($this->owner->id);
        $this->assertSame(8, $r['messages']);
        $this->assertSame(9, $r['best_hour'], 'the 20:00 slot has 100% but only 2 messages');
        $this->assertSame($nine->dayOfWeekIso, $r['best_weekday']);
        $this->assertSame(66.7, $r['by_hour'][9]['answer_pct']);
        $this->assertSame(33.3, $r['by_hour'][15]['answer_pct']);
        $this->assertSame(100.0, $r['by_hour'][20]['answer_pct']);
        $this->assertNull($r['by_hour'][3]['answer_pct']);
        $this->assertSame(24, count($r['by_hour']));
        $this->assertSame(7, count($r['by_weekday']));
        $this->assertSame(8, $r['by_weekday'][$nine->dayOfWeekIso - 1]['sent']);
        $this->assertSame($nine->dayOfWeekIso, $r['by_weekday'][$nine->dayOfWeekIso - 1]['weekday']);
        $card = $this->card('window');
        $this->assertSame(['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'][$nine->dayOfWeekIso - 1] . ' 09:00', $card['headline']);
        $this->assertSame(['09:00', '15:00', '20:00'], $card['chart']['labels']);
        $this->assertSame('≥ 3', $card['note']);
    }

    public function test_best_send_window_has_no_recommendation_without_answers(): void
    {
        $this->assertSame('—', $this->card('window')['headline']);
        for ($i = 0; $i < 4; $i++) {
            $this->job(1, $this->contact(), 'processado', 'sent', now()->subDay()->setTime(10, 0));
        }
        $r = app(\App\Services\Analytics\BestSendWindow::class)->report($this->owner->id);
        $this->assertNull($r['best_hour'], 'nobody answered: no best hour');
        $this->assertNull($r['best_weekday']);
    }

    // 4 ─ contact base ───────────────────────────────────────────────────────

    public function test_contact_base_health_growth_and_activity(): void
    {
        $a = $this->contact('A');
        $b = $this->contact('B');
        $this->contact('C');
        $d = $this->contact('D', null, ['ignore_me' => 1]);
        $e = $this->contact('E');
        $e->forceFill(['created_at' => now()->startOfMonth()->subMonthNoOverflow()->addDay()])->save();
        $this->contact('Z', $this->other); // another account
        $this->chat($a, ['last_message_at' => now()->subDays(5)]);
        $this->chat($b, ['last_message_at' => now()->subDays(200)]);
        $this->chat($d, ['last_message_at' => now()->subDay()]);
        DB::table('consent_logs')->insert(['user_id' => $this->owner->id, 'contact_id' => $d->id, 'action' => 'revoked', 'source' => 'keyword', 'created_at' => now()]);

        $r = app(\App\Services\Analytics\ContactBaseHealth::class)->report($this->owner->id);
        $this->assertSame([5, 1, 3, 1, 20.0], [$r['total'], $r['active_90d'], $r['dormant'], $r['opted_out'], $r['active_pct']]);
        $this->assertCount(6, $r['months']);
        $cur = end($r['months']);
        $this->assertSame(now()->format('Y-m'), $cur['month']);
        $this->assertSame([4, 1, 3], [$cur['new'], $cur['opted_out'], $cur['net']]);
        $this->assertSame(3, $r['net_this_month']);
        $this->assertSame(1, $r['months'][4]['new'], 'E was created last month');
        $this->assertCount(2, app(\App\Services\Analytics\ContactBaseHealth::class)->report($this->owner->id, 0)['months'], 'at least two months');
        $this->assertCount(24, app(\App\Services\Analytics\ContactBaseHealth::class)->report($this->owner->id, 99)['months'], 'at most 24 months');
        $card = $this->card('base');
        $this->assertSame('+3', $card['headline']);
        $this->assertSame('5 · 20% · 3 · 1', $card['note']);
    }

    public function test_contact_base_health_empty_and_negative_net(): void
    {
        $card = $this->card('base');
        $this->assertSame('0', $card['headline']);
        $this->assertNull(app(\App\Services\Analytics\ContactBaseHealth::class)->report($this->owner->id)['active_pct']);
        DB::table('consent_logs')->insert(['user_id' => $this->owner->id, 'contact_id' => 1, 'action' => 'revoked', 'source' => 'keyword', 'created_at' => now()]);
        $this->assertSame('-1', $this->card('base')['headline']);
    }

    // 5 ─ leads waiting ──────────────────────────────────────────────────────

    public function test_cold_leads_lists_unanswered_chats_longest_first(): void
    {
        $agent = User::create(['name' => 'Bia', 'email' => 'b@t.dev', 'username' => 'b', 'password' => 'x'])->fresh();
        $mk = fn (string $n, array $x) => $this->chat($this->contact($n), array_merge(['last_message_from_me' => false, 'last_message_preview' => "hi $n"], $x));
        $mk('c1', ['last_message_at' => now()->subHours(48)]);
        $mk('c2', ['last_message_at' => now()->subHours(3)]); // not waiting long enough yet
        $mk('c3', ['last_message_at' => now()->subHours(100), 'assigned_to' => $agent->id]);
        $mk('c4', ['last_message_at' => now()->subHours(60), 'last_message_from_me' => true]); // we answered
        $mk('c5', ['last_message_at' => now()->subHours(60), 'archived' => true]);
        $mk('c6', ['last_message_at' => now()->subHours(60), 'snoozed_until' => now()->addDay()]);
        $mk('c7', ['last_message_at' => now()->subDays(60)]); // outside the window
        $this->chat($this->contact('x', $this->other), ['last_message_from_me' => false, 'last_message_at' => now()->subHours(70)]);

        $svc = app(\App\Services\Analytics\ColdLeads::class);
        $r = $svc->report($this->owner->id);
        $this->assertSame(2, $r['count']);
        $this->assertSame(['c3', 'c1'], array_column($r['leads'], 'name'));
        $this->assertSame(100, $r['longest_wait_hours']);
        $this->assertSame('Bia', $r['leads'][0]['assigned_to']);
        $this->assertNull($r['leads'][1]['assigned_to']);
        $this->assertSame('hi c3', $r['leads'][0]['last_message']);
        $this->assertSame(3, $svc->report($this->owner->id, null, 1)['count'], 'after 1 hour the 3 h old chat counts too');
        $this->assertSame(1, $svc->report($this->owner->id, null, 24, 1)['count'] === 2 ? count($svc->report($this->owner->id, null, 24, 1)['leads']) : 0, 'limit caps the list, not the count');
        $this->assertSame(3, $svc->report($this->owner->id, 90)['count'] - 0, 'a 90 day window also reaches the 60 day old chat');
        $card = $this->card('cold');
        $this->assertSame('2', $card['headline']);
        $this->assertSame('100', $card['note']);
        $this->assertSame('c3', $card['rows'][0][0]);
    }

    public function test_cold_leads_empty(): void
    {
        $card = $this->card('cold');
        $this->assertSame('0', $card['headline']);
        $this->assertNull($card['note']);
        $this->assertSame([], $card['rows']);
    }

    // 6 ─ lost reasons ───────────────────────────────────────────────────────

    public function test_lost_reasons_groups_ignoring_case_and_flags_missing_reasons(): void
    {
        $c = $this->contact();
        $this->deal($c, 'lost', 100, ['lost_reason' => 'Preço']);
        $this->deal($c, 'lost', 50, ['lost_reason' => 'preço ']);
        $this->deal($c, 'lost', 30, ['lost_reason' => 'Concorrente']);
        $this->deal($c, 'lost', 10, ['lost_reason' => null]);
        $this->deal($c, 'lost', 5, ['lost_reason' => ' ']);
        $this->deal($c, 'won', 999);
        $this->deal($c, 'lost', 777, ['lost_reason' => 'Antigo', 'closed_at' => now()->subDays(400)]);
        $this->deal($this->contact('o', $this->other), 'lost', 1, ['lost_reason' => 'Outro'], $this->other);

        $r = app(\App\Services\Analytics\LostReasons::class)->report($this->owner->id);
        $this->assertSame(5, $r['lost']);
        $this->assertSame(195.0, $r['value_lost']);
        $this->assertSame(2, $r['without_reason']);
        $this->assertSame('Preço', $r['top_reason']);
        $this->assertSame(['Preço', 2, 150.0, 40.0], [$r['reasons'][0]['reason'], $r['reasons'][0]['deals'], $r['reasons'][0]['value'], $r['reasons'][0]['share_pct']]);
        $this->assertSame(2, $r['reasons'][1]['deals'], 'the 2 deals without a reason come next (2 > 1) but are not the top reason');
        $this->assertNull($r['reasons'][1]['reason']);
        $this->assertSame('Concorrente', $r['reasons'][2]['reason']);
        $card = $this->card('lost');
        $this->assertSame('Preço', $card['headline']);
        $this->assertSame('195.00', $card['note']);
        $this->assertSame(['Preço', '—', 'Concorrente'], $card['chart']['labels']);
        $this->assertSame(['—', 2, 15.0, '40%'], $card['rows'][1]);
    }

    public function test_lost_reasons_empty_and_only_missing_reasons(): void
    {
        $this->assertSame('—', $this->card('lost')['headline']);
        $this->deal($this->contact(), 'lost', 10);
        $r = app(\App\Services\Analytics\LostReasons::class)->report($this->owner->id);
        $this->assertNull($r['top_reason'], 'only deals without a reason: nothing to name');
        $this->assertSame(1, $r['without_reason']);
    }

    // 7 ─ sales cycle ────────────────────────────────────────────────────────

    public function test_sales_cycle_median_and_change_against_the_previous_period(): void
    {
        $c = $this->contact();
        $won = function (int $closedDaysAgo, int $cycle) use ($c) {
            $closed = now()->subDays($closedDaysAgo);
            $this->deal($c, 'won', 10, ['created_at' => $closed->copy()->subDays($cycle), 'closed_at' => $closed]);
        };
        foreach ([10, 20, 30] as $n) {
            $won(1, $n);
        }
        $won(200, 40); // previous period (180..360 days ago)
        $won(500, 5);  // too old for both
        $this->deal($c, 'open', 10, ['created_at' => now()->subDays(100)]);

        $r = app(\App\Services\Analytics\SalesCycle::class)->report($this->owner->id);
        $this->assertSame(3, $r['won']);
        $this->assertSame(20.0, $r['median_days']);
        $this->assertSame(20.0, $r['avg_days']);
        $this->assertSame(40.0, $r['previous_median_days']);
        $this->assertSame(-50.0, $r['change_pct']);
        $this->assertSame('faster', $r['trend']);
        $this->assertSame(now()->subDay()->format('Y-m'), $r['months'][count($r['months']) - 1]['month']);
        $this->assertSame(3, $r['months'][count($r['months']) - 1]['won']);
        $card = $this->card('cycle');
        $this->assertSame('20 d', $card['headline']);
        $this->assertSame('-50% · faster', $card['note']);
    }

    public function test_sales_cycle_even_count_median_slower_and_empty(): void
    {
        $this->assertSame('—', $this->card('cycle')['headline']);
        $c = $this->contact();
        foreach ([[1, 10], [1, 20], [1, 30], [1, 40], [200, 10]] as [$ago, $cycle]) {
            $closed = now()->subDays($ago);
            $this->deal($c, 'won', 10, ['created_at' => $closed->copy()->subDays($cycle), 'closed_at' => $closed]);
        }
        $r = app(\App\Services\Analytics\SalesCycle::class)->report($this->owner->id);
        $this->assertSame(25.0, $r['median_days'], 'the middle of 10, 20, 30, 40');
        $this->assertSame(150.0, $r['change_pct']);
        $this->assertSame('slower', $r['trend']);
        $stable = app(\App\Services\Analytics\SalesCycle::class)->report($this->owner->id, 365);
        $this->assertSame(365, $stable['days']);
    }

    // 8 ─ salesperson ranking ────────────────────────────────────────────────

    public function test_seller_ranking_orders_by_value_and_computes_conversion(): void
    {
        $bia = User::create(['name' => 'Bia', 'email' => 'b@t.dev', 'username' => 'b', 'password' => 'x'])->fresh();
        $caio = User::create(['name' => 'Caio', 'email' => 'c@t.dev', 'username' => 'c', 'password' => 'x'])->fresh();
        $c = $this->contact();
        $mk = fn (string $st, float $v, ?User $who) => $this->deal($c, $st, $v, ['assigned_to' => $who?->id]);
        $mk('won', 100, $bia);
        $mk('won', 200, $bia);
        $mk('lost', 40, $bia);
        $mk('won', 50, $caio);
        foreach ([1, 2, 3] as $_) {
            $mk('lost', 10, $caio);
        }
        $mk('lost', 5, null);
        $mk('open', 999, $caio);
        $mk('won', 1, $bia);
        $old = $mk('won', 5000, $caio);
        $old->forceFill(['closed_at' => now()->subDays(400)])->save();

        $r = app(\App\Services\Analytics\SellerRanking::class)->report($this->owner->id);
        $this->assertSame(['Bia', 'Caio', null], array_column($r['members'], 'name'));
        $this->assertSame([3, 1, 301.0, 75.0, 100.33], [$r['members'][0]['won'], $r['members'][0]['lost'], $r['members'][0]['value_won'], $r['members'][0]['conversion_pct'], $r['members'][0]['avg_ticket']]);
        $this->assertSame([1, 3, 50.0, 25.0, 50.0], [$r['members'][1]['won'], $r['members'][1]['lost'], $r['members'][1]['value_won'], $r['members'][1]['conversion_pct'], $r['members'][1]['avg_ticket']]);
        $this->assertSame([0, 1, 0.0, 0.0, null], [$r['members'][2]['won'], $r['members'][2]['lost'], $r['members'][2]['value_won'], $r['members'][2]['conversion_pct'], $r['members'][2]['avg_ticket']]);
        $this->assertNull($r['members'][2]['member_id']);
        $this->assertSame(['Bia', 4, 9, 351.0], [$r['top'], $r['won'], $r['closed'], $r['value_won']]);
        $card = $this->card('sellers');
        $this->assertSame('Bia', $card['headline']);
        $this->assertSame('351.00', $card['note']);
        $this->assertSame(['Caio', 1, 3, 50.0, '25%', 50.0], $card['rows'][1]);
        $this->assertSame(['—', 0, 1, 0.0, '0%', null], $card['rows'][2]);
    }

    public function test_seller_ranking_empty_and_no_winner(): void
    {
        $this->assertSame('—', $this->card('sellers')['headline']);
        $this->deal($this->contact(), 'lost', 5);
        $this->assertNull(app(\App\Services\Analytics\SellerRanking::class)->report($this->owner->id)['top']);
    }

    // 9 ─ AI resolution ──────────────────────────────────────────────────────

    public function test_ai_resolution_counts_conversations_replies_and_drafts(): void
    {
        $cid = $this->contact()->id;
        $s = fn (int $uid, bool $handoff, $at = null) => DB::table('ai_sessions')->insertGetId(['user_id' => $uid, 'contact_id' => $cid, 'status' => 'active', 'human_handoff' => $handoff, 'created_at' => $at ?? now(), 'updated_at' => now()]);
        $s1 = $s($this->owner->id, false);
        $s($this->owner->id, false);
        $s($this->owner->id, false);
        $s($this->owner->id, true);
        $s($this->owner->id, false, now()->subDays(200)); // outside the window
        $foreign = $s($this->other->id, true);
        $m = fn (int $sid, string $dir, string $st, $at = null) => DB::table('ai_messages')->insert(['ai_session_id' => $sid, 'direction' => $dir, 'role' => 'assistant', 'content' => 'x', 'status' => $st, 'created_at' => $at ?? now(), 'updated_at' => now()]);
        $m($s1, 'outbound', 'sent');
        $m($s1, 'outbound', 'queued');
        $m($s1, 'outbound', 'sent');
        $m($s1, 'outbound', 'error');
        $m($s1, 'inbound', 'ok');
        $m($s1, 'outbound', 'sent', now()->subDays(200));
        $m($foreign, 'outbound', 'error');
        foreach (['sent', 'sent', 'rejected', 'blocked', 'pending'] as $st) {
            DB::table('copilot_actions')->insert(['user_id' => $this->owner->id, 'chat_id' => 1, 'body' => 'x', 'status' => $st, 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('copilot_actions')->insert(['user_id' => $this->other->id, 'chat_id' => 1, 'body' => 'x', 'status' => 'sent', 'created_at' => now(), 'updated_at' => now()]);

        $r = app(\App\Services\Analytics\AiResolution::class)->report($this->owner->id);
        $this->assertSame([4, 3, 1, 75.0], [$r['conversations'], $r['handled_by_ai'], $r['handed_to_human'], $r['resolved_pct']]);
        $this->assertSame([3, 1], [$r['ai_replies'], $r['ai_failures']]);
        $this->assertSame(['sent' => 2, 'rejected' => 1, 'blocked' => 1, 'pending' => 1, 'approval_pct' => 66.7], $r['followups']);
        $card = $this->card('ai');
        $this->assertSame('75%', $card['headline']);
        $this->assertSame('66.7%', $card['note']);
        $this->assertSame([3, 1], $card['chart']['datasets'][0]['data']);
        $this->assertSame(['followups_sent', 2], $card['rows'][3]);
    }

    public function test_ai_resolution_empty(): void
    {
        $card = $this->card('ai');
        $this->assertSame('—', $card['headline']);
        $this->assertNull($card['note']);
        $r = app(\App\Services\Analytics\AiResolution::class)->report($this->owner->id);
        $this->assertNull($r['followups']['approval_pct']);
    }

    // access: REST, MCP, page ────────────────────────────────────────────────

    public function test_rest_and_mcp_expose_every_new_report_to_roles_with_reports(): void
    {
        $paths = ['campaigns' => 'get_campaign_performance', 'send-health' => 'get_send_health', 'send-window' => 'get_best_send_window', 'contact-base' => 'get_contact_base_health', 'cold-leads' => 'list_cold_leads',
            'lost-reasons' => 'get_lost_reasons', 'sales-cycle' => 'get_sales_cycle', 'sellers' => 'get_seller_ranking', 'ai-resolution' => 'get_ai_resolution'];
        foreach ($paths as $path => $tool) {
            $this->api($path)->assertOk()->assertJsonStructure(['data']);
            $this->tool($tool)->assertOk()->assertJsonStructure(['result' => ['data']]);
            $this->assertSame('reports', TeamRoles::requiredForTool($tool), $tool);
        }
        $this->api('campaigns?days=2')->assertJsonPath('data.days', 7);
        $this->api('cold-leads?after_hours=0')->assertJsonPath('data.after_hours', 1);
        $this->api('contact-base?months=3')->assertJsonCount(3, 'data.months');
        $this->tool('get_contact_base_health', ['months' => 4])->assertJsonCount(4, 'result.data.months');

        $agent = User::create(['name' => 'Bia', 'email' => 'bb@t.dev', 'username' => 'bb', 'password' => 'x'])->fresh();
        $agent->forceFill(['parent_user_id' => $this->owner->id, 'team_role' => 'agent', 'active' => true])->save();
        Sanctum::actingAs($agent);
        foreach (array_keys($paths) as $path) {
            $this->getJson('/api/v1/analytics/' . $path)->assertForbidden();
        }
    }

    public function test_every_new_card_loads_on_the_reports_page_and_is_scoped_to_the_account(): void
    {
        $this->actingAs($this->owner);
        foreach (['campaigns', 'health', 'window', 'base', 'cold', 'lost', 'cycle', 'sellers', 'ai'] as $key) {
            $this->assertTrue(ReportCatalog::has($key), $key);
            $this->getJson('/reports/data/' . $key)->assertOk()->assertJsonStructure(['headline', 'chart', 'columns', 'rows', 'note']);
            $this->assertSame(ReportCatalog::CARDS[$key][1], ReportCatalog::CARDS[$key][1]);
            $this->assertArrayHasKey(ReportCatalog::CARDS[$key][0], ReportCatalog::SECTIONS, "section of $key exists");
        }
        $this->get('/reports')->assertOk()->assertSee('Campaign performance')->assertSee('Sales cycle');
        // another account's data never shows up
        $other = $this->contact('o', $this->other);
        $this->deal($other, 'lost', 10, ['lost_reason' => 'Outro'], $this->other);
        $this->assertSame('—', $this->card('lost')['headline']);
        $this->assertSame('Outro', $this->card('lost', null, $this->other)['headline']);
    }

    // 10 ─ platform revenue (administrators only) ────────────────────────────

    private function plan(string $slug, int $price, ?int $yearly = null, string $cur = 'BRL'): int
    {
        return DB::table('plans')->insertGetId(['slug' => 'rep-' . $slug, 'name' => $slug, 'price_cents' => $price, 'yearly_price_cents' => $yearly, 'currency' => $cur, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function sub(int $plan, string $status, string $cycle = 'monthly', array $x = []): int
    {
        return DB::table('subscriptions')->insertGetId(array_merge(['user_id' => $this->owner->id, 'plan_id' => $plan, 'status' => $status, 'cycle' => $cycle, 'started_at' => now()->subYear(), 'created_at' => now(), 'updated_at' => now()], $x));
    }

    private function invoice(int $sub, int $plan, string $status, int $cents, array $x = []): void
    {
        DB::table('invoices')->insert(array_merge(['user_id' => $this->owner->id, 'subscription_id' => $sub, 'plan_id' => $plan, 'number' => 'N' . uniqid(), 'status' => $status, 'amount_cents' => $cents, 'credit_cents' => 0, 'currency' => 'BRL', 'created_at' => now(), 'updated_at' => now()], $x));
    }

    public function test_platform_revenue_mrr_cash_change_churn_and_overdue(): void
    {
        $basic = $this->plan('basic', 10000);
        $pro = $this->plan('pro', 30000, 288000); // yearly = 240.00 a month
        $usd = $this->plan('usd', 5000, null, 'USD');
        $this->sub($basic, 'active');
        $this->sub($basic, 'active');
        $this->sub($pro, 'active', 'yearly');
        $this->sub($pro, 'active', 'monthly');
        $this->sub($basic, 'trialing');
        $this->sub($basic, 'canceled', 'monthly', ['canceled_at' => now()]);
        $this->sub($usd, 'active');
        $this->sub($basic, 'pending', 'monthly', ['started_at' => now()]);
        $this->sub($basic, 'active', 'monthly', ['started_at' => now()]);
        $s = $this->sub($basic, 'active');
        $this->invoice($s, $basic, 'paid', 20000, ['paid_at' => now()]);
        $this->invoice($s, $basic, 'paid', 10000, ['paid_at' => now(), 'credit_cents' => 2500]);
        $this->invoice($s, $basic, 'paid', 20000, ['paid_at' => now()->subMonthNoOverflow()]);
        $this->invoice($s, $basic, 'paid', 99900, ['paid_at' => now()->subMonthsNoOverflow(10)]); // outside the 6 months
        $this->invoice($s, $basic, 'void', 77700, ['paid_at' => now()]);
        $this->invoice($s, $usd, 'paid', 5000, ['paid_at' => now(), 'currency' => 'USD']);
        $this->invoice($s, $basic, 'open', 15000, ['due_at' => now()->subDays(3), 'gateway' => 'asaas']);
        $this->invoice($s, $basic, 'open', 5000, ['due_at' => now()->subDays(3), 'gateway' => 'asaas']);
        $this->invoice($s, $basic, 'open', 9000, ['due_at' => now()->subDay()]);
        $this->invoice($s, $basic, 'open', 7000, ['due_at' => now()->addDays(5), 'gateway' => 'asaas']); // not due yet

        $r = app(\App\Services\Analytics\PlatformRevenue::class)->report();
        $this->assertSame('BRL', $r['currency']);
        $this->assertSame(['USD'], $r['other_currencies']);
        $this->assertSame(7, $r['active_subscriptions'], 'active subscriptions in any currency');
        $this->assertSame(0.0 + 100.0 * 4 + 240.0 + 300.0, $r['mrr'], 'monthly price, yearly price divided by 12, trial and canceled excluded');
        $this->assertSame(275.0, $r['revenue_this_month'], '200 + (100 - 25 credit); void, USD and old invoices excluded');
        $this->assertSame(200.0, $r['revenue_last_month']);
        $this->assertSame(37.5, $r['change_pct']);
        $this->assertSame('up', $r['trend']);
        $this->assertSame(1, $r['new_this_month'], 'the pending one is not a new subscriber yet');
        $this->assertSame(1, $r['canceled_this_month']);
        $this->assertSame(3, $r['overdue_invoices']);
        $this->assertSame(290.0, $r['overdue_amount']);
        $this->assertSame([['gateway' => 'asaas', 'invoices' => 2, 'amount' => 200.0], ['gateway' => 'manual', 'invoices' => 1, 'amount' => 90.0]], $r['overdue_by_gateway']);
        $this->assertCount(6, $r['months']);
        $this->assertCount(2, app(\App\Services\Analytics\PlatformRevenue::class)->report(0)['months']);
        $this->assertCount(24, app(\App\Services\Analytics\PlatformRevenue::class)->report(99)['months']);
    }

    public function test_platform_revenue_empty_and_down_trend(): void
    {
        $r = app(\App\Services\Analytics\PlatformRevenue::class)->report();
        $this->assertSame([0.0, null, null, 0], [$r['mrr'], $r['change_pct'], $r['trend'], $r['overdue_invoices']]);
        $p = $this->plan('basic', 100);
        $s = $this->sub($p, 'active');
        $this->invoice($s, $p, 'paid', 20000, ['paid_at' => now()->subMonthNoOverflow()]);
        $this->invoice($s, $p, 'paid', 10000, ['paid_at' => now()]);
        $r = app(\App\Services\Analytics\PlatformRevenue::class)->report();
        $this->assertSame([-50.0, 'down'], [$r['change_pct'], $r['trend']]);
    }

    public function test_platform_revenue_is_for_administrators_only(): void
    {
        $this->plan('basic', 100);
        // REST
        Sanctum::actingAs($this->owner);
        $this->getJson('/api/v1/admin/revenue')->assertOk()->assertJsonStructure(['data' => ['mrr', 'months']]);
        $this->tool('admin_get_revenue_report')->assertOk()->assertJsonStructure(['result' => ['data' => ['mrr']]]);
        $member = User::create(['name' => 'M', 'email' => 'm@t.dev', 'username' => 'm', 'password' => 'x'])->fresh();
        Sanctum::actingAs($member);
        $this->getJson('/api/v1/admin/revenue')->assertForbidden();
        $this->postJson('/api/v1/tools/call', ['name' => 'admin_get_revenue_report'])->assertStatus(403);
        // page
        $this->assertArrayNotHasKey('revenue', ReportCatalog::visibleTo($member));
        $this->assertArrayHasKey('revenue', ReportCatalog::visibleTo($this->owner));
        $this->actingAs($member)->getJson('/reports/data/revenue')->assertNotFound();
        $this->actingAs($member)->get('/reports')->assertOk()->assertDontSee('Platform revenue')->assertDontSee('Billing (administrators)');
        $this->actingAs($this->owner)->getJson('/reports/data/revenue')->assertOk()->assertJsonStructure(['headline', 'chart', 'rows']);
        $this->actingAs($this->owner)->get('/reports')->assertSee('Platform revenue');
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        app(ReportCatalog::class)->build('revenue', $member);
    }

    // boundaries found by mutation testing ──────────────────────────────────

    private function bulkJobs(int $ok, int $failed, $at): void
    {
        $c = $this->contact();
        for ($i = 0; $i < $ok; $i++) {
            $this->job(1, $c, 'processado', 'sent', $at);
        }
        for ($i = 0; $i < $failed; $i++) {
            $this->job(1, $c, 'erro', 'error', $at);
        }
    }

    public function test_campaign_with_no_answers_is_not_the_best_and_limit_is_respected(): void
    {
        DB::table('campaign')->insert([['id' => 1, 'name' => 'A', 'user_id' => $this->owner->id], ['id' => 2, 'name' => 'B', 'user_id' => $this->owner->id]]);
        $this->job(1, $this->contact(), 'processado', 'sent');
        $this->job(2, $this->contact(), 'processado', 'sent');
        $svc = app(\App\Services\Analytics\CampaignPerformance::class);
        $this->assertNull($svc->report($this->owner->id)['best'], 'nobody answered: no best campaign');
        $this->assertCount(1, $svc->report($this->owner->id, null, 1)['list']);
        $this->assertCount(2, $svc->report($this->owner->id, null, 500)['list']);
        $this->assertSame(0.0, $svc->report($this->owner->id)['answer_pct']);
        $this->assertSame('0%', $this->card('campaigns')['headline']);
        $this->assertNull($this->card('campaigns')['note']);
    }

    public function test_send_health_boundaries(): void
    {
        $svc = app(\App\Services\Analytics\SendHealth::class);
        $this->bulkJobs(95, 5, now()); // exactly 5% in the only week
        $r = $svc->report($this->owner->id);
        $this->assertSame([5.0, 'medium', null], [$r['latest_failure_pct'], $r['risk'], $r['trend']], 'a single week has no trend; 5% is already medium');

        DB::table('whatsapp_job')->delete();
        $this->bulkJobs(93, 7, now()->subWeek());
        $this->bulkJobs(95, 5, now()); // 7% -> 5%: exactly 2 points better is still stable
        $this->assertSame('stable', $svc->report($this->owner->id)['trend']);
        DB::table('whatsapp_job')->delete();
        $this->bulkJobs(95, 5, now()->subWeek());
        $this->bulkJobs(93, 7, now()); // 5% -> 7%: exactly 2 points worse is still stable
        $this->assertSame('stable', $svc->report($this->owner->id)['trend']);
        DB::table('whatsapp_job')->delete();
        $this->bulkJobs(100, 0, now()->subWeek());
        $this->bulkJobs(90, 10, now()); // 10% is high
        $r = $svc->report($this->owner->id);
        $this->assertSame(['high', 'worsening'], [$r['risk'], $r['trend']]);
        DB::table('whatsapp_job')->delete();
        $this->bulkJobs(70, 30, now()->subWeek());
        $this->bulkJobs(95, 5, now());
        $this->assertSame('improving', $svc->report($this->owner->id)['trend']);
    }

    public function test_a_reply_at_the_same_second_as_the_send_counts_as_an_answer(): void
    {
        $at = now()->subDay()->setTime(9, 0);
        for ($i = 0; $i < 3; $i++) {
            $c = $this->contact();
            $this->job(1, $c, 'processado', 'sent', $at);
            $this->msg($this->chat($c), false, $at);
        }
        $this->assertSame(100.0, app(\App\Services\Analytics\BestSendWindow::class)->report($this->owner->id)['by_hour'][9]['answer_pct']);
    }

    public function test_sales_cycle_boundaries(): void
    {
        $c = $this->contact();
        $svc = app(\App\Services\Analytics\SalesCycle::class);
        $won = function (int $ago, float $cycle, $closed = null) use ($c) {
            $closed ??= now()->subDays($ago);
            $this->deal($c, 'won', 10, ['created_at' => $closed->copy()->subHours((int) round($cycle * 24)), 'closed_at' => $closed]);
        };
        $won(0, 1, now()->subDays(180)->startOfDay()); // closed exactly when the current period starts
        $this->assertSame(1, $svc->report($this->owner->id)['won'], 'the first instant of the period belongs to it');

        DB::table('deals')->delete();
        $won(200, 20);
        $won(1, 19);
        $this->assertSame([-5.0, 'faster'], [$svc->report($this->owner->id)['change_pct'], $svc->report($this->owner->id)['trend']]);
        DB::table('deals')->delete();
        $won(200, 20);
        $won(1, 21);
        $this->assertSame([5.0, 'slower'], [$svc->report($this->owner->id)['change_pct'], $svc->report($this->owner->id)['trend']]);
        DB::table('deals')->delete();
        $won(200, 20);
        $won(1, 20.5);
        $this->assertSame('stable', $svc->report($this->owner->id)['trend']);
        DB::table('deals')->delete();
        $won(200, 0); // same-day wins before: no base to compare with, and no division by zero
        $won(1, 10);
        $this->assertNull($svc->report($this->owner->id)['change_pct']);
        $this->assertNull($svc->report($this->owner->id)['trend']);
    }

    public function test_seller_top_is_an_assigned_person_with_a_win(): void
    {
        $bia = User::create(['name' => 'Bia', 'email' => 'b@t.dev', 'username' => 'b', 'password' => 'x'])->fresh();
        $zed = User::create(['name' => 'Zed', 'email' => 'z@t.dev', 'username' => 'z', 'password' => 'x'])->fresh();
        $c = $this->contact();
        $this->deal($c, 'lost', 10, ['assigned_to' => $zed->id]);
        $svc = app(\App\Services\Analytics\SellerRanking::class);
        $this->assertNull($svc->report($this->owner->id)['top'], 'Zed only lost');
        $this->deal($c, 'won', 5000); // nobody owns this one
        $this->deal($c, 'won', 10, ['assigned_to' => $bia->id]);
        $this->assertSame('Bia', $svc->report($this->owner->id)['top'], 'the unassigned line is bigger but is not a person');
    }

    public function test_platform_revenue_primary_currency_follows_money_and_boundaries(): void
    {
        $brl = $this->plan('brl', 10000, 90000); // yearly = 75.00 a month
        $usd = $this->plan('usd', 5000, null, 'USD');
        $this->sub($brl, 'active', 'monthly');
        $this->sub($brl, 'active', 'yearly');
        $s = $this->sub($usd, 'active');
        $this->invoice($s, $usd, 'paid', 100000, ['paid_at' => now(), 'currency' => 'USD', 'credit_cents' => 40000]);
        $this->invoice($s, $brl, 'paid', 20000, ['paid_at' => now()]);
        $this->invoice($s, $brl, 'open', 10000, ['due_at' => now()->subDay(), 'credit_cents' => 4000, 'gateway' => 'asaas']);
        $r = app(\App\Services\Analytics\PlatformRevenue::class)->report();
        $this->assertSame('USD', $r['currency'], 'USD cashed 600 + 50 of MRR against 200 + 175 in BRL');
        $this->assertSame(['BRL'], $r['other_currencies']);
        $this->assertSame(50.0, $r['mrr']);
        $this->assertSame(600.0, $r['revenue_this_month'], 'the credit is deducted');
        $this->assertSame(0, $r['overdue_invoices'], 'overdue figures are in the main currency only');

        DB::table('invoices')->delete();
        DB::table('subscriptions')->delete();
        $this->sub($brl, 'active', 'monthly');
        $this->sub($brl, 'active', 'yearly');
        $this->sub($brl, 'active', 'yearly');
        $this->invoice($s, $brl, 'open', 10000, ['due_at' => now()->subDay(), 'credit_cents' => 4000, 'gateway' => 'asaas']);
        $r = app(\App\Services\Analytics\PlatformRevenue::class)->report();
        $this->assertSame(250.0, $r['mrr'], '100 monthly + 2 x (900.00 / 12) for the yearly ones');
        $this->assertSame(60.0, $r['overdue_amount'], 'credit is deducted from what is owed');
    }

    public function test_platform_revenue_flat_month(): void
    {
        $p = $this->plan('flat', 100);
        $s = $this->sub($p, 'active');
        $this->invoice($s, $p, 'paid', 10000, ['paid_at' => now()->subMonthNoOverflow()]);
        $this->invoice($s, $p, 'paid', 10000, ['paid_at' => now()]);
        $r = app(\App\Services\Analytics\PlatformRevenue::class)->report();
        $this->assertSame([0.0, 'flat'], [$r['change_pct'], $r['trend']]);
    }

    public function test_platform_revenue_main_currency_uses_net_cash(): void
    {
        $brl = $this->plan('brl2', 10000);
        $usd = $this->plan('usd2', 100, null, 'USD');
        $this->sub($brl, 'active');
        $s = $this->sub($usd, 'active');
        $this->invoice($s, $usd, 'paid', 100000, ['paid_at' => now(), 'currency' => 'USD', 'credit_cents' => 95000]); // 50 net, 1000 gross
        $this->invoice($s, $brl, 'paid', 20000, ['paid_at' => now()]);
        $this->assertSame('BRL', app(\App\Services\Analytics\PlatformRevenue::class)->report()['currency'], 'BRL 300 beats USD 51 once the credit is deducted');
    }

    public function test_card_notes_for_zero_and_missing_changes(): void
    {
        $this->assertNull($this->card('revenue')['note'], 'no revenue last month: no change to quote');
        $p = $this->plan('n0', 100);
        $s = $this->sub($p, 'active');
        $this->invoice($s, $p, 'paid', 10000, ['paid_at' => now()->subMonthNoOverflow()]);
        $this->invoice($s, $p, 'paid', 10000, ['paid_at' => now()]);
        $this->assertSame('0% · flat', $this->card('revenue')['note']);

        $c = $this->contact();
        foreach ([200, 1] as $ago) {
            $closed = now()->subDays($ago);
            $this->deal($c, 'won', 10, ['created_at' => $closed->copy()->subDays(20), 'closed_at' => $closed]);
        }
        $this->assertSame('0% · stable', $this->card('cycle')['note']);
        $this->assertNull($this->card('health')['rows'][0][6], 'a week without messages shows no rate');
    }

    public function test_send_health_does_not_open_with_empty_weeks(): void
    {
        $svc = app(\App\Services\Analytics\SendHealth::class);
        $this->assertCount(4, $svc->report($this->owner->id)['weeks'], 'nothing sent: only the last 4 weeks');
        $this->assertCount(4, $svc->report($this->owner->id, 90)['weeks'], 'nothing sent in a long window: only the last 4 weeks');
        $c = $this->contact();
        $this->job(1, $c, 'processado', 'sent', now()->subWeeks(3));
        $weeks = $svc->report($this->owner->id, 90)['weeks'];
        $this->assertCount(4, $weeks, 'from the first week with messages (3 weeks ago) to this one');
        $this->assertSame(now()->subWeeks(3)->startOfWeek()->toDateString(), $weeks[0]['week']);
        $this->assertSame(1, $weeks[0]['messages']);
        DB::table('consent_logs')->insert(['user_id' => $this->owner->id, 'contact_id' => $c->id, 'action' => 'revoked', 'source' => 'keyword', 'created_at' => now()->subWeeks(6)]);
        $weeks = $svc->report($this->owner->id, 90)['weeks'];
        $this->assertSame(now()->subWeeks(6)->startOfWeek()->toDateString(), $weeks[0]['week'], 'a week with only an opt-out is not empty');
        $this->assertCount(7, $weeks);
    }
}
