<?php

namespace Tests\Feature;

use App\Models\AssignmentRule;
use App\Models\Chat;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Instance;
use App\Models\PriceList;
use App\Models\PriceListItem;
use App\Models\Product;
use App\Models\User;
use App\Services\Pipeline\DealItems;
use App\Services\Pipeline\Proposals;
use App\Services\Pipeline\SalesPipeline;
use App\Services\SalesOps\DiscountGuard;
use App\Services\SalesOps\LeadAssigner;
use App\Services\SalesOps\Tickets;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

class SalesOpsTest extends TestCase
{
    use CreatesTestSchema;

    private User $owner;
    private User $ana;
    private User $bia;
    private Instance $inst;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTestSchema();
        $this->owner = User::create(['name' => 'Acme', 'email' => 'o@t.dev', 'username' => 'o', 'password' => 'x'])->fresh();
        $this->owner->forceFill(['role' => 'admin'])->save();
        $this->ana = $this->member('ana', 'agent');
        $this->bia = $this->member('bia', 'agent');
        $this->inst = Instance::create(['user_id' => $this->owner->id, 'name' => 'n', 'instance_name' => '5595111', 'status' => 'connected']);
    }

    private function member(string $n, string $role): User
    {
        $u = User::create(['name' => $n, 'email' => "$n@t.dev", 'username' => $n, 'password' => 'x']);
        $u->forceFill(['parent_user_id' => $this->owner->id, 'team_role' => $role, 'active' => true])->save();

        return $u->fresh();
    }

    private function chat(string $number): Chat
    {
        $c = Contact::create(['user_id' => $this->owner->id, 'name' => $number, 'contact' => $number]);

        return Chat::create(['user_id' => $this->owner->id, 'instance_id' => $this->inst->id, 'remote_jid' => $number . '@s.whatsapp.net', 'phone' => $number, 'contact_id' => $c->id]);
    }

    private function deal(float $price = 100, float $disc = 0): Deal
    {
        $f = app(SalesPipeline::class);
        $c = Contact::create(['user_id' => $this->owner->id, 'name' => 'Cli', 'contact' => '5511900000000']);
        $d = $f->open($f->defaultFor($this->owner), ['title' => 'Venda', 'contact_id' => $c->id]);
        app(DealItems::class)->add($d, ['name' => 'Item', 'unit_price' => $price, 'quantity' => 1, 'discount_pct' => $disc]);

        return $d->fresh();
    }

    // ---- assignment

    public function test_round_robin_alternates_and_prefix_rule_wins_by_priority(): void
    {
        AssignmentRule::create(['user_id' => $this->owner->id, 'name' => 'Geral', 'priority' => 100, 'agents' => [$this->ana->id, $this->bia->id]]);
        $a = app(LeadAssigner::class);

        $ids = [];
        foreach (['5595900000001', '5595900000002', '5595900000003'] as $n) {
            $c = $this->chat($n);
            $a->assignChat($c);
            $ids[] = $c->assigned_to;
        }
        $this->assertSame([$this->ana->id, $this->bia->id, $this->ana->id], $ids);

        AssignmentRule::create(['user_id' => $this->owner->id, 'name' => 'SP', 'priority' => 1, 'match_prefix' => '5511', 'agents' => [$this->bia->id]]);
        $c = $this->chat('5511988887777');
        $a->assignChat($c);
        $this->assertSame($this->bia->id, $c->assigned_to);
    }

    public function test_least_loaded_and_inactive_members_are_skipped(): void
    {
        $r = AssignmentRule::create(['user_id' => $this->owner->id, 'name' => 'L', 'strategy' => 'least_loaded', 'agents' => [$this->ana->id, $this->bia->id]]);
        Chat::create(['user_id' => $this->owner->id, 'instance_id' => $this->inst->id, 'remote_jid' => 'x@s.whatsapp.net', 'assigned_to' => $this->ana->id]);
        $this->assertSame($this->bia->id, app(LeadAssigner::class)->pick($r));

        $this->bia->forceFill(['active' => false])->save();
        $this->assertSame($this->ana->id, app(LeadAssigner::class)->pick($r->fresh()));
    }

    public function test_incoming_message_assigns_new_chat_through_the_recorder(): void
    {
        AssignmentRule::create(['user_id' => $this->owner->id, 'name' => 'G', 'agents' => [$this->ana->id]]);
        $chat = $this->chat('5595911112222');
        $msg = \App\Models\ChatMessage::create(['chat_id' => $chat->id, 'instance_id' => $this->inst->id, 'user_id' => $this->owner->id, 'message_id' => 'm1', 'from_me' => false, 'type' => 'text', 'body' => 'oi', 'status' => 'received', 'message_timestamp' => now()]);
        app(\App\Services\Chat\ChatMessageRecorder::class)->touchChat($chat, $msg, true);

        $this->assertSame($this->ana->id, $chat->fresh()->assigned_to);
    }

    public function test_unanswered_conversations_move_to_the_next_person(): void
    {
        $r = AssignmentRule::create(['user_id' => $this->owner->id, 'name' => 'F', 'agents' => [$this->ana->id, $this->bia->id], 'fallback_hours' => 2]);
        $waiting = $this->chat('5595900000010');
        $waiting->update(['assigned_to' => $this->ana->id, 'assigned_at' => now()->subHours(3), 'last_message_from_me' => false]);
        $fresh = $this->chat('5595900000011');
        $fresh->update(['assigned_to' => $this->ana->id, 'assigned_at' => now()->subMinutes(10), 'last_message_from_me' => false]);

        $this->assertSame(1, app(LeadAssigner::class)->reassignStale());
        $this->assertSame($this->bia->id, $waiting->fresh()->assigned_to);
        $this->assertSame($this->ana->id, $fresh->fresh()->assigned_to);
    }

    // ---- price lists

    public function test_price_list_tiers_default_and_deal_items_use_them(): void
    {
        $p = Product::create(['user_id' => $this->owner->id, 'name' => 'Cafe', 'price' => 100, 'active' => true]);
        $list = PriceList::create(['user_id' => $this->owner->id, 'name' => 'Atacado']);
        PriceListItem::create(['price_list_id' => $list->id, 'product_id' => $p->id, 'price' => 90, 'min_qty' => 1]);
        PriceListItem::create(['price_list_id' => $list->id, 'product_id' => $p->id, 'price' => 70, 'min_qty' => 10]);
        $c = Contact::create(['user_id' => $this->owner->id, 'name' => 'Loja', 'contact' => '5511911110000', 'price_list_id' => $list->id]);

        $book = app(\App\Services\SalesOps\PriceBook::class);
        $this->assertSame(100.0, $book->priceFor($p)['price']);
        $this->assertSame(90.0, $book->priceFor($p, $c, 3)['price']);
        $this->assertSame(70.0, $book->priceFor($p, $c, 10)['price']);
        $this->assertSame('tier', $book->priceFor($p, $c, 10)['source']);

        $f = app(SalesPipeline::class);
        $deal = $f->open($f->defaultFor($this->owner), ['title' => 'T', 'contact_id' => $c->id]);
        $item = app(DealItems::class)->add($deal, ['product_id' => $p->id, 'quantity' => 12]);
        $this->assertSame(70.0, (float) $item->unit_price);

        PriceList::where('id', $list->id)->update(['is_default' => true, 'discount_pct' => 20]);
        $other = Product::create(['user_id' => $this->owner->id, 'name' => 'Cha', 'price' => 50, 'active' => true]);
        $this->assertSame(40.0, $book->priceFor($other)['price']);
    }

    // ---- discounts

    public function test_proposal_with_high_discount_is_blocked_until_approved(): void
    {
        $deal = $this->deal(100, 25);
        $proposal = app(Proposals::class)->createFor($deal);
        $guard = app(DiscountGuard::class);

        $this->assertSame(10.0, (float) $guard->policy($this->owner->id)->max_pct);
        $this->assertNotNull($guard->blocked($deal));
        try {
            app(Proposals::class)->markSent($proposal);
            $this->fail('should be blocked');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }

        $req = $guard->request($this->ana, $deal, null, 'cliente antigo');
        $this->assertSame(25.0, (float) $req->discount_pct);
        $guard->decide($this->owner, $req, true, 'ok');

        $this->assertNull($guard->blocked($deal));
        app(Proposals::class)->markSent($proposal);
        $this->assertSame('sent', $proposal->fresh()->status);
    }

    public function test_rejected_request_keeps_blocking_and_cannot_be_decided_twice(): void
    {
        $deal = $this->deal(100, 30);
        $guard = app(DiscountGuard::class);
        $req = $guard->request($this->ana, $deal, 30);
        $guard->decide($this->owner, $req, false);

        $this->assertNotNull($guard->blocked($deal));
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $guard->decide($this->owner, $req->fresh(), true);
    }

    // ---- tickets

    public function test_tickets_numbering_due_time_first_response_and_stats(): void
    {
        $t = app(Tickets::class);
        $a = $t->create($this->owner->id, $this->ana, ['subject' => 'Nao chegou', 'priority' => 'urgent']);
        $b = $t->create($this->owner->id, $this->ana, ['subject' => 'Duvida']);
        $this->assertSame([1, 2], [$a->number, $b->number]);
        $this->assertEqualsWithDelta(2 * 3600, $a->created_at->diffInSeconds($a->due_at), 5);

        $t->comment($a, $this->ana, 'nota interna', true);
        $this->assertNull($a->fresh()->first_response_at);
        $t->comment($a, $this->bia, 'Estamos verificando');
        $this->assertNotNull($a->fresh()->first_response_at);

        $t->update($a->fresh(), ['status' => 'solved']);
        $this->assertNotNull($a->fresh()->solved_at);
        $b->update(['due_at' => now()->subHour()]);

        $s = $t->stats($this->owner->id);
        $this->assertSame(1, $s['open']);
        $this->assertSame(1, $s['overdue']);
        $this->assertSame(1, $s['solved']);
        $this->assertNotNull($s['avg_first_response_min']);
    }

    // ---- REST / MCP / permissions

    public function test_rest_flow_and_mcp_tools_and_agent_permissions(): void
    {
        Sanctum::actingAs($this->owner);
        $rule = $this->postJson('/api/v1/salesops/assignment-rules', ['name' => 'R', 'agents' => [$this->ana->id, 999999], 'match_channel' => 'whatsapp'])->assertCreated()->json('data');
        $this->assertSame([$this->ana->id], $rule['agents']);
        $this->putJson("/api/v1/salesops/assignment-rules/{$rule['id']}", ['fallback_hours' => 4])->assertOk()->assertJsonPath('data.fallback_hours', 4);

        $list = $this->postJson('/api/v1/salesops/price-lists', ['name' => 'VIP', 'discount_pct' => 5])->assertCreated()->json('data');
        $p = Product::create(['user_id' => $this->owner->id, 'name' => 'Cafe', 'price' => 100, 'active' => true]);
        $this->putJson("/api/v1/salesops/price-lists/{$list['id']}/items", ['product_id' => $p->id, 'price' => 80, 'min_qty' => 5])->assertOk();
        $c = Contact::create(['user_id' => $this->owner->id, 'name' => 'X', 'contact' => '5511933330000']);
        $this->putJson("/api/v1/salesops/contacts/{$c->id}/price-list", ['price_list_id' => $list['id']])->assertOk();
        $this->getJson("/api/v1/salesops/price?product_id={$p->id}&contact_id={$c->id}&quantity=6")->assertOk()->assertJsonPath('data.price', 80);

        $this->putJson('/api/v1/salesops/discount-policy', ['max_pct' => 15])->assertOk();
        $deal = $this->deal(100, 20);
        $ap = $this->postJson('/api/v1/salesops/discount-approvals', ['deal_id' => $deal->id])->assertCreated()->json('data');
        $this->postJson("/api/v1/salesops/discount-approvals/{$ap['id']}/decide", ['approve' => true])->assertOk()->assertJsonPath('data.status', 'approved');

        $t = $this->postJson('/api/v1/salesops/tickets', ['subject' => 'Ajuda', 'priority' => 'high', 'assigned_to' => $this->ana->id])->assertCreated()->json('data');
        $this->postJson("/api/v1/salesops/tickets/{$t['id']}/comments", ['body' => 'oi'])->assertCreated();
        $this->putJson("/api/v1/salesops/tickets/{$t['id']}", ['status' => 'solved'])->assertOk()->assertJsonPath('data.status', 'solved');
        $this->getJson("/api/v1/salesops/tickets/{$t['id']}")->assertOk()->assertJsonCount(1, 'data.comments');
        $this->getJson('/api/v1/salesops/tickets/stats')->assertOk()->assertJsonPath('data.solved', 1);
        $this->postJson('/api/v1/salesops/tickets', ['subject' => 'x', 'contact_id' => 99999])->assertStatus(404);

        $names = json_encode(\App\Services\Api\ToolRegistry::definitions());
        foreach (['create_assignment_rule', 'set_price_list_item', 'decide_discount_approval', 'create_ticket', 'get_ticket_stats'] as $tool) {
            $this->assertStringContainsString($tool, $names);
        }
    }

    public function test_agent_can_open_tickets_but_not_change_rules_or_decide_discounts(): void
    {
        Sanctum::actingAs($this->ana);
        $this->postJson('/api/v1/salesops/tickets', ['subject' => 'Do atendente'])->assertCreated();
        $this->postJson('/api/v1/salesops/assignment-rules', ['name' => 'x', 'agents' => [$this->ana->id]])->assertForbidden();
        $this->putJson('/api/v1/salesops/discount-policy', ['max_pct' => 90])->assertForbidden();
        $this->postJson('/api/v1/salesops/discount-approvals/1/decide', ['approve' => true])->assertForbidden();
    }

    public function test_data_is_scoped_to_the_account(): void
    {
        $other = User::create(['name' => 'Other', 'email' => 'x@t.dev', 'username' => 'x', 'password' => 'x'])->fresh();
        $other->forceFill(['role' => 'admin'])->save();
        $t = app(Tickets::class)->create($other->id, null, ['subject' => 'Alheio']);

        Sanctum::actingAs($this->owner);
        $this->getJson("/api/v1/salesops/tickets/{$t->id}")->assertNotFound();
        $this->getJson('/api/v1/salesops/tickets')->assertOk()->assertJsonCount(0, 'data.tickets');
    }
}
