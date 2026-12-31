<?php

namespace Tests\Feature;

use App\Jobs\SendChatMessageJob;
use App\Models\Chat;
use App\Models\ChatMessage;
use App\Models\Contact;
use App\Models\Instance;
use App\Models\User;
use App\Services\Messengers\Messengers;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

class MessengerMediaTest extends TestCase
{
    use CreatesTestSchema;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTestSchema();
        Storage::fake();
        config(['app.url' => 'https://crm.test']);
        $this->user = User::create(['name' => 'u', 'email' => 'u@t.dev', 'username' => 'u', 'password' => 'x']);
    }

    private function account(string $channel, array $extra = []): Instance
    {
        return Instance::create([
            'user_id' => $this->user->id, 'name' => $channel, 'instance_name' => $channel . '-1', 'status' => 'connected', 'channel' => $channel,
            'ext_token' => 'tok', 'ext_secret' => 'sekret', 'ext_id' => '55', 'ext_username' => '+15550001111', 'ext_extra' => $extra,
        ]);
    }

    private function media(Instance $i, string $jid, string $type, string $mime, string $name, string $caption = 'legenda'): ChatMessage
    {
        $c = Contact::create(['user_id' => $this->user->id, 'contact' => $jid, 'status' => $i->channel]);
        $chat = Chat::create(['user_id' => $this->user->id, 'instance_id' => $i->id, 'remote_jid' => $jid, 'contact_id' => $c->id]);
        ChatMessage::create(['chat_id' => $chat->id, 'instance_id' => $i->id, 'user_id' => $this->user->id, 'message_id' => 'in' . $jid, 'from_me' => false, 'type' => 'text', 'body' => 'oi', 'status' => 'received', 'message_timestamp' => now()]);
        Storage::put('chat-media/x/' . $name, 'BINARY');

        return ChatMessage::create(['chat_id' => $chat->id, 'instance_id' => $i->id, 'user_id' => $this->user->id, 'message_id' => null, 'from_me' => true, 'type' => $type, 'mimetype' => $mime, 'file_name' => $name, 'media_path' => 'chat-media/x/' . $name, 'body' => $caption, 'status' => 'pending', 'message_timestamp' => now()]);
    }

    private function send(ChatMessage $m): ChatMessage
    {
        app()->call([new SendChatMessageJob($m->id), 'handle']);

        return $m->fresh();
    }

    public function test_url_based_providers_get_a_signed_link_and_caption(): void
    {
        Http::fake([
            'api.twilio.com/*' => Http::response(['sid' => 'SM1']),
            'api.telnyx.com/*' => Http::response(['data' => ['id' => 't1']]),
            'chatapi.viber.com/*' => Http::response(['status' => 0, 'message_token' => 'v1']),
            'x.api.infobip.com/*' => Http::response(['messages' => [['messageId' => 'r1']]]),
        ]);

        foreach ([['sms_twilio', 'sm:+5511900000000', []], ['sms_telnyx', 'sm:+5511900000001', []], ['viber', 'vb:u1', []], ['rcs', 'rc:55119', ['base_url' => 'https://x.api.infobip.com']]] as [$ch, $jid, $extra]) {
            $i = $this->account($ch, $extra);
            $m = $this->send($this->media($i, $jid, 'image', 'image/png', $ch . '.png'));
            $this->assertSame('sent', $m->status, $ch . ': ' . $m->error);
        }

        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'Messages.json') && str_contains($r['MediaUrl'], '/instagram-media/') && str_contains($r['MediaUrl'], 'signature=') && $r['Body'] === 'legenda');
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/v2/messages') && str_contains($r['media_urls'][0], 'signature='));
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), 'send_message') && $r['type'] === 'picture' && $r['text'] === 'legenda');
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/rcs/2/messages') && ($r['messages'][0]['content']['type'] ?? '') === 'FILE');
    }

    public function test_viber_document_sends_file_with_size_and_name(): void
    {
        Http::fake(['chatapi.viber.com/*' => Http::response(['status' => 0, 'message_token' => 'v2'])]);
        $m = $this->send($this->media($this->account('viber'), 'vb:u2', 'document', 'application/pdf', 'proposta.pdf'));

        $this->assertSame('sent', $m->status, (string) $m->error);
        Http::assertSent(fn (Request $r) => ($r['type'] ?? '') === 'file' && $r['file_name'] === 'proposta.pdf' && $r['size'] === 6);
    }

    public function test_max_uploads_then_attaches_token(): void
    {
        Http::fake([
            'platform-api2.max.ru/uploads*' => Http::response(['url' => 'https://upload.max.test/u/1', 'token' => 'TK']),
            'upload.max.test/*' => Http::response(['ok' => true]),
            'platform-api2.max.ru/messages*' => Http::response(['message' => ['body' => ['mid' => 'm1']]]),
        ]);
        $m = $this->send($this->media($this->account('max'), 'mx:9', 'document', 'application/pdf', 'a.pdf'));

        $this->assertSame('sent', $m->status, (string) $m->error);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/messages?user_id=9') && $r['attachments'][0]['type'] === 'file' && $r['attachments'][0]['payload']['token'] === 'TK');
    }

    public function test_vk_photo_upload_flow(): void
    {
        Http::fake([
            'api.vk.com/method/photos.getMessagesUploadServer' => Http::response(['response' => ['upload_url' => 'https://upload.vk.test/p']]),
            'upload.vk.test/*' => Http::response(['server' => 1, 'photo' => '[]', 'hash' => 'h']),
            'api.vk.com/method/photos.saveMessagesPhoto' => Http::response(['response' => [['owner_id' => -5, 'id' => 77]]]),
            'api.vk.com/method/messages.send' => Http::response(['response' => 123]),
        ]);
        $m = $this->send($this->media($this->account('vk'), 'vk:5', 'image', 'image/jpeg', 'p.jpg'));

        $this->assertSame('sent', $m->status, (string) $m->error);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'messages.send') && str_contains($r->body(), 'attachment=photo-5_77'));
    }

    public function test_wechat_image_uploads_and_documents_are_refused(): void
    {
        Http::fake([
            'api.weixin.qq.com/cgi-bin/token*' => Http::response(['access_token' => 'AT']),
            'api.weixin.qq.com/cgi-bin/media/upload*' => Http::response(['media_id' => 'MID']),
            'api.weixin.qq.com/cgi-bin/message/*' => Http::response(['errcode' => 0]),
        ]);
        $i = $this->account('wechat');
        $this->assertSame('sent', $this->send($this->media($i, 'wx:o1', 'image', 'image/png', 'a.png'))->status);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'custom/send') && ($r['msgtype'] ?? '') === 'image' && $r['image']['media_id'] === 'MID');

        $doc = $this->send($this->media($i, 'wx:o2', 'document', 'application/pdf', 'a.pdf'));
        $this->assertSame('error', $doc->status);
    }

    public function test_inbound_attachments_are_stored_like_whatsapp_media(): void
    {
        Http::fake(['files.test/*' => Http::response('PNGDATA', 200, ['Content-Type' => 'image/png'])]);
        $i = $this->account('viber');
        $body = json_encode(['event' => 'message', 'timestamp' => 1700000000000, 'message_token' => 7, 'sender' => ['id' => 'u9', 'name' => 'Ana'],
            'message' => ['type' => 'picture', 'media' => 'https://files.test/pic.png', 'text' => 'olha']]);
        $this->call('POST', "/api/webhooks/messenger/viber/{$i->id}", [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_VIBER_CONTENT_SIGNATURE' => hash_hmac('sha256', $body, 'tok')], $body)->assertOk();

        $m = ChatMessage::first();
        $this->assertSame('image', $m->type);
        $this->assertSame('olha', $m->body);
        $this->assertSame('image/png', $m->mimetype);
        Storage::assertExists($m->media_path);
    }

    public function test_inbound_media_from_private_or_http_hosts_is_not_fetched(): void
    {
        Http::fake();
        $i = $this->account('sms_telnyx');
        foreach (['https://127.0.0.1/x.png', 'http://files.test/x.png'] as $n => $url) {
            $this->postJson("/api/webhooks/messenger/sms_telnyx/{$i->id}?s=sekret", ['data' => ['event_type' => 'message.received', 'payload' => ['id' => 'p' . $n, 'direction' => 'inbound', 'text' => '', 'from' => ['phone_number' => '+5511900009999'], 'media' => [['url' => $url, 'content_type' => 'image/png']]]]])->assertOk();
        }
        $this->assertSame(2, ChatMessage::count());
        $this->assertSame(0, ChatMessage::whereNotNull('media_path')->count());
        Http::assertNothingSent();
    }

    public function test_twilio_mms_inbound_downloads_with_basic_auth(): void
    {
        Http::fake(['media.files.test/*' => Http::response('JPG', 200, ['Content-Type' => 'image/jpeg'])]);
        $i = $this->account('sms_twilio');
        $i->update(['ext_id' => 'AC' . str_repeat('1', 32)]);
        $params = ['From' => '+5511977776666', 'Body' => '', 'MessageSid' => 'MM1', 'NumMedia' => '1', 'MediaUrl0' => 'https://media.files.test/1', 'MediaContentType0' => 'image/jpeg'];
        $data = Messengers::driver('sms_twilio')->webhookUrl($i->fresh(), true);
        ksort($params);
        foreach ($params as $k => $v) {
            $data .= $k . $v;
        }
        $this->post("/api/webhooks/messenger/sms_twilio/{$i->id}?s=sekret", $params, ['X-Twilio-Signature' => base64_encode(hash_hmac('sha1', $data, 'tok', true))])->assertOk();

        $this->assertSame('image', ChatMessage::first()->type);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'media.files.test') && $r->hasHeader('Authorization'));
    }

    public function test_media_redirect_is_followed_without_credentials_and_only_to_safe_hosts(): void
    {
        Http::fake([
            'api.media.test/ok' => Http::response('', 307, ['Location' => 'https://cdn.media.test/file']),
            'api.media.test/bad' => Http::response('', 307, ['Location' => 'https://127.0.0.1/file']),
            'cdn.media.test/*' => Http::response('img', 200, ['Content-Type' => 'image/png']),
        ]);

        $file = \App\Services\Messengers\MediaFetcher::fetch('https://api.media.test/ok', ['AC1', 'tok']);
        $this->assertSame('img', $file['binary'] ?? null);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'cdn.media.test') && !$r->hasHeader('Authorization'));
        $this->assertNull(\App\Services\Messengers\MediaFetcher::fetch('https://api.media.test/bad', ['AC1', 'tok']));
    }

    public function test_rest_send_accepts_base64_and_link_and_requires_text_or_file(): void
    {
        Http::fake([
            'chatapi.viber.com/*' => fn () => Http::response(['status' => 0, 'message_token' => uniqid('v')]),
            'files.test/*' => Http::response('%PDF-1.4 data', 200, ['Content-Type' => 'application/pdf']),
        ]);
        $this->user->forceFill(['role' => 'admin'])->save();
        \Laravel\Sanctum\Sanctum::actingAs($this->user->fresh());
        $i = $this->account('viber');
        $c = Contact::create(['user_id' => $this->user->id, 'contact' => 'vb:u5', 'status' => 'viber']);
        $chat = Chat::create(['user_id' => $this->user->id, 'instance_id' => $i->id, 'remote_jid' => 'vb:u5', 'contact_id' => $c->id, 'last_message_at' => now()]);
        ChatMessage::create(['chat_id' => $chat->id, 'instance_id' => $i->id, 'user_id' => $this->user->id, 'message_id' => 'in5', 'from_me' => false, 'type' => 'text', 'body' => 'oi', 'status' => 'received', 'message_timestamp' => now()]);

        $this->postJson("/api/v1/conversations/{$chat->id}/messages", [])->assertStatus(422);
        $this->postJson("/api/v1/conversations/{$chat->id}/messages", ['text' => 'veja', 'file_base64' => 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==', 'file_name' => 'f.png'])->assertCreated();

        $this->postJson("/api/v1/conversations/{$chat->id}/messages", ["file_url" => "https://files.test/doc.pdf"])->assertCreated()->assertJsonPath('data.message.type', 'document');

        $types = ChatMessage::where('chat_id', $chat->id)->where('from_me', true)->orderBy('id')->pluck('type')->all();
        $this->assertSame(['image', 'document'], $types);
        $this->assertNotNull(ChatMessage::where('type', 'document')->first()->media_path);
    }
}
