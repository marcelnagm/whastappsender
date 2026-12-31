<?php

namespace Tests\Feature;

use App\Jobs\SendChatMessageJob;
use App\Models\Chat;
use App\Models\ChatMessage;
use App\Models\Contact;
use App\Models\Instance;
use App\Models\User;
use App\Services\Channels\ChannelAccounts;
use App\Services\Messengers\Messengers;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

class SmsChannelsTest extends TestCase
{
    use CreatesTestSchema;

    private User $user;
    private string $sid;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sid = 'AC' . str_repeat('0123456789abcdef', 2); // built at runtime: a fake value, not a secret
        $this->createTestSchema();
        config(['app.url' => 'https://crm.test']);
        $this->user = User::create(['name' => 'u', 'email' => 'u@t.dev', 'username' => 'u', 'password' => 'x', 'role' => 'admin']);
    }

    private function account(string $channel): Instance
    {
        return Instance::create([
            'user_id' => $this->user->id, 'name' => $channel, 'instance_name' => $channel . '-1', 'status' => 'connected', 'channel' => $channel,
            'ext_token' => 'authtok', 'ext_secret' => 'sekret', 'ext_id' => $this->sid, 'ext_username' => '+15550001111', 'ext_extra' => [],
        ]);
    }

    public function test_twilio_connect_validates_and_stores_sender(): void
    {
        Http::fake(['api.twilio.com/*' => Http::response(['friendly_name' => 'Minha loja'])]);

        $i = app(ChannelAccounts::class)->connectMessenger($this->user, 'sms_twilio', ['account_sid' => $this->sid, 'token' => 't', 'from' => '+15550001111']);

        $this->assertSame('Minha loja', $i->name);
        $this->assertSame('+15550001111', $i->ext_username);
        $this->assertFalse($i->isWhatsapp());
        $this->assertSame('SMS (Twilio)', $i->channelLabel());
        Http::assertSent(fn (Request $r) => str_contains($r->url(), $this->sid . '.json') && $r->hasHeader('Authorization'));
    }

    public function test_twilio_rejects_bad_sid_and_sender(): void
    {
        $this->expectException(\App\Services\Channels\ChannelException::class);
        app(ChannelAccounts::class)->connectMessenger($this->user, 'sms_twilio', ['account_sid' => 'nope', 'token' => 't', 'from' => '+1555']);
    }

    public function test_twilio_inbound_needs_secret_and_valid_signature(): void
    {
        $i = $this->account('sms_twilio');
        $driver = Messengers::driver('sms_twilio');
        $url = $driver->webhookUrl($i, true);
        $params = ['From' => '+5511988887777', 'Body' => 'quero comprar', 'MessageSid' => 'SM1', 'ProfileName' => 'Ana'];
        $data = $url;
        ksort($params);
        foreach ($params as $k => $v) {
            $data .= $k . $v;
        }
        $sig = base64_encode(hash_hmac('sha1', $data, 'authtok', true));

        $this->post("/api/webhooks/messenger/sms_twilio/{$i->id}?s=sekret", $params, ['X-Twilio-Signature' => 'bad'])->assertStatus(401);
        $this->post("/api/webhooks/messenger/sms_twilio/{$i->id}?s=wrong", $params, ['X-Twilio-Signature' => $sig])->assertStatus(401);
        for ($n = 0; $n < 2; $n++) {
            $this->post("/api/webhooks/messenger/sms_twilio/{$i->id}?s=sekret", $params, ['X-Twilio-Signature' => $sig])->assertOk()->assertSee('<Response>', false);
        }

        $this->assertSame(1, ChatMessage::count());
        $c = Contact::where('contact', 'sm:+5511988887777')->first();
        $this->assertSame('sms', $c->status);
        $this->assertSame('Ana', $c->name);
    }

    public function test_twilio_signature_covers_the_untrimmed_body(): void
    {
        $i = $this->account('sms_twilio');
        $params = ['Body' => " oi \n", 'From' => '+5511988887777', 'MessageSid' => 'SM3'];
        $data = Messengers::driver('sms_twilio')->webhookUrl($i, true);
        foreach ($params as $k => $v) {
            $data .= $k . $v;
        }

        $this->call('POST', "/api/webhooks/messenger/sms_twilio/{$i->id}?s=sekret", $params, [], [], [
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded', 'HTTP_X_TWILIO_SIGNATURE' => base64_encode(hash_hmac('sha1', $data, 'authtok', true)),
        ], http_build_query($params))->assertOk();
        $this->assertSame(1, ChatMessage::count());
    }

    public function test_twilio_ignores_whatsapp_senders(): void
    {
        $i = $this->account('sms_twilio');
        $params = ['From' => 'whatsapp:+5511988887777', 'Body' => 'oi', 'MessageSid' => 'SM2'];
        $data = $driverUrl = Messengers::driver('sms_twilio')->webhookUrl($i, true);
        ksort($params);
        foreach ($params as $k => $v) {
            $data .= $k . $v;
        }
        $this->post("/api/webhooks/messenger/sms_twilio/{$i->id}?s=sekret", $params, ['X-Twilio-Signature' => base64_encode(hash_hmac('sha1', $data, 'authtok', true))])->assertOk();
        $this->assertSame(0, ChatMessage::count());
    }

    public function test_telnyx_connect_inbound_and_send(): void
    {
        Http::fake([
            'api.telnyx.com/v2/balance' => Http::response(['data' => ['balance' => '1.00']]),
            'api.telnyx.com/v2/messages' => Http::response(['data' => ['id' => 'tx-1']]),
        ]);
        $i = app(ChannelAccounts::class)->connectMessenger($this->user, 'sms_telnyx', ['token' => 'KEY', 'from' => '+15559990000']);
        $this->assertSame('sms_telnyx', $i->channel);

        $payload = ['data' => ['event_type' => 'message.received', 'payload' => ['id' => 'm9', 'direction' => 'inbound', 'text' => 'ola', 'from' => ['phone_number' => '+5511911112222']]]];
        $this->postJson("/api/webhooks/messenger/sms_telnyx/{$i->id}?s=bad", $payload)->assertStatus(401);
        $this->postJson("/api/webhooks/messenger/sms_telnyx/{$i->id}?s={$i->ext_secret}", $payload)->assertOk();
        $this->assertSame('ola', ChatMessage::first()->body);

        $chat = Chat::first();
        $out = ChatMessage::create(['chat_id' => $chat->id, 'instance_id' => $i->id, 'user_id' => $this->user->id, 'message_id' => null, 'from_me' => true, 'type' => 'text', 'body' => 'resposta', 'status' => 'pending', 'message_timestamp' => now()]);
        app()->call([new SendChatMessageJob($out->id), 'handle']);

        $this->assertSame('sent', $out->fresh()->status, (string) $out->fresh()->error);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/v2/messages') && $r->hasHeader('Authorization', 'Bearer KEY') && $r['to'] === '+5511911112222' && $r['from'] === '+15559990000');
    }

    public function test_twilio_send_uses_messaging_service_when_given(): void
    {
        Http::fake(['api.twilio.com/*' => Http::response(['sid' => 'SMabc'])]);
        $i = $this->account('sms_twilio');
        $i->update(['ext_username' => 'MG' . str_repeat('0123456789abcdef', 2)]);

        $this->assertSame('SMabc', Messengers::driver('sms_twilio')->send($i->fresh(), '+5511900000000', 'oi'));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/Messages.json') && $r['MessagingServiceSid'] === 'MG' . str_repeat('0123456789abcdef', 2) && !isset($r['From']));
    }

    public function test_rest_connect_filter_and_mcp_enum(): void
    {
        Http::fake(['api.telnyx.com/v2/balance' => Http::response(['data' => []])]);
        Sanctum::actingAs($this->user->fresh());

        $this->postJson('/api/v1/channels/messenger/sms_telnyx', ['token' => 'K', 'from' => '+15551230000'])->assertCreated()->assertJsonPath('data.channel', 'sms_telnyx');
        $this->postJson('/api/v1/channels/messenger/sms_telnyx', ['token' => 'K'])->assertStatus(422);
        $this->getJson('/api/v1/conversations?channel=sms')->assertOk();

        $this->assertStringContainsString('sms_twilio', json_encode(collect(\App\Services\Api\ToolRegistry::definitions())->firstWhere('function.name', 'connect_messenger_channel')));
    }
}
