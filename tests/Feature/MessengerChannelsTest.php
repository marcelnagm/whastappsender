<?php

namespace Tests\Feature;

use App\Jobs\SendChatMessageJob;
use App\Models\Chat;
use App\Models\ChatMessage;
use App\Models\Contact;
use App\Models\Instance;
use App\Models\User;
use App\Services\Channels\ChannelAccounts;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

class MessengerChannelsTest extends TestCase
{
    use CreatesTestSchema;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTestSchema();
        config(['app.url' => 'https://crm.test']);
        $this->user = User::create(['name' => 'u', 'email' => 'u@t.dev', 'username' => 'u', 'password' => 'x', 'role' => 'admin']);
    }

    private function account(string $channel, array $extra = []): Instance
    {
        return Instance::create([
            'user_id' => $this->user->id, 'name' => $channel, 'instance_name' => $channel . '-1', 'status' => 'connected', 'channel' => $channel,
            'ext_token' => 'tok', 'ext_secret' => 'sekret', 'ext_id' => '55', 'ext_username' => 'acc', 'ext_extra' => $extra,
        ]);
    }

    public function test_viber_connect_registers_webhook_and_stores_encrypted_token(): void
    {
        Http::fake([
            'chatapi.viber.com/pa/get_account_info' => Http::response(['status' => 0, 'id' => 'abc', 'name' => 'Loja', 'uri' => 'loja']),
            'chatapi.viber.com/pa/set_webhook' => Http::response(['status' => 0]),
        ]);

        $i = app(ChannelAccounts::class)->connectMessenger($this->user, 'viber', ['token' => 'vtoken']);

        $this->assertSame('viber', $i->channel);
        $this->assertSame('Loja', $i->name);
        $this->assertTrue($i->isMessenger());
        $this->assertFalse($i->isWhatsapp());
        $this->assertNotSame('vtoken', $i->getRawOriginal('ext_token'));
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), 'set_webhook') && str_contains($r['url'], '/api/webhooks/messenger/viber/' . $i->id));
    }

    public function test_connect_failure_leaves_no_instance(): void
    {
        Http::fake(['chatapi.viber.com/*' => Http::response(['status' => 2, 'status_message' => 'invalidAuthToken'])]);

        $this->expectException(\App\Services\Channels\ChannelException::class);
        try {
            app(ChannelAccounts::class)->connectMessenger($this->user, 'viber', ['token' => 'bad']);
        } finally {
            $this->assertSame(0, Instance::count());
        }
    }

    public function test_viber_webhook_requires_valid_signature_and_records_message_once(): void
    {
        $i = $this->account('viber');
        $body = json_encode(['event' => 'message', 'timestamp' => 1700000000000, 'message_token' => 99, 'sender' => ['id' => 'u1', 'name' => 'Ana'], 'message' => ['type' => 'text', 'text' => 'oi']]);

        $this->call('POST', "/api/webhooks/messenger/viber/{$i->id}", [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_VIBER_CONTENT_SIGNATURE' => 'bad'], $body)->assertStatus(401);

        $sig = hash_hmac('sha256', $body, 'tok');
        for ($n = 0; $n < 2; $n++) {
            $this->call('POST', "/api/webhooks/messenger/viber/{$i->id}", [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_VIBER_CONTENT_SIGNATURE' => $sig], $body)->assertOk();
        }

        $this->assertSame(1, ChatMessage::count());
        $c = Contact::where('contact', 'vb:u1')->first();
        $this->assertSame('viber', $c->status);
        $this->assertSame('Ana', $c->name);
        $this->assertSame('oi', ChatMessage::first()->body);
    }

    public function test_webhook_rejects_other_channel_instance(): void
    {
        $i = $this->account('viber');
        $this->postJson("/api/webhooks/messenger/max/{$i->id}", [])->assertStatus(404);
    }

    public function test_vk_confirmation_secret_and_message(): void
    {
        $i = $this->account('vk', ['confirmation' => 'c0nf']);
        $i->update(['ext_id' => '55']);

        $this->postJson("/api/webhooks/messenger/vk/{$i->id}", ['type' => 'confirmation', 'group_id' => 55])->assertOk()->assertSee('c0nf');
        $this->postJson("/api/webhooks/messenger/vk/{$i->id}", ['type' => 'message_new', 'group_id' => 55, 'secret' => 'no', 'object' => []])->assertStatus(401);

        $this->postJson("/api/webhooks/messenger/vk/{$i->id}", [
            'type' => 'message_new', 'group_id' => 55, 'secret' => 'sekret', 'object' => ['message' => ['from_id' => 321, 'text' => 'privet', 'id' => 7, 'date' => time()]],
        ])->assertOk()->assertSee('ok');

        $this->assertSame('privet', ChatMessage::first()->body);
        $this->assertNotNull(Contact::where('contact', 'vk:321')->first());
    }

    public function test_wechat_verification_and_xml_message(): void
    {
        $i = $this->account('wechat');
        $parts = ['sekret', '123', 'abc'];
        sort($parts, SORT_STRING);
        $q = http_build_query(['signature' => sha1(implode('', $parts)), 'timestamp' => '123', 'nonce' => 'abc']);

        $this->get("/api/webhooks/messenger/wechat/{$i->id}?$q&echostr=hello")->assertOk()->assertSee('hello');
        $this->get("/api/webhooks/messenger/wechat/{$i->id}?signature=bad&timestamp=123&nonce=abc&echostr=x")->assertStatus(401);

        $xml = '<xml><ToUserName><![CDATA[gh]]></ToUserName><FromUserName><![CDATA[openid1]]></FromUserName><CreateTime>1700000000</CreateTime><MsgType><![CDATA[text]]></MsgType><Content><![CDATA[你好]]></Content><MsgId>5</MsgId></xml>';
        $this->call('POST', "/api/webhooks/messenger/wechat/{$i->id}?$q", [], [], [], ['CONTENT_TYPE' => 'text/xml'], $xml)->assertOk()->assertSee('success');

        $this->assertSame('你好', ChatMessage::first()->body);
        $this->assertNotNull(Contact::where('contact', 'wx:openid1')->first());
    }

    public function test_max_secret_header_and_message(): void
    {
        $i = $this->account('max');
        $payload = ['update_type' => 'message_created', 'timestamp' => 1700000000000, 'message' => ['sender' => ['user_id' => 9, 'name' => 'Ivan'], 'body' => ['mid' => 'm1', 'text' => 'zdravstvuyte']]];

        $this->postJson("/api/webhooks/messenger/max/{$i->id}", $payload)->assertStatus(401);
        $this->postJson("/api/webhooks/messenger/max/{$i->id}", $payload, ['X-Max-Bot-Api-Secret' => 'sekret'])->assertOk();

        $this->assertSame('Ivan', Contact::where('contact', 'mx:9')->first()->name);
    }

    public function test_rcs_inbound_needs_secret_and_non_text_becomes_placeholder(): void
    {
        $i = $this->account('rcs', ['base_url' => 'https://x.api.infobip.com']);
        $payload = ['results' => [['messageId' => 'r1', 'from' => '+5511999990000', 'message' => ['type' => 'TEXT', 'text' => 'quero']], ['messageId' => 'r2', 'from' => '+5511999990000', 'message' => ['type' => 'FILE']]]];

        $this->postJson("/api/webhooks/messenger/rcs/{$i->id}?s=no", $payload)->assertStatus(401);
        $this->postJson("/api/webhooks/messenger/rcs/{$i->id}?s=sekret", $payload)->assertOk();

        $this->assertSame(2, ChatMessage::count());
        $this->assertNotNull(Contact::where('contact', 'rc:5511999990000')->first());
        $this->assertSame('unsupported', ChatMessage::where('message_id', 'like', '%r2')->first()->type);
    }

    public function test_rcs_inbound_reads_sender_field_and_skips_reports(): void
    {
        $i = $this->account('rcs', ['base_url' => 'https://x.api.infobip.com']);

        $this->postJson("/api/webhooks/messenger/rcs/{$i->id}?s=sekret", ['results' => [
            ['sender' => '447415774332', 'to' => 'MySender', 'integrationType' => 'RCS', 'messageId' => 'in-1', 'message' => ['type' => 'text', 'text' => 'Hello']],
            ['sender' => 'MySender', 'to' => '447415774332', 'messageId' => 'dlr-1', 'status' => ['groupName' => 'DELIVERED']],
        ]])->assertOk();

        $this->assertSame(1, ChatMessage::count());
        $this->assertSame('Hello', ChatMessage::first()->body);
        $this->assertSame('rc:447415774332', \App\Models\Chat::first()->remote_jid);
    }

    private function outbound(Instance $i, string $jid, string $body = 'resposta'): ChatMessage
    {
        $c = Contact::create(['user_id' => $this->user->id, 'contact' => $jid, 'status' => $i->channel]);
        $chat = Chat::create(['user_id' => $this->user->id, 'instance_id' => $i->id, 'remote_jid' => $jid, 'contact_id' => $c->id]);
        ChatMessage::create(['chat_id' => $chat->id, 'instance_id' => $i->id, 'user_id' => $this->user->id, 'message_id' => 'in1', 'from_me' => false, 'type' => 'text', 'body' => 'oi', 'status' => 'received', 'message_timestamp' => now()]);

        return ChatMessage::create(['chat_id' => $chat->id, 'instance_id' => $i->id, 'user_id' => $this->user->id, 'message_id' => null, 'from_me' => true, 'type' => 'text', 'body' => $body, 'status' => 'pending', 'message_timestamp' => now()]);
    }

    public function test_sending_through_each_provider_uses_the_right_request(): void
    {
        Http::fake([
            'chatapi.viber.com/*' => Http::response(['status' => 0, 'message_token' => 'vt1']),
            'api.vk.com/*' => Http::response(['response' => 4242]),
            'platform-api2.max.ru/*' => Http::response(['message' => ['body' => ['mid' => 'mx1']]]),
            'x.api.infobip.com/*' => Http::response(['messages' => [['messageId' => 'rc1']]]),
            'api.weixin.qq.com/cgi-bin/token*' => Http::response(['access_token' => 'AT']),
            'api.weixin.qq.com/cgi-bin/message/*' => Http::response(['errcode' => 0]),
        ]);

        foreach ([['viber', 'vb:u1', []], ['vk', 'vk:5', []], ['max', 'mx:9', []], ['rcs', 'rc:551199', ['base_url' => 'https://x.api.infobip.com']], ['wechat', 'wx:o1', []]] as [$ch, $jid, $extra]) {
            $i = $this->account($ch, $extra);
            $i->update(['instance_name' => $ch . '-x']);
            $m = $this->outbound($i, $jid);
            app()->call([new SendChatMessageJob($m->id), 'handle']);
            $this->assertSame('sent', $m->fresh()->status, $ch . ': ' . $m->fresh()->error);
        }

        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'platform-api2.max.ru/messages?user_id=9') && $r->hasHeader('Authorization', 'tok') && $r['text'] === 'resposta');
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/rcs/2/messages') && $r->hasHeader('Authorization', 'App tok') && $r['messages'][0]['destinations'][0]['to'] === '551199');
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'custom/send?access_token=AT') && $r['touser'] === 'o1');
    }

    public function test_wechat_reply_window_is_48_hours_and_media_is_refused(): void
    {
        Http::fake();
        $i = $this->account('wechat');
        $m = $this->outbound($i, 'wx:o2');
        ChatMessage::where('message_id', 'in1')->update(['message_timestamp' => now()->subHours(49)]);

        app()->call([new SendChatMessageJob($m->id), 'handle']);
        $this->assertSame('error', $m->fresh()->status);
        Http::assertNothingSent();

        $v = $this->account('viber');
        $v->update(['instance_name' => 'v2']);
        $m2 = $this->outbound($v, 'vb:u3');
        $m2->update(['type' => 'image']);
        app()->call([new SendChatMessageJob($m2->id), 'handle']);
        $this->assertSame('error', $m2->fresh()->status);
    }

    public function test_rest_connect_and_list(): void
    {
        Http::fake(['platform-api2.max.ru/me' => Http::response(['user_id' => 77, 'name' => 'Bot MAX', 'username' => 'botmax']), 'platform-api2.max.ru/subscriptions' => Http::response(['success' => true])]);
        Sanctum::actingAs($this->user->fresh());

        $this->postJson('/api/v1/channels/messenger/max', ['token' => 'mtok'])->assertCreated()->assertJsonPath('data.channel', 'max');
        $this->postJson('/api/v1/channels/messenger/max', [])->assertStatus(422);
        $this->getJson('/api/v1/channels?channel=max')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_rcs_rejects_non_infobip_base_url(): void
    {
        $this->expectException(\App\Services\Channels\ChannelException::class);
        app(ChannelAccounts::class)->connectMessenger($this->user, 'rcs', ['base_url' => 'https://evil.example.com', 'token' => 'k', 'sender' => 's']);
    }

    public function test_mcp_tool_listed_and_page_renders_and_remove_cleans_up(): void
    {
        $this->assertContains('connect_messenger_channel', collect(\App\Services\Api\ToolRegistry::definitions())->pluck('function.name')->all());

        $i = $this->account('max');
        Http::fake();
        $this->actingAs($this->user)->get('/messengers')->assertOk()->assertSee('MAX');
        $this->actingAs($this->user)->delete("/messengers/{$i->id}")->assertRedirect();
        $this->assertNull(Instance::find($i->id));
    }
}
