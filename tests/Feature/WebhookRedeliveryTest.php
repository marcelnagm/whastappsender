<?php

namespace Tests\Feature;

use App\Models\AiMessage;
use App\Models\Instance;
use App\Models\User;
use App\Models\Contact;
use App\Services\AI\AiInboundMessageRecorder;
use Illuminate\Support\Facades\Cache;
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
}
