<?php

namespace Tests\Feature;

use App\Jobs\TranscribeAudioJob;
use App\Models\AiProfile;
use App\Models\Campaign;
use App\Models\CampaignItem;
use App\Models\Chat;
use App\Models\ChatMessage;
use App\Models\Contact;
use App\Models\CopilotSetting;
use App\Models\Instance;
use App\Models\TrackedLink;
use App\Models\User;
use App\Services\AI\Llm\LlmException;
use App\Services\Copilot\AudioTranscriber;
use App\Services\Copilot\LinkTracker;
use App\Services\Team\TeamRoles;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

/** Voice-note transcription and link tracking (service, jobs, public redirect, REST and MCP tools). */
class CopilotMediaTest extends TestCase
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
        Storage::fake();
        $this->owner = User::create(['name' => 'Dono', 'email' => 'd@t.dev', 'username' => 'd', 'password' => 'x', 'role' => 'admin'])->fresh();
        $this->inst = Instance::create(['user_id' => $this->owner->id, 'name' => 'n', 'instance_name' => 'i', 'status' => 'connected']);
    }

    private function agent(string $provider = 'groq'): AiProfile
    {
        return AiProfile::create(['user_id' => $this->owner->id, 'name' => 'A', 'enabled' => true, 'provider' => $provider, 'model' => 'm', 'temperature' => 0.5, 'max_tokens' => 100, 'api_key' => 'k']);
    }

    private function chat(): Chat
    {
        $c = Contact::firstOrCreate(['user_id' => $this->owner->id, 'contact' => '5595999990001'], ['name' => 'Ana Souza']);

        return Chat::firstOrCreate(['instance_id' => $this->inst->id, 'remote_jid' => '5595999990001@s.whatsapp.net'], ['user_id' => $this->owner->id, 'contact_id' => $c->id, 'name' => 'Ana']);
    }

    private function audio(Chat $chat, bool $withFile = true): ChatMessage
    {
        $m = ChatMessage::create(['chat_id' => $chat->id, 'instance_id' => $this->inst->id, 'user_id' => $this->owner->id, 'message_id' => uniqid(), 'from_me' => false, 'type' => 'audio',
            'mimetype' => 'audio/ogg; codecs=opus', 'message_timestamp' => now()]);
        if ($withFile) {
            Storage::put('chat-media/a.ogg', 'OggS-binary');
            $m->update(['media_path' => 'chat-media/a.ogg']);
        }

        return $m->fresh();
    }

    // ---- audio transcription ----------------------------------------------------------------------------------------------

    public function test_voice_note_becomes_the_message_text(): void
    {
        $this->agent();
        Http::fake(['*' => Http::response(['text' => ' Oi, quero saber o preço '])]);
        $m = $this->audio($this->chat());

        $r = app(AudioTranscriber::class)->transcribe($m, $this->owner);
        $this->assertSame(['text' => 'Oi, quero saber o preço', 'already' => false], $r);
        $m->refresh();
        $this->assertSame('Oi, quero saber o preço', $m->body);
        $this->assertNotNull($m->transcript_at);
        $this->assertTrue($m->toApi()['transcribed']);
        Http::assertSent(fn ($req) => str_contains($req->url(), '/audio/transcriptions') && $req->hasHeader('Authorization'));
        $this->assertDatabaseHas('ai_disclosures', ['user_id' => $this->owner->id, 'chars' => strlen('OggS-binary')]);

        // not paid twice
        Http::fake(['*' => Http::response(['text' => 'outro'])]);
        $this->assertTrue(app(AudioTranscriber::class)->transcribe($m, $this->owner)['already']);
        Http::assertNothingSent();
    }

    public function test_it_explains_why_it_cannot_transcribe(): void
    {
        $svc = app(AudioTranscriber::class);
        $chat = $this->chat();

        try {
            $svc->transcribe($this->audio($chat), $this->owner);
            $this->fail('no agent');
        } catch (LlmException $e) {
            $this->assertStringContainsString('Groq', $e->getMessage());
        }

        $this->agent('anthropic'); // a provider without speech to text
        try {
            $svc->transcribe($this->audio($chat), $this->owner);
            $this->fail('provider cannot');
        } catch (LlmException $e) {
            $this->assertNull($svc->profileFor($this->owner));
        }

        $this->agent();
        $text = ChatMessage::create(['chat_id' => $chat->id, 'instance_id' => $this->inst->id, 'user_id' => $this->owner->id, 'message_id' => 'z', 'from_me' => false, 'type' => 'text', 'body' => 'oi', 'message_timestamp' => now()]);
        $this->expectException(LlmException::class);
        $svc->transcribe($text, $this->owner);
    }

    public function test_large_audio_and_silence_are_refused(): void
    {
        $this->agent();
        config(['copilot.transcription.max_mb' => 1]);
        Storage::put('chat-media/a.ogg', str_repeat('a', 1048577));
        $m = $this->audio($this->chat(), false);
        $m->update(['media_path' => 'chat-media/a.ogg']);
        try {
            app(AudioTranscriber::class)->transcribe($m, $this->owner);
            $this->fail('too large');
        } catch (LlmException $e) {
            Http::assertNothingSent();
        }

        config(['copilot.transcription.max_mb' => 20]);
        Http::fake(['*' => Http::response(['text' => '  '])]);
        $this->expectException(LlmException::class);
        app(AudioTranscriber::class)->transcribe($m->fresh(), $this->owner);
    }

    public function test_job_transcribes_inbound_only_and_never_breaks(): void
    {
        $this->agent();
        Http::fake(['*' => Http::response(['text' => 'texto do áudio'])]);
        $m = $this->audio($this->chat());
        (new TranscribeAudioJob($m->id))->handle(app(AudioTranscriber::class));
        $this->assertSame('texto do áudio', $m->fresh()->body);

        $mine = $this->audio($this->chat());
        $mine->update(['from_me' => true]);
        (new TranscribeAudioJob($mine->id))->handle(app(AudioTranscriber::class));
        $this->assertNull($mine->fresh()->body);

        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['*' => Http::response('boom', 500)]);
        $x = $this->audio($this->chat());
        (new TranscribeAudioJob($x->id))->handle(app(AudioTranscriber::class)); // logs, does not throw
        $this->assertNull($x->fresh()->body);
    }

    public function test_chat_button_endpoint_and_ownership(): void
    {
        $this->agent();
        Http::fake(['*' => Http::response(['text' => 'olá'])]);
        $m = $this->audio($this->chat());
        $this->actingAs($this->owner)->postJson(route('chat.api.transcribe', $m->id))->assertOk()->assertJsonPath('message.body', 'olá')->assertJsonPath('message.transcribed', true);

        $other = User::create(['name' => 'O', 'email' => 'o@t.dev', 'username' => 'o', 'password' => 'x'])->fresh();
        $m2 = $this->audio($this->chat());
        $this->actingAs($other)->postJson(route('chat.api.transcribe', $m2->id))->assertForbidden();

        $this->actingAs($this->owner)->put(route('copilot.update'), ['max_per_day' => 5, 'max_per_contact' => 1, 'min_silence_hours' => 24, 'quiet_start' => 20, 'quiet_end' => 8, 'max_discount_pct' => 0, 'min_chance' => 0,
            'auto_transcribe' => 1, 'track_links' => 1])->assertSessionHasNoErrors();
        $s = CopilotSetting::for($this->owner->id);
        $this->assertTrue($s->auto_transcribe);
        $this->assertTrue($s->track_links);
    }

    // ---- link tracking ----------------------------------------------------------------------------------------------------

    public function test_links_are_rewritten_reused_and_validated(): void
    {
        $t = app(LinkTracker::class);
        $text = $t->rewrite('Veja https://loja.com/produto?id=1, e também http://x.com/a.', $this->owner->id, ['campaign_id' => 7, 'contact_id' => 3]);
        $this->assertStringNotContainsString('loja.com', $text);
        $this->assertMatchesRegularExpression('#Veja http://localhost/l/[A-Za-z0-9]{7}, e também http://localhost/l/[A-Za-z0-9]{7}\.#', str_replace(config('app.url'), 'http://localhost', $text));
        $this->assertSame(2, TrackedLink::count());

        $again = $t->rewrite('https://loja.com/produto?id=1', $this->owner->id, ['campaign_id' => 7, 'contact_id' => 3]);
        $this->assertSame(2, TrackedLink::count(), 'same account, address, campaign and contact: same link');
        $this->assertStringContainsString('/l/', $again);
        $other = $t->rewrite('https://loja.com/produto?id=1', $this->owner->id, ['campaign_id' => 7, 'contact_id' => 4]);
        $this->assertSame(3, TrackedLink::count(), 'another contact gets their own link');

        $this->assertSame($again, $t->rewrite($again, $this->owner->id), 'links of this system are left alone');
        $this->assertSame('sem link', $t->rewrite('sem link', $this->owner->id));
        $this->assertFalse(LinkTracker::validUrl('javascript:alert(1)'));
        $this->assertFalse(LinkTracker::validUrl('ftp://x.com'));
        $this->assertTrue(LinkTracker::validUrl('https://x.com/a?b=1'));
    }

    public function test_click_is_counted_once_per_visit_redirects_and_ignores_robots(): void
    {
        $l = app(LinkTracker::class)->create($this->owner->id, 'https://loja.com/oferta', ['campaign_id' => 5]);

        $this->get('/l/' . $l->code, ['User-Agent' => 'Mozilla/5.0 (iPhone)'])->assertRedirect('https://loja.com/oferta')->assertHeader('Referrer-Policy', 'no-referrer');
        $this->get('/l/' . $l->code, ['User-Agent' => 'Mozilla/5.0 (iPhone)'])->assertRedirect('https://loja.com/oferta');
        $this->get('/l/' . $l->code, ['User-Agent' => 'WhatsApp/2.23.20 A'])->assertRedirect('https://loja.com/oferta');
        $this->get('/l/' . $l->code, ['User-Agent' => 'facebookexternalhit/1.1'])->assertRedirect();
        $this->get('/l/' . $l->code, ['User-Agent' => ''])->assertRedirect();

        $this->assertSame(2, $l->fresh()->clicks);
        $this->assertNotNull($l->fresh()->first_clicked_at);
        $row = \DB::table('link_clicks')->where('link_id', $l->id)->first();
        $this->assertSame(64, strlen($row->visitor));
        $this->assertNotSame('127.0.0.1', $row->visitor, 'only a keyed hash of the address is kept');

        $s = app(LinkTracker::class)->stats($this->owner->id, 5);
        $this->assertSame(2, $s[0]['clicks']);
        $this->assertSame(1, $s[0]['unique']);
        $this->assertSame([5 => ['links' => 1, 'clicks' => 2, 'contacts' => 1]], app(LinkTracker::class)->byCampaign($this->owner->id));

        $this->get('/l/zzzzzzz')->assertNotFound();
    }

    public function test_campaign_messages_use_tracked_links_only_when_the_account_asks(): void
    {
        $c = Contact::create(['user_id' => $this->owner->id, 'name' => 'Ana', 'contact' => '5595999990001']);
        $camp = Campaign::create(['name' => 'BF', 'user_id' => $this->owner->id]);
        $item = CampaignItem::create(['name' => 'i', 'text' => 'Oferta: https://loja.com/bf', 'user_id' => $this->owner->id, 'campaign_id' => $camp->id]);

        $off = $item->generate($c->id);
        $this->assertStringContainsString('https://loja.com/bf', json_encode($off, JSON_UNESCAPED_SLASHES));

        CopilotSetting::create(['user_id' => $this->owner->id, 'track_links' => true]);
        $on = json_encode($item->generate($c->id), JSON_UNESCAPED_SLASHES);
        $this->assertStringNotContainsString('loja.com', $on);
        $this->assertStringContainsString('/l/', $on);
        $this->assertDatabaseHas('tracked_links', ['user_id' => $this->owner->id, 'campaign_id' => $camp->id, 'contact_id' => $c->id, 'url' => 'https://loja.com/bf']);
    }

    // ---- REST and MCP -----------------------------------------------------------------------------------------------------

    private function tool(string $name, array $args = [])
    {
        Sanctum::actingAs($this->owner);

        return $this->postJson('/api/v1/tools/call', ['name' => $name, 'arguments' => $args]);
    }

    public function test_tools_and_roles(): void
    {
        $names = collect(\App\Services\Api\ToolRegistry::definitions(true))->pluck('function.name')->all();
        foreach (['transcribe_audio', 'create_tracked_link', 'get_link_stats'] as $t) {
            $this->assertContains($t, $names);
            $this->assertArrayHasKey($t, \App\Services\Api\ToolRegistry::handlers());
        }
        $this->assertSame('chat', TeamRoles::requiredForTool('transcribe_audio'));
        $this->assertSame('automations', TeamRoles::requiredForTool('create_tracked_link'));
        $this->assertSame('reports', TeamRoles::requiredForTool('get_link_stats'));

        $this->agent();
        Http::fake(['*' => Http::response(['text' => 'quero comprar'])]);
        $chat = $this->chat();
        $m = $this->audio($chat);
        $this->tool('transcribe_audio', ['chat_id' => $chat->id, 'message_id' => $m->id])->assertOk()->assertJsonPath('result.data.text', 'quero comprar')->assertJsonPath('result.data.already_transcribed', false);
        $this->tool('transcribe_audio', ['chat_id' => $chat->id, 'message_id' => $m->id])->assertOk()->assertJsonPath('result.data.already_transcribed', true);

        $r = $this->tool('create_tracked_link', ['url' => 'https://loja.com/x', 'label' => 'Oferta'])->assertOk();
        $this->assertStringContainsString('/l/' . $r->json('result.data.code'), $r->json('result.data.short_url'));
        $this->tool('create_tracked_link', ['url' => 'javascript:alert(1)'])->assertStatus(422);
        $this->get('/l/' . $r->json('result.data.code'), ['User-Agent' => 'Mozilla/5.0'])->assertRedirect('https://loja.com/x');
        $this->tool('get_link_stats')->assertOk()->assertJsonPath('result.data.links.0.clicks', 1);
        $this->getJson('/api/v1/copilot/links/stats')->assertOk();
    }
}
