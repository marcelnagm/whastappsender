<?php

namespace Tests\Feature;

use App\Jobs\EnviarMensagemJob;
use App\Models\Contact;
use App\Models\Instance;
use App\Models\User;
use App\Models\WhatsappJob;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\CreatesTestSchema;
use Tests\TestCase;

class SendJobSafetyTest extends TestCase
{
    use CreatesTestSchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTestSchema();
        Cache::flush();
        Carbon::setTestNow(Carbon::parse('2026-12-07 10:00', 'America/Sao_Paulo')); // Monday, inside the sending window
        config(['services.whatsapp.url' => 'evo.test', 'services.whatsapp.port' => '8080', 'services.whatsapp.protocol' => 'http',
            'whatsapp_queue.pacing.humanize_min' => 0, 'whatsapp_queue.pacing.humanize_max' => 0]);
        Http::fake(['*' => Http::response(['key' => ['id' => 'X']])]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function make(string $contactStatus, string $jobStatus): WhatsappJob
    {
        $u = User::create(['name' => 'a', 'email' => 'a@t.dev', 'username' => 'a', 'password' => 'x']);
        Instance::create(['user_id' => $u->id, 'name' => 'i', 'instance_name' => 'sess', 'status' => 'connected']);
        $c = Contact::create(['user_id' => $u->id, 'name' => 'C', 'contact' => '5511999990001', 'status' => $contactStatus]);

        return WhatsappJob::create(['user_id' => $u->id, 'contact_id' => $c->id, 'endpoint' => '/message/sendText/', 'status' => $jobStatus, 'tentativas' => 0, 'payload' => ['text' => 'hi']]);
    }

    public function test_contact_without_whatsapp_is_not_messaged(): void
    {
        $job = $this->make('no-whatsapp', 'pendente');
        (new EnviarMensagemJob($job))->handle();

        Http::assertNothingSent();
        $this->assertSame('erro', $job->fresh()->status);
    }

    public function test_contact_who_opted_out_after_queueing_is_not_messaged(): void
    {
        $job = $this->make('ativo', 'pendente');
        $job->contact->forceFill(['ignore_me' => 1])->save();
        (new EnviarMensagemJob($job))->handle();

        Http::assertNothingSent();
        $this->assertSame('erro', $job->fresh()->status);
    }

    public function test_a_job_that_was_already_sent_is_not_sent_again(): void
    {
        $job = $this->make('ativo', 'processado');
        (new EnviarMensagemJob($job))->handle();

        Http::assertNothingSent();
        $this->assertSame('processado', $job->fresh()->status);
    }

    public function test_a_pending_job_is_sent_once(): void
    {
        $job = $this->make('ativo', 'pendente');
        (new EnviarMensagemJob($job))->handle();

        $this->assertSame('processado', $job->fresh()->status);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'message/sendText'));
    }

    public function test_queued_campaign_chat_message_and_ai_reply_skip_someone_who_opted_out(): void
    {
        $job = $this->make('ativo', 'pendente');
        $contact = $job->contact;
        $contact->forceFill(['ignore_me' => 1])->save();
        $inst = Instance::first();
        $chat = \App\Models\Chat::create(['user_id' => $contact->user_id, 'instance_id' => $inst->id, 'remote_jid' => $contact->contact, 'contact_id' => $contact->id]);
        $m = \App\Models\ChatMessage::create(['chat_id' => $chat->id, 'instance_id' => $inst->id, 'user_id' => $contact->user_id, 'from_me' => true, 'source' => 'campaign', 'type' => 'text', 'body' => 'x', 'status' => 'pending', 'message_timestamp' => now()]);

        app()->call([new \App\Jobs\SendChatMessageJob($m->id), 'handle']);

        Http::assertNothingSent();
        $this->assertSame('error', $m->fresh()->status);
    }
}
