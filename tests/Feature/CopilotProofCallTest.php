<?php

namespace Tests\Feature;

use App\Jobs\ReadPaymentProofJob;
use App\Models\AiProfile;
use App\Models\CallNote;
use App\Models\Chat;
use App\Models\ChatMessage;
use App\Models\Contact;
use App\Models\CopilotSetting;
use App\Models\Instance;
use App\Models\PaymentProof;
use App\Models\Task;
use App\Models\User;
use App\Services\AI\Llm\LlmException;
use App\Services\Copilot\CallSummarizer;
use App\Services\Copilot\PaymentProofReader;
use App\Services\Pipeline\SalesPipeline;
use App\Services\Team\TeamRoles;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

/** Payment proofs read from images and call notes (services, job, screens, REST and MCP tools). */
class CopilotProofCallTest extends TestCase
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

    private function agent(string $provider = 'groq'): void
    {
        AiProfile::create(['user_id' => $this->owner->id, 'name' => 'A', 'enabled' => true, 'provider' => $provider, 'model' => 'm', 'temperature' => 0.5, 'max_tokens' => 400, 'api_key' => 'k']);
    }

    private function reply(string $text): array
    {
        return ['choices' => [['message' => ['content' => $text]]], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1]];
    }

    private function chat(string $name = 'Ana'): Chat
    {
        $c = Contact::create(['user_id' => $this->owner->id, 'name' => $name, 'contact' => '55959999' . random_int(10000, 99999)]);

        return Chat::create(['user_id' => $this->owner->id, 'instance_id' => $this->inst->id, 'contact_id' => $c->id, 'remote_jid' => $c->contact . '@s.whatsapp.net', 'name' => $name]);
    }

    private function image(Chat $chat, bool $withFile = true): ChatMessage
    {
        $m = ChatMessage::create(['chat_id' => $chat->id, 'instance_id' => $this->inst->id, 'user_id' => $this->owner->id, 'message_id' => uniqid(), 'from_me' => false, 'type' => 'image',
            'mimetype' => 'image/jpeg', 'message_timestamp' => now()]);
        if ($withFile) {
            Storage::put('chat-media/p' . $m->id . '.jpg', 'JPEGDATA');
            $m->update(['media_path' => 'chat-media/p' . $m->id . '.jpg']);
        }

        return $m->fresh();
    }

    private function deal(Chat $chat, string $title, float $value)
    {
        $f = app(SalesPipeline::class);

        return $f->open($f->defaultFor($this->owner), ['title' => $title, 'value' => $value, 'chat_id' => $chat->id, 'contact_id' => $chat->contact_id]);
    }

    private function tool(string $name, array $args = [])
    {
        Sanctum::actingAs($this->owner);

        return $this->postJson('/api/v1/tools/call', ['name' => $name, 'arguments' => $args]);
    }

    private const PROOF = '{"is_payment_proof":true,"amount":"1.234,56","currency":"BRL","date":"03/12/2026","payer":"Ana Souza","bank":"Nubank","reference":"E123","confidence":"high"}';

    // ---- payment proofs ---------------------------------------------------------------------------------------------------

    public function test_parser_reads_amounts_in_both_formats_and_rejects_unreadable(): void
    {
        $this->assertSame(1234.56, PaymentProofReader::parse(self::PROOF)['amount']);
        $this->assertSame(1234.56, PaymentProofReader::parse('{"is_payment_proof":true,"amount":"1,234.56"}')['amount']);
        $this->assertSame(50.0, PaymentProofReader::parse('{"is_payment_proof":true,"amount":50}')['amount']);
        $this->assertSame(0.5, PaymentProofReader::parse('{"is_payment_proof":true,"amount":"0,50"}')['amount']);

        $noAmount = PaymentProofReader::parse('{"is_payment_proof":true,"amount":null}');
        $this->assertFalse($noAmount['is_proof'], 'a receipt without a readable amount proves nothing');
        $this->assertFalse(PaymentProofReader::parse('{"is_payment_proof":false,"amount":100}')['is_proof']);
        $this->assertNull(PaymentProofReader::parse('não sei'));
        $this->assertNull(PaymentProofReader::parse('{"amount":10}'));
        $this->assertSame('E123', PaymentProofReader::parse(self::PROOF)['reference']);
    }

    public function test_image_is_read_matched_to_the_deal_and_nothing_is_paid(): void
    {
        $this->agent();
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['*' => Http::response($this->reply(self::PROOF))]);
        $chat = $this->chat();
        $deal = $this->deal($chat, 'Plano', 1234.56);
        $this->deal($chat, 'Outro', 99);
        $m = $this->image($chat);

        $p = app(PaymentProofReader::class)->read($m, $this->owner);
        $this->assertTrue($p->is_proof);
        $this->assertSame(1234.56, $p->amount);
        $this->assertSame('exact', $p->match);
        $this->assertSame($deal->id, $p->deal_id);
        $this->assertSame('pending', $p->status);
        $this->assertSame('open', $deal->fresh()->status, 'reading never pays');
        Http::assertSent(fn ($r) => str_contains($r->url(), '/chat/completions') && str_contains(json_encode($r->data()), 'image_url') && str_contains(json_encode($r->data()), base64_encode('JPEGDATA')));
        $this->assertDatabaseHas('ai_disclosures', ['user_id' => $this->owner->id]);

        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['*' => Http::response([], 500)]);
        $this->assertSame($p->id, app(PaymentProofReader::class)->read($m, $this->owner)->id, 'cached');
        Http::assertNothingSent();
    }

    public function test_no_match_and_several_matches(): void
    {
        $this->agent();
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['*' => Http::response($this->reply(self::PROOF))]);
        $none = $this->chat('Bia');
        $this->deal($none, 'Barato', 10);
        $this->assertSame('none', app(PaymentProofReader::class)->read($this->image($none), $this->owner)->match);

        $many = $this->chat('Caio');
        $this->deal($many, 'A', 1234.56);
        $this->deal($many, 'B', 1234.56);
        $p = app(PaymentProofReader::class)->read($this->image($many), $this->owner);
        $this->assertSame('multiple', $p->match);
        $this->assertNull($p->deal_id);
    }

    public function test_confirm_closes_the_order_and_dismiss_only_records(): void
    {
        $this->agent();
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['*' => Http::response($this->reply(self::PROOF))]);
        $chat = $this->chat();
        $deal = $this->deal($chat, 'Plano', 1234.56);
        $svc = app(PaymentProofReader::class);
        $p = $svc->read($this->image($chat), $this->owner);

        $done = $svc->review($p, $this->owner, 'confirm');
        $this->assertSame('confirmed', $done->status);
        $this->assertSame('won', $deal->fresh()->status);
        $this->assertSame($this->owner->id, (int) $done->decided_by);

        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $svc->review($done, $this->owner, 'dismiss');
    }

    public function test_confirm_without_a_matching_deal_is_refused_but_dismiss_works(): void
    {
        $this->agent();
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['*' => Http::response($this->reply(self::PROOF))]);
        $p = app(PaymentProofReader::class)->read($this->image($this->chat()), $this->owner);
        $svc = app(PaymentProofReader::class);
        try {
            $svc->review($p, $this->owner, 'confirm');
            $this->fail('no deal');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }
        $this->assertSame('dismissed', $svc->review($p->fresh(), $this->owner, 'dismiss')->status);
    }

    public function test_refusals(): void
    {
        $svc = app(PaymentProofReader::class);
        $chat = $this->chat();
        $img = $this->image($chat);
        try {
            $svc->read($img, $this->owner);
            $this->fail('no agent');
        } catch (LlmException $e) {
            $this->assertStringContainsString('Groq', $e->getMessage());
        }
        $this->agent('anthropic');
        $this->assertNull($svc->profileFor($this->owner), 'provider that cannot see images');

        $text = ChatMessage::create(['chat_id' => $chat->id, 'instance_id' => $this->inst->id, 'user_id' => $this->owner->id, 'message_id' => 'z', 'from_me' => false, 'type' => 'text', 'body' => 'oi', 'message_timestamp' => now()]);
        $this->expectException(LlmException::class);
        $svc->read($text, $this->owner);
    }

    public function test_not_a_receipt_is_saved_but_not_listed_and_garbage_is_an_error(): void
    {
        $this->agent();
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['*' => Http::response($this->reply('{"is_payment_proof":false,"amount":null,"confidence":"high"}'))]);
        $chat = $this->chat();
        $p = app(PaymentProofReader::class)->read($this->image($chat), $this->owner);
        $this->assertFalse($p->is_proof);
        $this->assertSame([], app(PaymentProofReader::class)->list($this->owner->id));

        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['*' => Http::response($this->reply('desculpe, não consigo'))]);
        $this->expectException(LlmException::class);
        app(PaymentProofReader::class)->read($this->image($chat), $this->owner);
    }

    public function test_job_reads_inbound_images_and_ignores_our_own(): void
    {
        $this->agent();
        $chat = $this->chat();
        $m = $this->image($chat);
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['*' => Http::response($this->reply(self::PROOF))]);
        (new ReadPaymentProofJob($m->id))->handle(app(PaymentProofReader::class));
        $this->assertSame(1, PaymentProof::count());

        $out = ChatMessage::create(['chat_id' => $chat->id, 'instance_id' => $this->inst->id, 'user_id' => $this->owner->id, 'message_id' => 'o', 'from_me' => true, 'type' => 'image', 'message_timestamp' => now()]);
        (new ReadPaymentProofJob($out->id))->handle(app(PaymentProofReader::class));
        $this->assertSame(1, PaymentProof::count(), 'our own images are never read');
    }

    public function test_chat_button_screen_and_ownership(): void
    {
        $this->agent();
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['*' => Http::response($this->reply(self::PROOF))]);
        $chat = $this->chat();
        $deal = $this->deal($chat, 'Plano', 1234.56);
        $m = $this->image($chat);
        $this->actingAs($this->owner)->postJson(route('chat.api.proof', $m->id))->assertOk()->assertJsonPath('match', 'exact')->assertJsonPath('is_proof', true);

        $other = User::create(['name' => 'O', 'email' => 'o@t.dev', 'username' => 'o', 'password' => 'x'])->fresh();
        $this->actingAs($other)->postJson(route('chat.api.proof', $m->id))->assertForbidden();

        $proof = PaymentProof::first();
        $this->actingAs($this->owner)->get(route('copilot.tools'))->assertOk()->assertSee('Payment proofs to review')->assertSee('Confirm payment');
        $this->actingAs($this->owner)->post(route('copilot.tools.proof', $proof->id), ['action' => 'confirm'])->assertRedirect();
        $this->assertSame('won', $deal->fresh()->status);
        $this->assertContains($this->actingAs($other)->post(route('copilot.tools.proof', $proof->id), ['action' => 'dismiss'])->status(), [403, 404]);

        $this->actingAs($this->owner)->put(route('copilot.update'), ['max_per_day' => 5, 'max_per_contact' => 1, 'min_silence_hours' => 24, 'quiet_start' => 20, 'quiet_end' => 8, 'max_discount_pct' => 0,
            'min_chance' => 0, 'read_proofs' => 1])->assertSessionHasNoErrors();
        $this->assertTrue(CopilotSetting::for($this->owner->id)->read_proofs);
    }

    // ---- call notes -------------------------------------------------------------------------------------------------------

    private const NOTE = '{"summary":"Cliente pediu desconto de 10%.","decisions":["Enviar nova proposta"],"action_items":[{"title":"Enviar proposta revisada","owner":"us","due_in_days":1},{"title":"Aprovar internamente","owner":"customer","due_in_days":null},"Ligar na sexta"],"sentiment":"positive"}';

    public function test_parser_cleans_the_note(): void
    {
        $p = CallSummarizer::parse("```json\n" . self::NOTE . "\n```");
        $this->assertSame('Cliente pediu desconto de 10%.', $p['summary']);
        $this->assertSame(['Enviar nova proposta'], $p['decisions']);
        $this->assertSame([['title' => 'Enviar proposta revisada', 'owner' => 'us', 'due_in_days' => 1], ['title' => 'Aprovar internamente', 'owner' => 'customer', 'due_in_days' => null],
            ['title' => 'Ligar na sexta', 'owner' => 'us', 'due_in_days' => null]], $p['action_items']);
        $this->assertSame('positive', $p['sentiment']);
        $this->assertNull(CallSummarizer::parse('sem json'));
        $this->assertNull(CallSummarizer::parse('{"summary":"","action_items":[]}'));
    }

    public function test_text_transcript_becomes_a_note_and_only_our_items_become_tasks(): void
    {
        $this->agent();
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['*' => Http::response($this->reply(self::NOTE))]);
        $chat = $this->chat();
        $n = app(CallSummarizer::class)->summarize($this->owner, 'Conversa sobre preço e prazo', null, 'x.mp3', ['title' => 'Ligação Ana', 'chat_id' => $chat->id, 'create_tasks' => true]);

        $this->assertSame('Ligação Ana', $n->title);
        $this->assertSame('text', $n->source);
        $this->assertSame($chat->contact_id, $n->contact_id);
        $this->assertSame(2, $n->tasks_created);
        $this->assertSame(2, Task::where('user_id', $this->owner->id)->count());
        $this->assertDatabaseMissing('tasks', ['title' => 'Aprovar internamente']);
        $this->assertDatabaseHas('tasks', ['title' => 'Enviar proposta revisada', 'contact_id' => $chat->contact_id, 'chat_id' => $chat->id]);
    }

    public function test_no_tasks_unless_asked(): void
    {
        $this->agent();
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['*' => Http::response($this->reply(self::NOTE))]);
        $n = app(CallSummarizer::class)->summarize($this->owner, 'texto', null, 'x.mp3');
        $this->assertSame(0, $n->tasks_created);
        $this->assertSame(0, Task::count());
    }

    public function test_audio_is_transcribed_first_and_pii_is_masked_for_the_summary(): void
    {
        $this->agent();
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake([
            '*/audio/transcriptions' => Http::response(['text' => 'Meu email é ana@x.com e falamos do plano']),
            '*' => Http::response($this->reply(self::NOTE)),
        ]);
        $n = app(CallSummarizer::class)->summarize($this->owner, null, 'RIFFaudio', 'call.wav');
        $this->assertSame('audio', $n->source);
        $this->assertStringContainsString('ana@x.com', $n->transcript, 'the note keeps the transcript');
        $sent = Http::recorded()->filter(fn ($p) => str_contains($p[0]->url(), '/chat/completions'))->map(fn ($p) => json_encode($p[0]->data()))->last();
        $this->assertStringNotContainsString('ana@x.com', $sent);
    }

    public function test_call_refusals(): void
    {
        $svc = app(CallSummarizer::class);
        try {
            $svc->summarize($this->owner, 'texto', null, 'x.mp3');
            $this->fail('no agent');
        } catch (LlmException $e) {
            $this->assertStringContainsString('AI agent', $e->getMessage());
        }
        $this->agent();
        try {
            $svc->summarize($this->owner, '   ', null, 'x.mp3');
            $this->fail('empty');
        } catch (LlmException $e) {
            $this->assertStringContainsString('nothing to summarize', $e->getMessage());
        }
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $svc->summarize($this->owner, 'texto', null, 'x.mp3', ['contact_id' => 999999]);
    }

    public function test_contact_of_another_account_is_refused(): void
    {
        $this->agent();
        $other = User::create(['name' => 'O', 'email' => 'o@t.dev', 'username' => 'o', 'password' => 'x'])->fresh();
        $theirs = Contact::create(['user_id' => $other->id, 'name' => 'Z', 'contact' => '5511999990000']);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        app(CallSummarizer::class)->summarize($this->owner, 'texto', null, 'x.mp3', ['contact_id' => $theirs->id]);
    }

    public function test_call_screen_upload_and_list(): void
    {
        $this->agent();
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['*/audio/transcriptions' => Http::response(['text' => 'conversa gravada']), '*' => Http::response($this->reply(self::NOTE))]);
        $this->actingAs($this->owner)->post(route('copilot.tools.call'), ['title' => 'Reunião', 'create_tasks' => 1, 'audio' => UploadedFile::fake()->createWithContent('r.mp3', 'ID3-audio-bytes')])->assertRedirect()->assertSessionHas('success');
        $this->assertSame('audio', CallNote::first()->source);
        $this->actingAs($this->owner)->post(route('copilot.tools.call'), ['title' => 'x'])->assertSessionHasErrors('transcript');
        $this->actingAs($this->owner)->get(route('copilot.tools'))->assertOk()->assertSee('Reunião');
    }

    // ---- REST and MCP -----------------------------------------------------------------------------------------------------

    public function test_tools_roles_and_rest(): void
    {
        $names = collect(\App\Services\Api\ToolRegistry::definitions(true))->pluck('function.name')->all();
        foreach (['read_payment_proof', 'list_payment_proofs', 'review_payment_proof', 'summarize_call', 'list_call_notes'] as $t) {
            $this->assertContains($t, $names);
            $this->assertArrayHasKey($t, \App\Services\Api\ToolRegistry::handlers());
        }
        $this->assertSame('chat', TeamRoles::requiredForTool('read_payment_proof'));
        $this->assertSame('automations', TeamRoles::requiredForTool('review_payment_proof'));
        $this->assertSame('automations', TeamRoles::requiredForTool('list_payment_proofs'));
        $this->assertSame('chat', TeamRoles::requiredForTool('summarize_call'));

        $this->agent();
        $chat = $this->chat();
        $deal = $this->deal($chat, 'Plano', 1234.56);
        $m = $this->image($chat);
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['*' => Http::response($this->reply(self::PROOF))]);
        $r = $this->tool('read_payment_proof', ['chat_id' => $chat->id, 'message_id' => $m->id])->assertOk()->assertJsonPath('result.data.match', 'exact');
        $id = $r->json('result.data.id');
        $this->tool('list_payment_proofs')->assertOk()->assertJsonPath('result.data.0.id', $id);
        $this->getJson('/api/v1/copilot/proofs?status=all')->assertOk();
        $this->tool('review_payment_proof', ['proof_id' => $id, 'action' => 'confirm'])->assertOk()->assertJsonPath('result.data.status', 'confirmed');
        $this->assertSame('won', $deal->fresh()->status);
        $this->tool('review_payment_proof', ['proof_id' => $id, 'action' => 'confirm'])->assertStatus(422);
        $this->tool('review_payment_proof', ['proof_id' => $id, 'action' => 'delete'])->assertStatus(422);

        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['*' => Http::response($this->reply(self::NOTE))]);
        $this->tool('summarize_call', ['transcript' => 'Falamos de preço', 'chat_id' => $chat->id, 'create_tasks' => true])->assertOk()->assertJsonPath('result.data.tasks_created', 2)->assertJsonPath('result.data.decisions.0', 'Enviar nova proposta');
        $this->tool('summarize_call', [])->assertStatus(422);
        $this->tool('summarize_call', ['audio_base64' => '***not base64***'])->assertStatus(422);
        $this->tool('list_call_notes')->assertOk()->assertJsonCount(1, 'result.data');
        $this->getJson('/api/v1/copilot/calls?contact_id=' . $chat->contact_id)->assertOk()->assertJsonCount(1, 'data');

        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['*/audio/transcriptions' => Http::response(['text' => 'gravado']), '*' => Http::response($this->reply(self::NOTE))]);
        $this->tool('summarize_call', ['audio_base64' => base64_encode('RIFFxxxx'), 'audio_name' => 'a.wav'])->assertOk()->assertJsonPath('result.data.source', 'audio');
    }
}
