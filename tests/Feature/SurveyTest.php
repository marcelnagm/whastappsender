<?php

namespace Tests\Feature;

use App\Models\Chat;
use App\Models\ChatMessage;
use App\Models\Contact;
use App\Models\CsatSetting;
use App\Models\CsatSurvey;
use App\Models\Instance;
use App\Models\PipelineStage;
use App\Models\User;
use App\Services\Chat\Csat;
use App\Services\Pipeline\SalesPipeline;
use App\Services\SalesOps\Tickets;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

/** Survey triggers (ticket solved, deal won), low-grade alert, REST and MCP. */
class SurveyTest extends TestCase
{
    use CreatesTestSchema;

    private User $owner;
    private Chat $chat;
    private Contact $contact;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTestSchema();
        Redis::spy();
        Queue::fake();
        Cache::flush();
        $this->owner = User::create(['name' => 'Dono', 'email' => 'd@t.dev', 'username' => 'd', 'password' => 'x', 'role' => 'admin'])->fresh();
        $inst = Instance::create(['user_id' => $this->owner->id, 'name' => 'n', 'instance_name' => 'i', 'status' => 'connected']);
        $this->contact = Contact::create(['user_id' => $this->owner->id, 'name' => 'Ana', 'contact' => '5595999990000']);
        $this->chat = Chat::create(['user_id' => $this->owner->id, 'instance_id' => $inst->id, 'contact_id' => $this->contact->id, 'remote_jid' => '5595999990000@s.whatsapp.net', 'name' => 'Ana']);
        $this->in('Oi');
        Sanctum::actingAs($this->owner);
    }

    private function in(string $body): ChatMessage
    {
        $m = ChatMessage::create(['chat_id' => $this->chat->id, 'instance_id' => $this->chat->instance_id, 'user_id' => $this->owner->id, 'message_id' => uniqid(), 'from_me' => false,
            'type' => 'text', 'body' => $body, 'message_timestamp' => now()]);
        $this->chat->forceFill(['last_message_from_me' => false, 'last_message_at' => now()])->save();

        return $m;
    }

    public function test_settings_over_rest_and_mcp(): void
    {
        $this->putJson('/api/v1/survey', ['enabled' => true, 'scale' => 'nps', 'on_ticket' => true, 'alert_at_or_below' => 6])->assertOk()->assertJsonPath('data.scale', 'nps');
        $this->getJson('/api/v1/survey')->assertJsonPath('data.alert_at_or_below', 6);
        $this->postJson('/api/v1/tools/call', ['name' => 'update_survey_settings', 'arguments' => ['on_deal_won' => true]])->assertSuccessful();
        $this->assertTrue(CsatSetting::first()->on_deal_won);
        $this->assertSame('team', \App\Services\Team\TeamRoles::requiredForTool('send_survey'));
    }

    public function test_ticket_solved_asks_once(): void
    {
        CsatSetting::create(['user_id' => $this->owner->id, 'enabled' => true, 'scale' => 'csat', 'expire_hours' => 24, 'on_ticket' => true]);
        $svc = app(Tickets::class);
        $t = $svc->create($this->owner->id, $this->owner, ['subject' => 'Falha', 'contact_id' => $this->contact->id]);
        $this->assertSame(0, CsatSurvey::count());
        $svc->update($t, ['status' => 'solved']);
        $this->assertSame(1, CsatSurvey::where('source', 'ticket')->where('ref_id', $t->id)->count());
        $svc->update($t, ['status' => 'open']);
        $svc->update($t, ['status' => 'solved']);
        $this->assertSame(1, CsatSurvey::count(), 'once per ticket');
    }

    public function test_trigger_options_off_by_default(): void
    {
        CsatSetting::create(['user_id' => $this->owner->id, 'enabled' => true, 'scale' => 'csat', 'expire_hours' => 24]);
        $t = app(Tickets::class)->create($this->owner->id, $this->owner, ['subject' => 'x', 'contact_id' => $this->contact->id]);
        app(Tickets::class)->update($t, ['status' => 'solved']);
        $this->assertSame(0, CsatSurvey::count());
    }

    public function test_deal_won_asks_and_low_grade_alerts_once(): void
    {
        Notification::fake();
        CsatSetting::create(['user_id' => $this->owner->id, 'enabled' => true, 'scale' => 'csat', 'expire_hours' => 24, 'on_deal_won' => true, 'alert_at_or_below' => 2]);
        $pipe = app(SalesPipeline::class);
        $p = $pipe->defaultFor($this->owner);
        $deal = $pipe->open($p, ['title' => 'Plano', 'value' => 100, 'contact_id' => $this->contact->id]);
        $won = PipelineStage::where('pipeline_id', $p->id)->where('kind', 'won')->first();
        $pipe->move($deal, $won);
        $s = CsatSurvey::where('source', 'deal')->first();
        $this->assertNotNull($s);

        $this->in('1'); // an inbound message is captured by the hooks
        Notification::assertSentToTimes($this->owner, \App\Notifications\AutomationNotice::class, 1);
        $this->assertNotNull($s->fresh()->alerted_at);
    }

    public function test_high_grade_no_alert_and_stats_responses_send(): void
    {
        Notification::fake();
        CsatSetting::create(['user_id' => $this->owner->id, 'enabled' => true, 'scale' => 'csat', 'expire_hours' => 24, 'alert_at_or_below' => 2]);
        $this->postJson("/api/v1/survey/send/{$this->chat->id}")->assertCreated();
        $this->postJson("/api/v1/survey/send/{$this->chat->id}")->assertStatus(422);
        $this->in('5');
        Notification::assertNothingSent();
        $this->getJson('/api/v1/survey/stats')->assertOk()->assertJsonPath('data.responses', 1)->assertJsonPath('data.average', 5);
        $this->getJson('/api/v1/survey/responses?max_score=3')->assertOk()->assertJsonPath('data.total', 0);
        $this->getJson('/api/v1/survey/responses?source=manual')->assertJsonPath('data.total', 1);
    }
}
