<?php

namespace Tests\Feature;

use App\Jobs\SendChatMessageJob;
use App\Jobs\TranscribeAudioJob;
use App\Models\AiProfile;
use App\Models\CallNote;
use App\Models\Chat;
use App\Models\ChatMessage;
use App\Models\Contact;
use App\Models\CopilotSetting;
use App\Models\Instance;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

/** Voice assistant: summary + tasks from voice notes, voice replies (text to speech), REST and MCP. */
class VoiceTest extends TestCase
{
    use CreatesTestSchema;

    private User $owner;
    private Chat $chat;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTestSchema();
        Redis::spy();
        Queue::fake();
        Cache::flush();
        Storage::fake();
        $this->owner = User::create(['name' => 'Dono', 'email' => 'd@t.dev', 'username' => 'd', 'password' => 'x', 'role' => 'admin'])->fresh();
        $inst = Instance::create(['user_id' => $this->owner->id, 'name' => 'n', 'instance_name' => 'i', 'status' => 'connected']);
        $c = Contact::create(['user_id' => $this->owner->id, 'name' => 'Ana', 'contact' => '5595999912345']);
        $this->chat = Chat::create(['user_id' => $this->owner->id, 'instance_id' => $inst->id, 'contact_id' => $c->id, 'remote_jid' => '5595999912345@s.whatsapp.net', 'name' => 'Ana']);
        Sanctum::actingAs($this->owner);
        config(['ai.providers.openai.speech_enabled' => true]);
    }

    private function agent(): void
    {
        AiProfile::create(['user_id' => $this->owner->id, 'name' => 'A', 'enabled' => true, 'provider' => 'openai', 'model' => 'm', 'temperature' => 0.5, 'max_tokens' => 400, 'api_key' => 'k']);
    }

    private function note(?string $text = null): ChatMessage
    {
        return ChatMessage::create(['chat_id' => $this->chat->id, 'instance_id' => $this->chat->instance_id, 'user_id' => $this->owner->id, 'from_me' => false, 'type' => 'audio',
            'body' => $text, 'transcript_at' => $text ? now() : null, 'status' => 'received', 'message_timestamp' => now()]);
    }

    private const NOTE = '{"summary":"Cliente quer o plano anual.","decisions":["Plano anual"],"action_items":[{"title":"Enviar proposta","owner":"us","due_in_days":1},{"title":"Pagar sinal","owner":"customer","due_in_days":null}],"sentiment":"positive"}';

    private function fakeAi(?string $spoken = null): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(function ($r) use ($spoken) {
            if (isset($r->data()['modalities'])) {
                return Http::response(['choices' => [['message' => ['audio' => ['data' => base64_encode('MP3DATA'), 'transcript' => $spoken ?? $r->data()['messages'][1]['content']]]]]]);
            }
            if (str_contains($r->url(), '/audio/transcriptions')) {
                return Http::response(['text' => str_repeat('Quero fechar o plano anual hoje. ', 12)]);
            }

            return Http::response(['choices' => [['message' => ['content' => self::NOTE]]], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1]]);
        });
    }

    public function test_voice_reply_is_spoken_stored_and_queued(): void
    {
        $this->agent();
        $this->fakeAi();
        $r = $this->postJson("/api/v1/copilot/conversations/{$this->chat->id}/voice-reply", ['text' => 'Olá Ana, sua proposta está pronta.'])->assertCreated();
        $m = ChatMessage::find($r->json('data.message_id'));
        $this->assertSame('audio', $m->type);
        $this->assertSame('voice', $m->source);
        $this->assertSame('MP3DATA', Storage::get($m->media_path));
        Http::assertSent(fn ($q) => isset($q->data()['modalities']) && $q->data()['messages'][1]['content'] === 'Olá Ana, sua proposta está pronta.' && $q->data()['model'] === 'gpt-audio-1.5');
        Queue::assertPushed(SendChatMessageJob::class);
    }

    public function test_voice_reply_respects_opt_out_missing_agent_and_size(): void
    {
        $this->postJson("/api/v1/copilot/conversations/{$this->chat->id}/voice-reply", ['text' => 'oi'])->assertStatus(422);
        $this->agent();
        $this->fakeAi();
        $this->postJson("/api/v1/copilot/conversations/{$this->chat->id}/voice-reply", ['text' => str_repeat('a', 1500)])->assertStatus(422);
        $this->chat->contact->forceFill(['consent_status' => 'revoked'])->save();
        $this->postJson("/api/v1/copilot/conversations/{$this->chat->id}/voice-reply", ['text' => 'oi'])->assertStatus(422);
        Http::assertNotSent(fn ($q) => isset($q->data()['modalities']));
        Queue::assertNothingPushed();
    }

    public function test_voice_note_summary_creates_note_and_only_our_tasks(): void
    {
        $this->agent();
        $this->fakeAi();
        $m = $this->note('Quero o plano anual, pode mandar a proposta amanhã?');
        $r = $this->postJson("/api/v1/copilot/conversations/{$this->chat->id}/messages/{$m->id}/voice-summary")->assertCreated();
        $this->assertSame('Cliente quer o plano anual.', $r->json('data.summary'));
        $this->assertSame('audio', CallNote::first()->source);
        $this->assertSame(['Enviar proposta'], Task::pluck('title')->all());
    }

    public function test_auto_summary_only_for_long_notes_and_when_enabled(): void
    {
        $this->agent();
        $this->fakeAi();
        $m = $this->note();
        Storage::put('chat-media/x.ogg', 'OGG');
        $m->update(['media_path' => 'chat-media/x.ogg', 'mimetype' => 'audio/ogg']);

        (new TranscribeAudioJob($m->id))->handle(app(\App\Services\Copilot\AudioTranscriber::class));
        $this->assertSame(0, CallNote::count(), 'option off');

        CopilotSetting::updateOrCreate(['user_id' => $this->owner->id], ['voice_summary' => true]);
        $m->update(['transcript_at' => null, 'body' => null]);
        (new TranscribeAudioJob($m->id))->handle(app(\App\Services\Copilot\AudioTranscriber::class));
        $this->assertSame(1, CallNote::count());
        $m->update(['transcript_at' => null, 'body' => null]);
        (new TranscribeAudioJob($m->id))->handle(app(\App\Services\Copilot\AudioTranscriber::class));
        $this->assertSame(1, CallNote::count(), 'one summary per voice note');
    }

    public function test_openai_voice_is_off_until_turned_on(): void
    {
        config(['ai.providers.openai.speech_enabled' => false]);
        $this->agent();
        $this->fakeAi();
        $r = $this->postJson("/api/v1/copilot/conversations/{$this->chat->id}/voice-reply", ['text' => 'oi'])->assertStatus(422);
        $this->assertStringContainsString('AI_SPEECH_OPENAI_ENABLED', $r->getContent());
        Http::assertNothingSent();
    }

    public function test_audio_that_says_something_else_is_not_sent(): void
    {
        $this->agent();
        $this->fakeAi('Claro, o desconto é de 90 por cento.');
        $this->postJson("/api/v1/copilot/conversations/{$this->chat->id}/voice-reply", ['text' => 'O desconto é de 10 por cento.'])->assertStatus(422);
        Queue::assertNothingPushed();
    }

    public function test_mcp_tools_and_permissions(): void
    {
        $names = collect(\App\Services\Api\ToolRegistry::definitions(true))->pluck('function.name');
        foreach (['summarize_voice_note', 'send_voice_reply'] as $t) {
            $this->assertTrue($names->contains($t));
            $this->assertSame('chat', \App\Services\Team\TeamRoles::requiredForTool($t));
        }
        $this->agent();
        $this->fakeAi();
        $this->postJson('/api/v1/tools/call', ['name' => 'send_voice_reply', 'arguments' => ['chat_id' => $this->chat->id, 'text' => 'Olá']])->assertSuccessful();
        Queue::assertPushed(SendChatMessageJob::class);
    }
}
