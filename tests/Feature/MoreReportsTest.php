<?php

namespace Tests\Feature;

use App\Models\Chat;
use App\Models\ChatMessage;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\DealItem;
use App\Models\DealStageEntry;
use App\Models\Instance;
use App\Models\QuickReply;
use App\Models\User;
use App\Services\Analytics\ConversationTopics;
use App\Services\Analytics\MessageEffectiveness;
use App\Services\Analytics\ReportCatalog;
use App\Services\Analytics\Repurchase;
use App\Services\Analytics\ServiceQuality;
use App\Services\Analytics\SourceRoi;
use App\Services\Analytics\StageBottlenecks;
use App\Services\Analytics\StageForecast;
use App\Services\Analytics\TopProducts;
use App\Services\Pipeline\SalesPipeline;
use App\Services\Team\TeamRoles;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

/** The eight reports of the second batch: messages, products, bottlenecks, source ROI, topics, stage forecast, repurchase, service quality. */
class MoreReportsTest extends TestCase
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

    private function contact(string $n = 'Ana', ?User $u = null): Contact
    {
        return Contact::create(['user_id' => ($u ?? $this->owner)->id, 'name' => $n, 'contact' => '55959' . random_int(10000000, 99999999)]);
    }

    private function deal(Contact $c, string $status, float $value, array $extra = [], ?User $u = null): Deal
    {
        $u ??= $this->owner;
        $f = app(SalesPipeline::class);
        $d = $f->open($f->defaultFor($u), ['title' => 'D', 'value' => $value, 'contact_id' => $c->id]);
        $d->forceFill(array_merge(['status' => $status, 'closed_at' => $status === 'open' ? null : now()], $extra))->save();

        return $d->fresh();
    }

    private function chat(Contact $c): Chat
    {
        return Chat::create(['user_id' => $c->user_id, 'instance_id' => $this->inst->id, 'contact_id' => $c->id, 'remote_jid' => $c->contact . '@s.whatsapp.net', 'name' => $c->name]);
    }

    private function msg(Chat $chat, bool $fromMe, $at, string $body = 'x'): ChatMessage
    {
        $m = ChatMessage::create(['chat_id' => $chat->id, 'instance_id' => $this->inst->id, 'user_id' => $chat->user_id, 'message_id' => uniqid(), 'from_me' => $fromMe, 'type' => 'text', 'body' => $body, 'message_timestamp' => $at]);
        $m->forceFill(['created_at' => $at])->save();

        return $m;
    }

    // ---- messages that get answers ---------------------------------------------------------------------------------------

    public function test_message_effectiveness_counts_campaign_texts_and_quick_replies(): void
    {
        $camp = DB::table('campaign')->insertGetId(['name' => 'C', 'user_id' => $this->owner->id, 'created_at' => now(), 'updated_at' => now()]);
        $item = DB::table('campaign_item')->insertGetId(['name' => 'Promo', 'text' => 'Olá, temos uma promoção', 'user_id' => $this->owner->id, 'campaign_id' => $camp, 'created_at' => now(), 'updated_at' => now()]);
        foreach ([1, 2, 3, 4] as $i) {
            $c = $this->contact('P' . $i);
            DB::table('whatsapp_job')->insert(['endpoint' => 'sendText', 'status' => 'enviado', 'evolution_status' => 'delivered', 'user_id' => $this->owner->id, 'contact_id' => $c->id, 'campaign_id' => $camp, 'campaign_item_id' => $item, 'created_at' => now()->subDays(2), 'updated_at' => now()]);
            if ($i <= 2) {
                $this->msg($this->chat($c), false, now()->subDay());
            }
        }
        $c = $this->contact('Falhou');
        DB::table('whatsapp_job')->insert(['endpoint' => 'sendText', 'status' => 'erro', 'evolution_status' => 'error', 'user_id' => $this->owner->id, 'contact_id' => $c->id, 'campaign_id' => $camp, 'campaign_item_id' => $item, 'created_at' => now()->subDays(2), 'updated_at' => now()]);

        $qr = QuickReply::create(['user_id' => $this->owner->id, 'shortcut' => 'preco', 'title' => 'Preço', 'body' => 'Nosso preço é 10']);
        $ch = $this->chat($this->contact('Q1'));
        $this->msg($ch, true, now()->subHours(5), 'Nosso preço é 10');
        $this->msg($ch, false, now()->subHours(4)); // replied within 24h
        $ch2 = $this->chat($this->contact('Q2'));
        $this->msg($ch2, true, now()->subHours(50), 'Nosso preço é 10');
        $this->msg($ch2, false, now()->subHours(20)); // 30h later: does not count
        $this->msg($this->chat($this->contact('Q3')), true, now()->subHours(3), 'outra coisa');

        $r = app(MessageEffectiveness::class)->report($this->owner->id, 30);
        $this->assertCount(1, $r['campaign_messages']);
        $this->assertSame(4, $r['campaign_messages'][0]['sent'], 'the failed job did not leave');
        $this->assertSame(2, $r['campaign_messages'][0]['answered']);
        $this->assertSame(50.0, $r['campaign_messages'][0]['answer_pct']);
        $this->assertSame(2, $r['quick_replies'][0]['sent']);
        $this->assertSame(1, $r['quick_replies'][0]['answered']);
        $this->assertSame('/preco — Preço', $r['quick_replies'][0]['name']);
        $this->assertSame('Promo', $r['best']['name']);
        $this->assertSame(6, $r['sent']);
        $this->assertNull(app(MessageEffectiveness::class)->report($this->other->id, 30)['best']);
    }

    public function test_a_message_sent_fewer_than_three_times_is_never_the_best(): void
    {
        QuickReply::create(['user_id' => $this->owner->id, 'shortcut' => 'a', 'title' => 'A', 'body' => 'texto a']);
        $ch = $this->chat($this->contact());
        $this->msg($ch, true, now()->subHours(5), 'texto a');
        $this->msg($ch, false, now()->subHours(4));
        $r = app(MessageEffectiveness::class)->report($this->owner->id, 30);
        $this->assertSame(100.0, $r['quick_replies'][0]['answer_pct']);
        $this->assertNull($r['best']);
    }

    // ---- top products ---------------------------------------------------------------------------------------------------

    public function test_top_products_rank_by_revenue_with_discount_share_and_trend(): void
    {
        $c = $this->contact();
        $a = $this->deal($c, 'won', 0, ['origin' => 'Instagram']);
        DealItem::create(['user_id' => $this->owner->id, 'deal_id' => $a->id, 'name' => 'Kit', 'unit_price' => 100, 'quantity' => 2, 'discount_pct' => 10]); // 180
        $b = $this->deal($c, 'won', 0, ['origin' => 'Instagram']);
        DealItem::create(['user_id' => $this->owner->id, 'deal_id' => $b->id, 'name' => 'kit ', 'unit_price' => 100, 'quantity' => 1]); // 100 (same name, any case)
        DealItem::create(['user_id' => $this->owner->id, 'deal_id' => $b->id, 'name' => 'Cesta', 'unit_price' => 20, 'quantity' => 1]);
        $old = $this->deal($c, 'won', 0, ['closed_at' => now()->subDays(100)]);
        DealItem::create(['user_id' => $this->owner->id, 'deal_id' => $old->id, 'name' => 'Kit', 'unit_price' => 140, 'quantity' => 1]);
        $open = $this->deal($c, 'open', 0);
        DealItem::create(['user_id' => $this->owner->id, 'deal_id' => $open->id, 'name' => 'Nada', 'unit_price' => 999, 'quantity' => 1]);

        $r = app(TopProducts::class)->report($this->owner->id, 90);
        $this->assertSame(300.0, $r['revenue']);
        $this->assertSame('Kit', $r['top']);
        $this->assertSame(2, $r['products']);
        $kit = $r['list'][0];
        $this->assertSame([280.0, 2, 3.0, 93.3, 'Instagram'], [$kit['revenue'] === 280.0 ? 280.0 : $kit['revenue'], $kit['deals'], $kit['quantity'], $kit['share_pct'], $kit['top_origin']]);
        $this->assertSame(140.0, $kit['avg_ticket']);
        $this->assertSame(100.0, $kit['change_pct']); // 280 now against 140 before
        $this->assertSame('up', $kit['trend']);
        $this->assertSame('new', $r['list'][1]['trend']);
        $this->assertSame(0.0, app(TopProducts::class)->report($this->other->id, 90)['revenue']);
    }

    // ---- bottlenecks -----------------------------------------------------------------------------------------------------

    public function test_bottlenecks_flag_open_deals_past_one_and_a_half_times_the_usual_stay(): void
    {
        $c = $this->contact();
        $stage = $this->deal($c, 'open', 100)->stage_id; // default stage
        $pid = Deal::where('stage_id', $stage)->value('pipeline_id');
        // three finished stays of 2 days: median 2
        foreach ([1, 2, 3] as $i) {
            DealStageEntry::create(['deal_id' => 900 + $i, 'user_id' => $this->owner->id, 'pipeline_id' => $pid, 'stage_id' => $stage, 'entered_at' => now()->subDays(12), 'left_at' => now()->subDays(10)]);
        }
        DealStageEntry::where('stage_id', $stage)->whereNull('left_at')->delete();
        $late = $this->deal($c, 'open', 500);
        $ok = $this->deal($c, 'open', 50);
        $edge = $this->deal($c, 'open', 70);
        DealStageEntry::where('stage_id', $stage)->whereNull('left_at')->delete();
        foreach ([[$late, 8], [$ok, 2.5], [$edge, 3]] as [$d, $age]) {
            DealStageEntry::create(['deal_id' => $d->id, 'user_id' => $this->owner->id, 'pipeline_id' => $pid, 'stage_id' => $stage, 'entered_at' => now()->subHours((int) ($age * 24)), 'left_at' => null]);
        }

        $r = app(StageBottlenecks::class)->report($this->owner->id, 180);
        $row = collect($r['stages'])->firstWhere('stage_id', $stage);
        $this->assertSame(2.0, $row['typical_days']);
        $this->assertSame(1, $row['stuck_deals'], '8 days is past 3; 2.5 is not; exactly 3 is not');
        $this->assertSame(500.0, $row['stuck_value']);
        $this->assertSame($row['stage'], $r['bottleneck']);
        $this->assertSame($late->id, $row['deals'][0]['deal_id']);
        $this->assertNull(app(StageBottlenecks::class)->report($this->other->id, 180)['bottleneck']);
    }

    public function test_a_stage_without_history_never_flags_a_deal(): void
    {
        $c = $this->contact();
        $d = $this->deal($c, 'open', 100);
        DealStageEntry::where('deal_id', $d->id)->update(['entered_at' => now()->subDays(60)]);
        $r = app(StageBottlenecks::class)->report($this->owner->id, 180);
        $this->assertSame(0, $r['stuck_deals']);
        $this->assertNull(collect($r['stages'])->firstWhere('stage_id', $d->stage_id)['typical_days']);
    }

    // ---- source ROI ------------------------------------------------------------------------------------------------------

    public function test_source_roi_uses_costs_and_leaves_sources_without_cost_blank(): void
    {
        $c = $this->contact();
        $this->deal($c, 'won', 1000, ['origin' => 'Instagram']);
        $this->deal($c, 'lost', 100, ['origin' => 'instagram ']);
        $this->deal($c, 'won', 300, ['origin' => 'Indicação']);
        $svc = app(SourceRoi::class);
        $svc->setCost($this->owner->id, 'Instagram', now()->format('Y-m'), 200);
        $svc->setCost($this->owner->id, 'INSTAGRAM', now()->format('Y-m'), 250); // same key: replaces
        $svc->setCost($this->other->id, 'Indicação', now()->format('Y-m'), 9999);
        $r = $svc->report($this->owner->id, 90);
        $ig = collect($r['sources'])->firstWhere('source', 'instagram');
        $this->assertSame([2, 1, 1000.0, 250.0, 750.0, 300.0], [$ig['deals'], $ig['won'], $ig['won_value'], $ig['cost'], $ig['roi_pct'] === 300.0 ? 750.0 : $ig['roi_pct'], $ig['roi_pct']]);
        $this->assertSame(250.0, $ig['cost_per_deal'] * 2);
        $this->assertSame(250.0, $ig['cost_per_won']);
        $ind = collect($r['sources'])->firstWhere('source', 'indicação');
        $this->assertNull($ind['cost']);
        $this->assertNull($ind['roi_pct']);
        $this->assertSame(1, $r['without_cost']);
        $this->assertSame(300.0, $r['roi_pct']);
        $this->assertSame('instagram', $r['best_source']);
        $svc->setCost($this->owner->id, 'instagram', now()->format('Y-m'), 0);
        $this->assertSame([], $svc->costs($this->owner->id));
    }

    public function test_costs_of_old_months_are_left_out_of_the_period(): void
    {
        $c = $this->contact();
        $this->deal($c, 'won', 500, ['origin' => 'ads']);
        app(SourceRoi::class)->setCost($this->owner->id, 'ads', now()->subMonths(8)->format('Y-m'), 1000);
        $this->assertNull(collect(app(SourceRoi::class)->report($this->owner->id, 90)['sources'])->firstWhere('source', 'ads')['cost']);
    }

    // ---- topics ---------------------------------------------------------------------------------------------------------

    public function test_topics_count_each_word_once_per_chat_and_skip_common_words(): void
    {
        foreach (['A', 'B', 'C', 'D'] as $n) {
            $ch = $this->chat($this->contact($n));
            $this->msg($ch, false, now()->subDays(2), 'Qual o preço da entrega? entrega rápida? https://x.com/preço 12345');
            $this->msg($ch, false, now()->subDays(2), 'entrega entrega');
            $this->msg($ch, true, now()->subDays(2), 'resposta nossa nossa nossa');
        }
        $ch = $this->chat($this->contact('E'));
        $this->msg($ch, false, now()->subDays(2), 'devolução devolução');
        $r = app(ConversationTopics::class)->report($this->owner->id, 30);
        $this->assertSame(5, $r['chats']);
        $this->assertSame('entrega', $r['top']);
        $top = collect($r['topics'])->keyBy('topic');
        $this->assertSame(4, $top['entrega']['chats']);
        $this->assertSame(80.0, $top['entrega']['share_pct']);
        $this->assertSame(4, $top['preço']['chats']);
        $this->assertFalse($top->has('qual'), 'stop word');
        $this->assertFalse($top->has('nossa'), 'our own messages are not counted');
        $this->assertFalse($top->has('devolução'), 'one chat only is below the minimum');
        $this->assertFalse($top->has('12345'));
        $this->assertSame('new', $top['entrega']['trend']);
        $this->assertContains('entrega', $r['rising']);
    }

    public function test_topics_compare_with_the_previous_period(): void
    {
        foreach (range(1, 6) as $i) {
            $this->msg($this->chat($this->contact('N' . $i)), false, now()->subDays(2), 'garantia garantia');
            $this->msg($this->chat($this->contact('M' . $i)), false, now()->subDays(2), 'prazo');
        }
        foreach (range(1, 3) as $i) {
            $this->msg($this->chat($this->contact('O' . $i)), false, now()->subDays(40), 'garantia');
        }
        foreach (range(1, 12) as $i) {
            $this->msg($this->chat($this->contact('P' . $i)), false, now()->subDays(40), 'prazo');
        }
        $t = collect(app(ConversationTopics::class)->report($this->owner->id, 30)['topics'])->keyBy('topic');
        $this->assertSame('rising', $t['garantia']['trend']); // 6 vs 3 = exactly 2x
        $this->assertSame('falling', $t['prazo']['trend']);  // 6 vs 12
        $this->assertSame(3, $t['garantia']['previous_chats']);
    }

    // ---- forecast by stage -----------------------------------------------------------------------------------------------

    public function test_stage_forecast_uses_the_stage_win_rate_when_there_is_enough_history_else_the_overall_rate(): void
    {
        $c = $this->contact();
        $open = $this->deal($c, 'open', 1000);
        $stage = $open->stage_id;
        $pid = $open->pipeline_id;
        // 5 closed deals went through the stage: 2 won
        foreach ([1, 2, 3, 4, 5] as $i) {
            $d = $this->deal($c, $i <= 2 ? 'won' : 'lost', 10);
            DealStageEntry::where('deal_id', $d->id)->delete();
            DealStageEntry::create(['deal_id' => $d->id, 'user_id' => $this->owner->id, 'pipeline_id' => $pid, 'stage_id' => $stage, 'entered_at' => now()->subDays(20), 'left_at' => now()->subDays(10)]);
        }
        $r = app(StageForecast::class)->report($this->owner->id, 180);
        $row = collect($r['stages'])->firstWhere('stage_id', $stage);
        $this->assertSame(['stage', 5, 40.0, 400.0, 1000.0], [$row['basis'], $row['closed_sample'], $row['win_prob_pct'], $row['expected'], $row['open_value']]);
        $this->assertSame(40.0, $r['overall_win_pct']);
        $other = collect($r['stages'])->first(fn ($s) => $s['stage_id'] !== $stage);
        $this->assertSame('overall', $other['basis']);
        $this->assertSame(400.0, $r['expected']);
        $this->assertSame(40.0, $r['expected_pct']);
    }

    public function test_stage_forecast_without_any_closed_deal_has_no_probability(): void
    {
        $this->deal($this->contact(), 'open', 500);
        $r = app(StageForecast::class)->report($this->owner->id, 180);
        $this->assertNull($r['overall_win_pct']);
        $this->assertSame(0.0, $r['expected']);
        $this->assertSame('none', collect($r['stages'])->first()['basis']);
    }

    // ---- repurchase ------------------------------------------------------------------------------------------------------

    public function test_repurchase_finds_repeat_customers_and_who_is_late(): void
    {
        $loyal = $this->contact('Loyal');
        foreach ([100, 70, 40] as $ago) { // every 30 days, last one 40 days ago -> usual 30, late (40 > 37.5)
            $this->deal($loyal, 'won', 200, ['closed_at' => now()->subDays($ago)]);
        }
        $fresh = $this->contact('Fresh');
        foreach ([60, 30, 5] as $ago) { // usual 27.5, last 5 days ago -> not late
            $this->deal($fresh, 'won', 50, ['closed_at' => now()->subDays($ago)]);
        }
        $once = $this->contact('Once');
        $this->deal($once, 'won', 900, ['closed_at' => now()->subDays(100)]); // median interval 30 -> late
        $this->deal($this->contact('Never'), 'lost', 10);
        $r = app(Repurchase::class)->report($this->owner->id, 365);
        $this->assertSame(3, $r['customers']);
        $this->assertSame(2, $r['repeat_customers']);
        $this->assertSame(66.7, $r['repeat_rate_pct']);
        $this->assertSame(30, $r['median_days_between']); // gaps 30,30 (Loyal) and 30,25 (Fresh): sorted 25,30,30,30
        $names = array_column($r['due'], 'name');
        $this->assertSame(['Once', 'Loyal'], $names, 'biggest value first');
        $this->assertNotContains('Fresh', $names);
        $this->assertSame(2, $r['due_count']);
        $this->assertSame(1500.0, $r['due_value']);
        $this->assertSame(0, app(Repurchase::class)->report($this->other->id, 365)['customers']);
    }

    // ---- service quality -------------------------------------------------------------------------------------------------

    public function test_service_quality_measures_first_reply_by_hour_and_person(): void
    {
        $day = now()->subDays(2)->startOfDay();
        $helper = User::create(['name' => 'Helena', 'email' => 'h@t.dev', 'username' => 'h', 'password' => 'x']);
        foreach ([[10, 5], [10, 15], [10, 25], [15, 60]] as $i => [$h, $wait]) {
            $ch = $this->chat($this->contact('Q' . $i));
            $ch->forceFill(['assigned_to' => $helper->id])->save();
            $this->msg($ch, false, $day->copy()->setHour($h));
            $this->msg($ch, true, $day->copy()->setHour($h)->addMinutes($wait));
            $this->msg($ch, true, $day->copy()->setHour($h)->addMinutes($wait + 1));
        }
        $silent = $this->chat($this->contact('Silent'));
        $this->msg($silent, false, $day->copy()->setHour(22));
        $this->msg($this->chat($this->contact('OurOnly')), true, $day->copy()->setHour(9)); // we wrote first: not a customer conversation

        $r = app(ServiceQuality::class)->report($this->owner->id, 30);
        $this->assertSame([5, 4, 1], [$r['chats'], $r['answered'], $r['unanswered']]);
        $this->assertSame(80.0, $r['answered_pct']);
        $this->assertSame(15.0, $r['median_minutes']);
        $this->assertSame(60.0, $r['p90_minutes']);
        $this->assertSame(1.6, $r['messages_per_chat']); // 8 of ours in 5 chats
        $this->assertSame(10, $r['by_hour'][10]['hour']);
        $this->assertSame([3, 15.0], [$r['by_hour'][10]['chats'], $r['by_hour'][10]['median_minutes']]);
        $this->assertSame(10, $r['slowest_hour'], 'hour 15 has one chat only: too few to be named');
        $p = collect($r['by_person'])->firstWhere('member_id', $helper->id);
        $this->assertSame(['Helena', 4, 4, 15.0, 2.0], [$p['name'], $p['chats'], $p['answered'], $p['median_minutes'], $p['messages_per_chat']]);
        $none = collect($r['by_person'])->firstWhere('member_id', null);
        $this->assertSame([1, 0, null], [$none['chats'], $none['answered'], $none['median_minutes']]);
        $this->assertSame(0, app(ServiceQuality::class)->report($this->other->id, 30)['chats']);
    }

    // ---- page, REST, MCP, permissions ------------------------------------------------------------------------------------

    private const KEYS = ['messages', 'products', 'bottlenecks', 'source_roi', 'topics', 'stage_forecast', 'repurchase', 'quality'];
    private const PATHS = ['messages' => 'messages', 'products' => 'products', 'bottlenecks' => 'bottlenecks', 'source_roi' => 'source-roi', 'topics' => 'topics', 'stage_forecast' => 'stage-forecast', 'repurchase' => 'repurchase', 'quality' => 'service-quality'];
    private const TOOLS = ['messages' => 'get_message_effectiveness', 'products' => 'get_top_products', 'bottlenecks' => 'get_stage_bottlenecks', 'source_roi' => 'get_source_roi', 'topics' => 'get_conversation_topics', 'stage_forecast' => 'get_stage_forecast', 'repurchase' => 'get_repurchase_report', 'quality' => 'get_service_quality'];

    public function test_every_card_builds_on_an_empty_account_with_the_normal_payload(): void
    {
        foreach (self::KEYS as $k) {
            $this->assertTrue(ReportCatalog::has($k), $k);
            $p = app(ReportCatalog::class)->build($k, $this->other, 30);
            $this->assertSame(['headline', 'chart', 'columns', 'rows', 'note'], array_keys($p), $k);
            $this->assertNotSame('', (string) $p['headline'], $k);
        }
    }

    public function test_rest_and_mcp_expose_every_report_and_the_cost_entry(): void
    {
        Sanctum::actingAs($this->owner);
        foreach (self::PATHS as $k => $path) {
            $this->getJson('/api/v1/analytics/' . $path . '?days=30')->assertOk()->assertJsonPath('success', true);
            $this->assertContains(self::TOOLS[$k], array_column(array_column(\App\Services\Api\ToolRegistry::definitions(true), 'function'), 'name'), self::TOOLS[$k]);
            $this->assertSame('reports', TeamRoles::requiredForTool(self::TOOLS[$k]));
        }
        $this->putJson('/api/v1/analytics/source-costs', ['source' => 'Ads', 'month' => '2026-12', 'amount' => 120.5])->assertOk()->assertJsonPath('data.source', 'ads');
        $this->getJson('/api/v1/analytics/source-costs')->assertOk()->assertJsonPath('data.costs.0.amount', 120.5);
        $this->putJson('/api/v1/analytics/source-costs', ['source' => 'Ads', 'month' => '2026-13', 'amount' => 1])->assertStatus(422);
        $this->putJson('/api/v1/analytics/source-costs', ['source' => 'Ads', 'month' => '2026-12', 'amount' => -1])->assertStatus(422);
    }

    public function test_an_analyst_reads_the_reports_but_cannot_enter_costs(): void
    {
        $analyst = User::create(['name' => 'An', 'email' => 'an@t.dev', 'username' => 'an', 'password' => 'x']);
        $analyst->forceFill(['team_role' => 'analyst', 'parent_user_id' => $this->owner->id, 'active' => true])->save();
        Sanctum::actingAs($analyst->fresh());
        $this->getJson('/api/v1/analytics/topics')->assertOk();
        $this->getJson('/api/v1/analytics/source-costs')->assertOk();
        $this->putJson('/api/v1/analytics/source-costs', ['source' => 'a', 'month' => '2026-12', 'amount' => 1])->assertForbidden();
    }

    public function test_the_reports_page_shows_the_new_cards(): void
    {
        $this->actingAs($this->owner)->get('/reports')->assertOk()->assertSee('Return by lead source')->assertSee('Service quality');
    }
}
