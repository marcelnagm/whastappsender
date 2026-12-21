<?php

namespace Tests\Feature;

use App\Jobs\SendChatMessageJob;
use App\Models\Chat;
use App\Models\ChatMessage;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Instance;
use App\Models\PipelineStage;
use App\Models\Referral;
use App\Models\User;
use App\Services\Pipeline\SalesPipeline;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

/** Referral program: personal links, public submission, qualification on won deals, rewards, ranking, REST/MCP and the tab. */
class ReferralTest extends TestCase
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
        $this->owner = User::create(['name' => 'Loja', 'email' => 'd@t.dev', 'username' => 'd', 'password' => 'x', 'role' => 'admin'])->fresh();
        $this->ana = Contact::create(['user_id' => $this->owner->id, 'name' => 'Ana', 'contact' => '5595999990001']);
        Sanctum::actingAs($this->owner);
    }

    private function link(string $type = 'percent', float $value = 10): string
    {
        $this->putJson('/api/v1/referrals/settings', ['enabled' => true, 'reward_type' => $type, 'reward_value' => $value, 'title' => 'Indique'])->assertOk();
        $url = $this->postJson('/api/v1/referrals/links', ['contact_id' => $this->ana->id])->assertOk()->json('data.url');
        auth()->forgetGuards();

        return $url;
    }

    private function win(Contact $c, float $value): void
    {
        $pipe = app(SalesPipeline::class);
        $deal = Deal::where('contact_id', $c->id)->first();
        $deal->update(['value' => $value]);
        $pipe->move($deal->fresh(), PipelineStage::where('pipeline_id', $deal->pipeline_id)->where('kind', 'won')->first());
    }

    public function test_link_is_stable_and_needs_the_program_on(): void
    {
        $this->postJson('/api/v1/referrals/links', ['contact_id' => $this->ana->id])->assertStatus(422);
        $a = $this->link();
        Sanctum::actingAs($this->owner);
        $b = $this->postJson('/api/v1/referrals/links', ['contact_id' => $this->ana->id])->json('data.url');
        $this->assertSame($a, $b);
        auth()->forgetGuards();
        $this->get($a)->assertOk()->assertSee('Indique')->assertSee('Ana');
        $this->get('/r/zzzzzzzz')->assertNotFound();
    }

    public function test_friend_submits_and_a_won_deal_qualifies_with_percent_reward(): void
    {
        $url = $this->link();
        $this->post($url, ['name' => 'Bruno', 'phone' => '(95) 99999-0002'])->assertOk()->assertSee('Thank you');
        $r = Referral::first();
        $this->assertSame('new', $r->status);
        $bruno = Contact::find($r->referred_contact_id);
        $this->assertSame('referral', Deal::where('contact_id', $bruno->id)->value('source'));

        $this->win($bruno, 2000);
        $r = $r->fresh();
        $this->assertSame('qualified', $r->status);
        $this->assertSame(200.0, $r->reward_amount);

        Sanctum::actingAs($this->owner);
        $this->putJson("/api/v1/referrals/{$r->id}", ['status' => 'rewarded'])->assertOk()->assertJsonPath('data.status', 'rewarded');
        $this->putJson("/api/v1/referrals/{$r->id}", ['status' => 'rewarded'])->assertStatus(422);
        $this->getJson('/api/v1/referrals?status=rewarded')->assertJsonPath('data.referrals.0.referrer', 'Ana');
        $this->getJson('/api/v1/referrals/ranking')->assertJsonPath('data.ranking.0.reward_total', 200);
    }

    public function test_fixed_reward_and_reject_before_qualifying_is_not_rewardable(): void
    {
        $url = $this->link('fixed', 50);
        $this->post($url, ['name' => 'Bruno', 'phone' => '95999990002'])->assertOk();
        $r = Referral::first();
        Sanctum::actingAs($this->owner);
        $this->putJson("/api/v1/referrals/{$r->id}", ['status' => 'rewarded'])->assertStatus(422); // not qualified yet
        auth()->forgetGuards();
        $this->win(Contact::find($r->referred_contact_id), 10);
        $this->assertSame(50.0, $r->fresh()->reward_amount);
    }

    public function test_self_existing_and_duplicate_people_are_refused_with_one_message(): void
    {
        $url = $this->link();
        Contact::create(['user_id' => $this->owner->id, 'name' => 'Cliente', 'contact' => '5595999990003']);
        foreach (['95999990001', '95999990003'] as $p) {
            $this->from($url)->post($url, ['name' => 'Xavier', 'phone' => $p])->assertSessionHasErrors('phone');
        }
        $this->post($url, ['name' => 'Bruno', 'phone' => '95999990002'])->assertOk();
        $this->from($url)->post($url, ['name' => 'Bruno', 'phone' => '95999990002'])->assertSessionHasErrors('phone');
        $this->assertSame(1, Referral::count());
        $this->from($url)->post($url, ['name' => 'Bot', 'phone' => '95999990009', 'website' => 'spam'])->assertSessionHasErrors('website');
    }

    public function test_program_off_hides_the_page_and_send_and_mcp_work(): void
    {
        $url = $this->link();
        $inst = Instance::create(['user_id' => $this->owner->id, 'name' => 'n', 'instance_name' => 'i', 'status' => 'connected']);
        $chat = Chat::create(['user_id' => $this->owner->id, 'instance_id' => $inst->id, 'contact_id' => $this->ana->id, 'remote_jid' => '5595999990001@s.whatsapp.net', 'name' => 'Ana']);
        ChatMessage::create(['chat_id' => $chat->id, 'instance_id' => $inst->id, 'user_id' => $this->owner->id, 'message_id' => 'm', 'from_me' => false, 'type' => 'text', 'body' => 'oi', 'message_timestamp' => now()]);
        $chat->forceFill(['last_message_at' => now(), 'last_message_from_me' => false])->save();
        Sanctum::actingAs($this->owner);
        $r = $this->postJson('/api/v1/tools/call', ['name' => 'create_referral_link', 'arguments' => ['contact_id' => $this->ana->id, 'send' => true]])->assertSuccessful();
        $this->assertTrue($r->json('result.data.sent'));
        Queue::assertPushed(SendChatMessageJob::class);
        $this->assertStringContainsString($url, ChatMessage::where('source', 'referral')->value('body'));
        $this->assertSame('deals', \App\Services\Team\TeamRoles::requiredForTool('update_referral'));
        $this->assertSame('automations', \App\Services\Team\TeamRoles::requiredForTool('update_referral_settings'));

        $this->putJson('/api/v1/referrals/settings', ['enabled' => false])->assertOk();
        auth()->forgetGuards();
        $this->get($url)->assertNotFound();
    }

    public function test_sales_ops_tab(): void
    {
        $url = $this->link();
        $this->post($url, ['name' => 'Bruno', 'phone' => '95999990002'])->assertOk();
        $this->actingAs($this->owner)->get('/sales-ops/referrals')->assertOk()->assertSee('Referral program')->assertSee('Bruno');
        $this->post('/sales-ops/do/referral.status', ['referral' => Referral::first()->id, 'status' => 'rejected'])->assertRedirect();
        $this->assertSame('rejected', Referral::first()->status);
        $this->post('/sales-ops/do/referral.link', ['contact_id' => $this->ana->id])->assertSessionHas('success');
    }
}
