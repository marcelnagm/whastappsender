<?php

namespace Tests\Feature;

use App\Models\AiMessage;
use App\Models\Instance;
use App\Models\User;
use App\Models\Contact;
use App\Services\AI\AiInboundMessageRecorder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

class WebhookRedeliveryTest extends TestCase
{
    use CreatesTestSchema;

    public function test_the_same_inbound_message_is_recorded_once(): void
    {
        $this->createTestSchema();
        Cache::flush();
        $u = User::create(['name' => 'a', 'email' => 'a@t.dev', 'username' => 'a', 'password' => 'x']);
        $u->forceFill(['ai_enabled' => true])->save();
        Instance::create(['user_id' => $u->id, 'name' => 'i', 'instance_name' => 'sess', 'status' => 'connected']);
        Contact::create(['user_id' => $u->id, 'name' => 'C', 'contact' => '5595981110695']);

        $data = ['key' => ['remoteJid' => '5595981110695@s.whatsapp.net', 'fromMe' => false, 'id' => 'ABC123'], 'message' => ['conversation' => 'oi']];
        $rec = app(AiInboundMessageRecorder::class);
        $rec->record('sess', $data, 'oi');
        $rec->record('sess', $data, 'oi'); // redelivery

        $this->assertSame(1, AiMessage::where('channel_message_id', 'ABC123')->count());
    }

    private function aiSetup(): array
    {
        $this->createTestSchema();
        Cache::flush();
        $u = User::create(['name' => 'a', 'email' => 'a@t.dev', 'username' => 'a', 'password' => 'x']);
        $u->forceFill(['ai_enabled' => true])->save();
        $inst = Instance::create(['user_id' => $u->id, 'name' => 'i', 'instance_name' => 'sess', 'status' => 'connected']);
        $contact = Contact::create(['user_id' => $u->id, 'name' => 'C', 'contact' => '5595981110695']);

        return [$u, $inst, $contact];
    }

    public function test_auto_reply_marks_a_message_id_as_handled_and_ignores_a_repeat(): void
    {
        $this->aiSetup();
        $data = ['key' => ['remoteJid' => '5595981110695@s.whatsapp.net', 'fromMe' => false, 'id' => 'ZZZ1'], 'message' => ['conversation' => 'oi']];

        // a repeat of a message the service already took: it stops before recording or answering anything
        Cache::put('ai:inbound:sess:ZZZ1', 1, 60);
        app(\App\Services\AI\AiAutoReplyService::class)->handleInbound('sess', $data, 'oi');
        $this->assertSame(0, AiMessage::count(), 'a delivery that was already handled is dropped before the AI is involved');

        // a first delivery is let through and marked, so the next one is recognised
        $fresh = ['key' => ['remoteJid' => '5595981110695@s.whatsapp.net', 'fromMe' => false, 'id' => 'ZZZ2'], 'message' => ['conversation' => 'oi']];
        try {
            app(\App\Services\AI\AiAutoReplyService::class)->handleInbound('sess', $fresh, 'oi');
        } catch (\Throwable $e) {
            // whatever happens further down (no AI provider in a test) is not what is checked here
        }
        $this->assertTrue(Cache::has('ai:inbound:sess:ZZZ2'));
    }

    public function test_a_queued_ai_reply_is_not_sent_to_someone_who_opted_out_meanwhile(): void
    {
        [$u, $inst, $contact] = $this->aiSetup();
        Http::fake(['*' => Http::response(['key' => ['id' => 'X']])]);
        $data = ['key' => ['remoteJid' => '5595981110695@s.whatsapp.net', 'fromMe' => false, 'id' => 'IN1'], 'message' => ['conversation' => 'oi']];
        app(AiInboundMessageRecorder::class)->record('sess', $data, 'oi');
        $session = \App\Models\AiSession::first();
        $reply = AiMessage::create(['ai_session_id' => $session->id, 'direction' => 'outbound', 'role' => 'assistant', 'content' => 'hello', 'status' => 'pending', 'provider' => 'x', 'model' => 'x']);
        $contact->forceFill(['ignore_me' => 1])->save();

        (new \App\Jobs\SendAiReplyJob($reply->id, $inst->id, $contact->id))->handle();

        Http::assertNothingSent();
        $this->assertSame('error', $reply->fresh()->status);
    }
}
