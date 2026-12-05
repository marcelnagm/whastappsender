<?php

namespace Tests\Feature;

use App\Models\AiProfile;
use App\Models\Chat;
use App\Models\ChatMessage;
use App\Models\Contact;
use App\Models\CopilotSetting;
use App\Models\Instance;
use App\Models\User;
use App\Services\AI\Llm\LlmException;
use App\Models\CopilotAction;
use App\Models\Deal;
use App\Models\DealItem;
use App\Models\KbArticle;
use App\Models\Product;
use App\Services\Chat\ChatAssignment;
use App\Services\Copilot\NextOffer;
use App\Services\Copilot\Reengage;
use App\Services\Copilot\ReplySuggest;
use App\Services\Copilot\SmartAssign;
use App\Services\Pipeline\SalesPipeline;
use App\Services\Team\TeamRoles;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

/** Next offer, reply suggestion, smart assignment and re-engagement of quiet customers (services, REST and MCP tools). */
class CopilotAssistTest extends TestCase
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
        $this->owner = User::create(['name' => 'Dono', 'email' => 'd@t.dev', 'username' => 'd', 'password' => 'x', 'role' => 'admin'])->fresh();
        $this->inst = Instance::create(['user_id' => $this->owner->id, 'name' => 'n', 'instance_name' => 'i', 'status' => 'connected']);
    }

    private function agent(): void
    {
        AiProfile::create(['user_id' => $this->owner->id, 'name' => 'A', 'enabled' => true, 'provider' => 'groq', 'model' => 'm', 'temperature' => 0.5, 'max_tokens' => 300, 'api_key' => 'k']);
    }

    private function llm(string $text): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => $text]]], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1]])]);
    }

    private function chat(string $name = 'Ana'): Chat
    {
        $c = Contact::create(['user_id' => $this->owner->id, 'name' => $name, 'contact' => '55959999' . random_int(10000, 99999)]);

        return Chat::create(['user_id' => $this->owner->id, 'instance_id' => $this->inst->id, 'contact_id' => $c->id, 'remote_jid' => $c->contact . '@s.whatsapp.net', 'name' => $name]);
    }

    private function msg(Chat $chat, string $body, bool $fromMe = false): ChatMessage
    {
        return ChatMessage::create(['chat_id' => $chat->id, 'instance_id' => $this->inst->id, 'user_id' => $chat->user_id, 'message_id' => uniqid(), 'from_me' => $fromMe, 'type' => 'text', 'body' => $body, 'message_timestamp' => now()]);
    }

    private function tool(string $name, array $args = [])
    {
        Sanctum::actingAs($this->owner);

        return $this->postJson('/api/v1/tools/call', ['name' => $name, 'arguments' => $args]);
    }

    private function sale(Contact $c, array $products, string $status = 'won', ?Chat $chat = null): Deal
    {
        $f = app(SalesPipeline::class);
        $d = $f->open($f->defaultFor($this->owner), ['title' => 'Venda', 'value' => 100 * count($products), 'contact_id' => $c->id, 'chat_id' => $chat?->id]);
        if ($status !== 'open') {
            $d->forceFill(['status' => $status, 'closed_at' => now()->subDays(100)])->save();
        }
        foreach ($products as $p) {
            DealItem::create(['user_id' => $this->owner->id, 'deal_id' => $d->id, 'product_id' => $p->id, 'name' => $p->name, 'unit_price' => $p->price, 'quantity' => 1, 'discount_pct' => 0]);
        }

        return $d;
    }

    private function product(string $name, float $price = 50): Product
    {
        return Product::create(['user_id' => $this->owner->id, 'name' => $name, 'price' => $price, 'active' => true]);
    }

    private function person(string $name): User
    {
        $u = User::create(['name' => $name, 'email' => strtolower($name) . '@t.dev', 'username' => strtolower($name), 'password' => 'x', 'role' => 'user']);
        $u->forceFill(['parent_user_id' => $this->owner->id, 'team_role' => TeamRoles::AGENT, 'active' => true])->save();

        return $u;
    }

    // ---- next best offer --------------------------------------------------------------------------------------------------

    public function test_offers_what_buyers_of_the_same_product_also_bought(): void
    {
        [$plan, $setup, $bag, $old] = [$this->product('Plano'), $this->product('Setup'), $this->product('Bolsa'), $this->product('Antigo')];
        $old->update(['active' => false]);
        $other = fn () => Contact::create(['user_id' => $this->owner->id, 'name' => 'X', 'contact' => (string) random_int(100000000, 999999999)]);
        $this->sale($other(), [$plan, $setup]);
        $this->sale($other(), [$plan, $setup]);
        $this->sale($other(), [$plan, $bag]);
        $this->sale($other(), [$old, $plan]);
        $this->sale($other(), [$bag]);
        $me = Contact::create(['user_id' => $this->owner->id, 'name' => 'Ana', 'contact' => '5595999990001']);
        $this->sale($me, [$plan]);

        $r = app(NextOffer::class)->forContact($this->owner->id, $me->id);
        $this->assertSame(['Plano'], array_column($r['bought'], 'name'));
        $names = array_column($r['suggestions'], 'name');
        $this->assertSame(['Setup', 'Bolsa'], $names, 'most often sold together first; inactive and already bought left out');
        $this->assertSame('bought_together', $r['suggestions'][0]['reason']);
        $this->assertSame(2, $r['suggestions'][0]['deals']);
        $this->assertSame(50, $r['suggestions'][0]['confidence'], '2 of the 4 other deals with the Plan');
    }

    public function test_a_new_customer_gets_best_sellers_and_what_is_open_is_not_repeated(): void
    {
        [$a, $b] = [$this->product('A'), $this->product('B')];
        $c1 = Contact::create(['user_id' => $this->owner->id, 'name' => 'X', 'contact' => '1']);
        $this->sale($c1, [$a]);
        $this->sale($c1, [$a]);
        $this->sale($c1, [$b]);
        $new = Contact::create(['user_id' => $this->owner->id, 'name' => 'Novo', 'contact' => '2']);
        $r = app(NextOffer::class)->forContact($this->owner->id, $new->id);
        $this->assertSame(['A', 'B'], array_column($r['suggestions'], 'name'));
        $this->assertSame('popular', $r['suggestions'][0]['reason']);

        $this->sale($new, [$a], 'open');
        $this->assertSame(['B'], array_column(app(NextOffer::class)->forContact($this->owner->id, $new->id)['suggestions'], 'name'));
    }

    // ---- reply suggestion -------------------------------------------------------------------------------------------------

    public function test_reply_uses_the_matching_articles_and_warns_about_guard_rails(): void
    {
        KbArticle::create(['user_id' => $this->owner->id, 'title' => 'Prazo de entrega', 'body' => 'Entregamos em 5 dias úteis.', 'keywords' => 'entrega frete', 'active' => true]);
        KbArticle::create(['user_id' => $this->owner->id, 'title' => 'Troca', 'body' => 'Trocas em 7 dias.', 'keywords' => 'troca', 'active' => true]);
        KbArticle::create(['user_id' => $this->owner->id, 'title' => 'Entrega antiga', 'body' => 'x', 'keywords' => 'entrega', 'active' => false]);
        $this->assertSame(['Prazo de entrega'], app(ReplySuggest::class)->articles($this->owner->id, 'Qual o prazo da entrega?')->pluck('title')->all());
        $this->assertCount(0, app(ReplySuggest::class)->articles($this->owner->id, 'ok'));

        $chat = $this->chat();
        try {
            app(ReplySuggest::class)->suggest($chat, $this->owner);
            $this->fail('no message');
        } catch (LlmException $e) {
            $this->assertStringContainsString('not written', $e->getMessage());
        }
        $this->msg($chat, 'Qual o prazo da entrega?');
        try {
            app(ReplySuggest::class)->suggest($chat, $this->owner);
            $this->fail('no agent');
        } catch (LlmException $e) {
            $this->assertStringContainsString('AI agent', $e->getMessage());
        }
        $this->agent();
        $this->llm('Entregamos em 5 dias úteis! Quer o CEP para eu conferir?');
        $r = app(ReplySuggest::class)->suggest($chat, $this->owner);
        $this->assertStringContainsString('5 dias', $r['draft']);
        $this->assertSame('Prazo de entrega', $r['sources'][0]['title']);
        $this->assertNull($r['warning']);
        Http::assertSent(fn ($req) => str_contains(json_encode($req->data()), 'Entregamos em 5 dias'));
        $this->assertSame(1, ChatMessage::where('chat_id', $chat->id)->count(), 'nothing was sent');

        $this->llm('Hoje tem 30% de desconto!');
        $this->assertNotNull(app(ReplySuggest::class)->suggest($chat, $this->owner)['warning']);
    }

    // ---- smart assignment -------------------------------------------------------------------------------------------------

    public function test_ranking_prefers_familiarity_then_the_lighter_load(): void
    {
        $bia = $this->person('Bia');
        $caio = $this->person('Caio');
        $chat = $this->chat('Ana');
        $this->msg($chat, 'Oi');
        ChatMessage::create(['chat_id' => $chat->id, 'instance_id' => $this->inst->id, 'user_id' => $this->owner->id, 'message_id' => uniqid(), 'from_me' => true, 'sent_by' => $caio->id, 'type' => 'text', 'body' => 'Olá', 'message_timestamp' => now()]);
        foreach (range(1, 3) as $i) {
            $c = $this->chat('Carga' . $i);
            $c->forceFill(['assigned_to' => $caio->id])->save();
        }

        $rank = app(SmartAssign::class)->suggest($chat, $this->owner);
        $this->assertCount(3, $rank);
        $this->assertSame($caio->id, $rank[0]['user_id'], 'answered this customer before: familiarity outweighs a heavier load');
        $this->assertContains('Already answered this customer', $rank[0]['reasons']);
        $this->assertSame(3, $rank[0]['open_chats']);

        $f = app(SalesPipeline::class);
        $d = $f->open($f->defaultFor($this->owner), ['title' => 'V', 'value' => 1, 'contact_id' => $chat->contact_id]);
        $d->forceFill(['assigned_to' => $bia->id])->save();
        $again = collect(app(SmartAssign::class)->suggest($chat, $this->owner))->keyBy('user_id');
        $this->assertContains('Owns a deal with this customer', $again[$bia->id]['reasons']);
        $this->assertGreaterThan($again[$this->owner->id]['score'], $again[$bia->id]['score']);
    }

    public function test_apply_assigns_the_best_or_the_chosen_member_and_refuses_strangers(): void
    {
        $bia = $this->person('Bia');
        $chat = $this->chat();
        $r = app(SmartAssign::class)->apply($chat, $this->owner, $bia->id);
        $this->assertSame($bia->id, $chat->fresh()->assigned_to);
        $this->assertSame('Bia', $r['name']);
        $auto = app(SmartAssign::class)->apply($chat->fresh(), $this->owner);
        $this->assertSame($chat->fresh()->assigned_to, $auto['assigned_to']);
        $stranger = User::create(['name' => 'Z', 'email' => 'z@t.dev', 'username' => 'z', 'password' => 'x', 'role' => 'user']);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        app(SmartAssign::class)->apply($chat, $this->owner, $stranger->id);
    }

    // ---- re-engagement ----------------------------------------------------------------------------------------------------

    private function quiet(string $name, int $days = 90, float $value = 100): Chat
    {
        $chat = $this->chat($name);
        $this->msg($chat, 'Obrigado pela compra');
        $chat->forceFill(['last_message_at' => now()->subDays($days)])->save();
        $d = $this->sale($chat->contact, [$this->product('P' . $name, $value)]);
        $d->forceFill(['value' => $value])->save();

        return $chat;
    }

    public function test_only_past_customers_who_went_quiet_and_may_be_contacted_are_listed(): void
    {
        $big = $this->quiet('Grande', 90, 900);
        $small = $this->quiet('Pequeno', 70, 100);
        $this->quiet('Recente', 10);
        $optout = $this->quiet('Optout');
        $optout->contact->update(['consent_status' => 'revoked']);
        $ignored = $this->quiet('Ignorado');
        $ignored->contact->update(['ignore_me' => 1]);
        $never = $this->chat('SemCompra');
        $never->forceFill(['last_message_at' => now()->subDays(200)])->save();
        $closed = $this->quiet('Fechado');
        $closed->forceFill(['closed_at' => now()])->save();

        $r = app(Reengage::class)->candidates($this->owner->id, 60);
        $this->assertSame([$big->id, $small->id], array_column($r, 'chat_id'), 'biggest customer first; opt-out, ignored, recent, never bought and closed are left out');
        $this->assertSame(900.0, $r[0]['total_won']);
        $this->assertGreaterThanOrEqual(90, $r[0]['days_silent']);
    }

    public function test_drafts_are_pending_checked_and_not_repeated(): void
    {
        $a = $this->quiet('Ana', 90, 900);
        $b = $this->quiet('Bia', 80, 500);
        $svc = app(Reengage::class);
        try {
            $svc->draft($this->owner);
            $this->fail('no agent');
        } catch (LlmException $e) {
            $this->assertStringContainsString('AI agent', $e->getMessage());
        }
        $this->agent();
        $this->llm('Oi Ana, tudo bem? Faz um tempo! Posso ajudar com algo?');
        $r = $svc->draft($this->owner, 60, 5);
        $this->assertSame(2, $r['drafted']);
        $this->assertSame('pending', CopilotAction::first()->status);
        $this->assertSame('reengage', CopilotAction::first()->kind);
        $this->assertSame(0, ChatMessage::where('chat_id', $a->id)->where('from_me', true)->count(), 'a draft sends nothing');
        $this->assertSame([], $svc->candidates($this->owner->id, 60), 'approached in the last 30 days: not again');

        CopilotAction::query()->delete();
        $this->llm('Aproveite 50% de desconto hoje!');
        $r = $svc->draft($this->owner, 60, 1);
        $this->assertSame(1, $r['blocked']);
        $this->assertSame('blocked', CopilotAction::first()->status);
    }

    // ---- REST and MCP -----------------------------------------------------------------------------------------------------

    public function test_tools_roles_and_rest(): void
    {
        $names = collect(\App\Services\Api\ToolRegistry::definitions(true))->pluck('function.name')->all();
        $tools = ['get_next_offer', 'suggest_reply', 'suggest_assignee', 'assign_chat_smart', 'list_inactive_customers', 'draft_reengagement'];
        foreach ($tools as $t) {
            $this->assertContains($t, $names);
            $this->assertArrayHasKey($t, \App\Services\Api\ToolRegistry::handlers());
        }
        foreach (['get_next_offer', 'suggest_reply', 'suggest_assignee', 'assign_chat_smart'] as $t) {
            $this->assertSame('chat', TeamRoles::requiredForTool($t));
        }
        foreach (['list_inactive_customers', 'draft_reengagement'] as $t) {
            $this->assertSame('automations', TeamRoles::requiredForTool($t));
        }

        $this->agent();
        $chat = $this->quiet('Ana', 90, 300);
        $other = $this->chat('Outra');
        $this->tool('get_next_offer', ['chat_id' => $chat->id])->assertOk()->assertJsonPath('result.data.contact_id', $chat->contact_id);
        $this->tool('get_next_offer', [])->assertStatus(422);
        $this->getJson('/api/v1/copilot/next-offer?contact_id=' . $chat->contact_id)->assertOk();

        $this->llm('Olá! Como posso ajudar?');
        $this->tool('suggest_reply', ['chat_id' => $chat->id])->assertOk()->assertJsonPath('result.data.draft', 'Olá! Como posso ajudar?');
        $this->postJson('/api/v1/copilot/conversations/' . $chat->id . '/suggest-reply')->assertOk();

        $this->tool('suggest_assignee', ['chat_id' => $chat->id])->assertOk()->assertJsonPath('result.data.0.user_id', $this->owner->id);
        $this->getJson('/api/v1/copilot/conversations/' . $chat->id . '/assignee')->assertOk();
        $this->tool('assign_chat_smart', ['chat_id' => $chat->id])->assertOk()->assertJsonPath('result.data.assigned_to', $this->owner->id);
        $this->postJson('/api/v1/copilot/conversations/' . $chat->id . '/assign-smart', ['member_id' => 999999])->assertStatus(422);

        $this->tool('list_inactive_customers', ['days' => 60])->assertOk()->assertJsonPath('result.data.0.chat_id', $chat->id);
        $this->getJson('/api/v1/copilot/inactive')->assertOk();
        $this->tool('draft_reengagement', ['limit' => 1])->assertOk()->assertJsonPath('result.data.drafted', 1);
        $this->getJson('/api/v1/copilot/drafts')->assertOk()->assertJsonPath('data.0.kind', 'reengage');
        $this->postJson('/api/v1/copilot/reengage', ['limit' => 50])->assertStatus(422);
    }
}
