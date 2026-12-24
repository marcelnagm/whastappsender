<?php

namespace Tests\Feature;

use App\Models\Chat;
use App\Models\ChatMessage;
use App\Models\Contact;
use App\Models\Instance;
use App\Models\User;
use App\Services\Channels\ChannelAccounts;
use App\Services\Messengers\MessengerException;
use App\Services\Messengers\MessengerSync;
use App\Services\Messengers\Messengers;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

class NewMessengerChannelsTest extends TestCase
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

    private function account(string $channel, array $extra = [], string $extId = '999'): Instance
    {
        return Instance::create([
            'user_id' => $this->user->id, 'name' => $channel, 'instance_name' => $channel . '-1', 'status' => 'connected', 'channel' => $channel,
            'ext_token' => 'tok', 'ext_secret' => 'sekret', 'ext_id' => $extId, 'ext_username' => 'acc', 'ext_extra' => $extra,
        ]);
    }

    private function hook(Instance $i, array $body, array $headers = [], string $query = '')
    {
        $raw = json_encode($body);
        $server = ['CONTENT_TYPE' => 'application/json'];
        foreach ($headers as $k => $v) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', $k))] = $v;
        }

        return $this->call('POST', "/api/webhooks/messenger/{$i->channel}/{$i->id}{$query}", [], [], [], $server, $raw);
    }

    public function test_line_connect_registers_webhook_and_signed_inbound(): void
    {
        Http::fake([
            'api.line.me/v2/bot/info' => Http::response(['userId' => 'Ubot', 'basicId' => '@loja', 'displayName' => 'Loja']),
            'api.line.me/v2/bot/channel/webhook/endpoint' => Http::response([]),
            'api.line.me/v2/bot/profile/*' => Http::response(['displayName' => 'Yuki']),
        ]);
        $i = app(ChannelAccounts::class)->connectMessenger($this->user, 'line', ['token' => 't', 'channel_secret' => 'cs']);
        $this->assertFalse($i->isWhatsapp());
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && str_contains($r['endpoint'], '/webhooks/messenger/line/' . $i->id));

        $body = ['events' => [['type' => 'message', 'timestamp' => 1700000000000, 'source' => ['type' => 'user', 'userId' => 'U1'], 'message' => ['type' => 'text', 'id' => 'm1', 'text' => 'konnichiwa']]]];
        $this->hook($i, $body, ['X-Line-Signature' => 'bad'])->assertStatus(401);
        $sig = base64_encode(hash_hmac('sha256', json_encode($body), 'cs', true));
        $this->hook($i, $body, ['X-Line-Signature' => $sig])->assertOk();

        $this->assertSame('Yuki', Contact::where('contact', 'ln:U1')->value('name'));
        $this->assertSame('konnichiwa', ChatMessage::first()->body);
    }

    public function test_zalo_refreshes_token_once_and_checks_signature(): void
    {
        $i = $this->account('zalo', ['app_id' => 'a', 'app_secret' => 's', 'refresh_token' => 'r1', 'oa_secret' => 'oa', 'expires_at' => 0]);
        Http::fake([
            'oauth.zaloapp.com/*' => Http::response(['access_token' => 'new', 'refresh_token' => 'r2', 'expires_in' => '90000']),
            'openapi.zalo.me/*' => Http::response(['error' => 0, 'data' => ['message_id' => 'z9']]),
        ]);
        $driver = Messengers::driver('zalo');
        $this->assertSame('z9', $driver->send($i, 'u1', 'xin chao'));
        $driver->send($i, 'u1', 'again');
        $this->assertSame('r2', $i->fresh()->ext_extra['refresh_token']);
        Http::assertSentCount(3); // one refresh, two messages

        $body = ['event_name' => 'user_send_text', 'timestamp' => '1700000000000', 'sender' => ['id' => 'u1'], 'message' => ['msg_id' => 'x1', 'text' => 'chao']];
        $mac = 'mac=' . hash('sha256', 'a' . json_encode($body) . '1700000000000' . 'oa');
        $this->hook($i, $body, ['X-ZEvent-Signature' => 'mac=nope'])->assertStatus(401);
        $this->hook($i, $body, ['X-ZEvent-Signature' => $mac])->assertOk();
        $this->assertSame(1, Contact::where('contact', 'zl:u1')->count());
    }

    public function test_allegro_polling_stores_only_new_customer_messages_and_replies(): void
    {
        $i = $this->account('allegro', ['expires_at' => time() + 3600, 'since' => 0]);
        Http::fake([
            'api.allegro.pl/messaging/threads?*' => Http::response(['threads' => [['id' => 'T1', 'lastMessageDateTime' => '2026-01-02T10:00:00Z', 'interlocutor' => ['login' => 'jan']]]]),
            'api.allegro.pl/messaging/threads/T1/messages*' => Http::response(['id' => 'a2', 'messages' => [
                ['id' => 'a2', 'text' => 'mine', 'createdAt' => '2026-01-02T10:00:00Z', 'author' => ['isInterlocutor' => false]],
                ['id' => 'a1', 'text' => 'czy jest?', 'createdAt' => '2026-01-02T09:00:00Z', 'author' => ['login' => 'jan', 'isInterlocutor' => true]],
            ]]),
        ]);
        $sync = app(MessengerSync::class);
        $this->assertSame(1, $sync->run($i));
        $this->assertSame(0, $sync->run($i->fresh()));
        $this->assertSame('jan', Contact::where('contact', 'al:T1')->value('name'));
        $this->assertSame('a2', Messengers::driver('allegro')->send($i->fresh(), 'T1', 'tak'));
    }

    public function test_trendyol_question_is_polled_and_answered(): void
    {
        $i = $this->account('trendyol', ['api_secret' => 'sec'], '123');
        Http::fake([
            '*/questions/filter*' => Http::response(['content' => [['id' => 55, 'customerId' => 7, 'userName' => 'Ali', 'text' => 'Stokta var mı?', 'creationDate' => 1700000000000]]]),
            '*/questions/55/answers' => Http::response(['answerId' => 8]),
        ]);
        $this->assertSame(1, app(MessengerSync::class)->run($i));
        $driver = Messengers::driver('trendyol');
        $this->assertSame('8', $driver->send($i, '7', 'Evet, stokta mevcut.'));
        $this->expectException(MessengerException::class);
        $driver->send($i, '7', 'kisa');
    }

    public function test_avito_webhook_needs_secret_and_ignores_own_messages(): void
    {
        $i = $this->account('avito', ['expires_at' => time() + 3600]);
        $value = fn ($author, $id) => ['payload' => ['type' => 'message', 'value' => ['id' => $id, 'chat_id' => 'u2i-a~b', 'author_id' => $author, 'type' => 'text', 'content' => ['text' => 'privet'], 'created' => 1700000000]]];
        $this->hook($i, $value(5, 'v1'), [], '?s=no')->assertStatus(401);
        $this->hook($i, $value(5, 'v1'), [], '?s=sekret')->assertOk();
        $this->hook($i, $value(999, 'v2'), [], '?s=sekret')->assertOk();
        $this->assertSame(1, ChatMessage::count());

        Http::fake(['api.avito.ru/*' => Http::response(['id' => 'o1'])]);
        $this->assertSame('o1', Messengers::driver('avito')->send($i, 'u2i-a~b', 'da'));
    }

    public function test_apple_messages_send_and_receive_through_infobip(): void
    {
        $i = $this->account('apple', ['base_url' => 'https://x.api.infobip.com'], 'biz');
        Http::fake(['x.api.infobip.com/*' => Http::response(['messages' => [['messageId' => 'p1']]])]);
        $this->assertSame('p1', Messengers::driver('apple')->send($i, 'urn:abc', 'hello'));
        Http::assertSent(fn (Request $r) => $r['messages'][0]['channel'] === 'APPLE_MB');
        $this->hook($i, ['results' => [['sender' => 'urn:abc', 'event' => 'MO', 'messageId' => 'i1', 'content' => [['type' => 'TEXT', 'text' => 'hi']]]]], [], '?s=sekret')->assertOk();
        $this->assertSame('am:urn:abc', Chat::first()->remote_jid);
    }

    public function test_rest_and_mcp_expose_the_new_channels(): void
    {
        Sanctum::actingAs($this->user->fresh());
        Http::fake(['api.line.me/*' => Http::response(['userId' => 'Ubot', 'basicId' => '@a', 'displayName' => 'A'])]);
        $this->postJson('/api/v1/channels/messenger/line', ['token' => 't', 'channel_secret' => 's'])->assertStatus(201);
        $this->getJson('/api/v1/channels?channel=line')->assertOk()->assertSee('"channel":"line"', false);

        $i = $this->account('trendyol', ['api_secret' => 'sec'], '123');
        Http::fake(['apigw.trendyol.com/*' => Http::response(['content' => []])]);
        $this->postJson('/api/v1/tools/call', ['name' => 'sync_messenger_channel', 'arguments' => ['instance_id' => $i->id]])->assertOk()->assertSee('new_messages');
        $this->postJson("/api/v1/channels/{$i->id}/sync")->assertOk();
    }

    public function test_settings_page_lists_the_new_channels(): void
    {
        $this->account('allegro');
        $this->actingAs($this->user)->get('/messengers')->assertOk()->assertSee('Zalo')->assertSee('Apple Messages')->assertSee('Trendyol');
    }
}
