<?php

namespace App\Jobs;

use App\Models\Instance;
use App\Models\WhatsappJob;
use App\Services\Instances\InstanceHealth;
use App\Services\Instances\InstanceSendGate;
use Exception;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Carbon;

class EnviarMensagemJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected $jobModel;
    public $tries = 3;
    public $backoff = 60;

    public function __construct(WhatsappJob $jobModel)
    {
        $this->jobModel = $jobModel;
    }

    public function handle()
    {
        $config = config('services.whatsapp');
        $baseUrl = "{$config['protocol']}://{$config['url']}:{$config['port']}";
        $globalApiKey = $config['apikey'];
        $job = $this->jobModel;
        if (Cache::has('system_panic_mode')) {

            return 1;
        }

        // A retry after a timeout, or the same job queued twice, must not send a message that already left
        if ($job->status === 'processado' || $job->fresh()?->status === 'processado') {
            return;
        }

        if (!$this->isAllowedNow()) {
            // 1. Re-queue after the next allowed window
            $this->release(
                $this->secondsUntilNextWindow() + rand(60, 600)
            );

            // 2. End handle(); release() already schedules the retry
            return;
        }


        $health = app(InstanceHealth::class);
        $instance = null;

        try {
            $user = $job->user()->first();
            $entitlements = app(\App\Services\Billing\Entitlements::class);

            // Plan: account blocked or monthly quota used up after this message was queued -> keep it pending
            if ($user && !$entitlements->allows($user, 'messages_per_month')) {
                $job->update(['status' => 'pendente']);
                return;
            }

            $instance = $user ? $this->resolveInstance($user, $job) : null;
            if (!$user || !$instance) {
                $this->registrarErro("User or instance phone not configured.", null);
                return;
            }


            $contact = $job->contact()->first();
            if (!$contact) {
                $this->registrarErro("Contact not found for this job.", $instance);
                return;
            }
            // the queue can be hours old: someone who opted out (STOP, unsubscribe) or lost consent since must not be messaged
            if ($contact->ignore_me !== null || ($user->consent_required && $contact->consent_status !== 'granted')) {
                $this->jobModel->update(['instance_id' => $instance->id, 'status' => 'erro', 'tentativas' => -4, 'erro_mensagem' => 'Contact opted out or has no consent - not sent']);

                return;
            }
            if ($contact->status === "no-whatsapp") {
                $this->jobModel->update([
                    'status' => 'erro',
                    'tentativas' => -3,
                    'erro_mensagem' => 'Contact has no WhatsApp — stopping'
                ]);

                return; // it used to fall through and send anyway
            }

            $payload = is_array($job->payload) ? $job->payload : null;
            if (!$payload) {
                $item = $job->campaignItem()->first();
                if (!$item) {
                    $this->registrarErro("CampaignItem not found for this job.", $instance);
                    return;
                }
                $payload = $item->generate($job->contact_id);
            }
            $numeroDestino = $contact->contact;

            // Per-session pacing shared by all workers (Redis when CACHE_DRIVER=redis): never sleeps inside the worker,
            // a message that has to wait is simply scheduled again for later
            $gate = app(InstanceSendGate::class);
            [$mayEnter, $waitFor, $lock] = $gate->enter($instance->id);
            if (!$mayEnter) {
                static::dispatch($job)->onQueue($this->queue ?: 'disparos')->delay(now()->addSeconds($waitFor));

                return;
            }

            $sent = false;
            try {
            // STEP 1: Humanize — typing/recording presence
            $presenceType = (rand(0, 10) > 3) ? 'composing' : 'recording';
            Http::withHeaders(['apikey' => $globalApiKey])
                ->post("{$baseUrl}/chat/sendPresence/{$instance->instance_name}", [
                    "number" => $numeroDestino,
                    "presence" => $presenceType,
                    "delay" => rand(1500, 3000)
                ]);
            if (($humanize = rand((int) config('whatsapp_queue.pacing.humanize_min'), (int) config('whatsapp_queue.pacing.humanize_max'))) > 0)
                sleep($humanize);

            // STEP 2: Actual API send
            $endpoint = ltrim($job->endpoint, '/');
            $urlFinal = "{$baseUrl}/{$endpoint}{$instance->instance_name}";

            $response = Http::withHeaders([
                'apikey' => $globalApiKey,
                'Content-Type' => 'application/json'
            ])->timeout(35)->post($urlFinal, $payload);

            if ($response->successful()) {
                $dados = $response->json();
                $remoteId = $dados['key']['id'] ?? ($dados['message']['key']['id'] ?? ($dados['response']['key']['id'] ?? null));

                $job->update([
                    'instance_id' => $instance->id,
                    'status' => 'processado',
                    'message_id' => $remoteId,
                    'evolution_status' => 'sent',
                    'resposta' => $dados,
                    'erro_mensagem' => null,
                    'tentativas' => $job->tentativas + 1
                ]);
                $entitlements->consume($user, 'messages');
                $sent = true;
                $health->sendSucceeded($instance);
            } else {
                $status = $response->status();
                $body = $response->json();

                // Sanitize: mark contact when WhatsApp says number is invalid
                if ($status === 400) {

                    $exists = $body['response']['message'][0]['exists'] ?? true;
                    Log::warning("Contact ID {$contact->id} disabled: number does not exist on WhatsApp.");
                    if ($exists === false) {
                        $contact->status = 'no-whatsapp';
                        $contact->save();
                        Log::warning("Contact ID {$contact->id} disabled: number does not exist on WhatsApp.");
                        $this->registrarErro("Invalid number (contact marked inactive)", $instance);
                        return; // Stop without further retries
                    }
                }

                $this->registrarErro("API error: " . $status . " - " . $response->body(), $instance);
                if ($status >= 500 || in_array($status, [401, 403, 404], true) || $this->looksDisconnected($response->body())) {
                    $health->sendFailed($instance, $response->body());
                }
            }
            } finally {
                // STEP 3: the cool-down before this session's next send is a timestamp, not a sleep
                $gate->leave($instance->id, $lock, $sent);
            }
        } catch (\Exception $e) {
            $this->registrarErro("Exception: " . $e->getMessage(), $instance);
            if ($instance) {
                $health->sendFailed($instance, $e->getMessage());
            }
            throw $e;
        }
    }

    /**
     * Uses the session the fair queue assigned to this message when it is still connected,
     * otherwise any connected session of the user.
     */
    private function resolveInstance($user, WhatsappJob $job): ?Instance
    {
        if ($job->instance_id) {
            $assigned = Instance::where('id', $job->instance_id)
                ->where('user_id', $user->id)
                ->where('status', 'connected')
                ->first();

            if ($assigned) {
                return $assigned;
            }
        }

        return $user->getInstanceActive();
    }

    private function looksDisconnected(string $body): bool
    {
        return (bool) preg_match('/connection closed|not connected|disconnected/i', $body);
    }

    private function registrarErro($mensagem, $instance)
    {
        $this->jobModel->update([
            'instance_id' => $instance ? $instance->id : null,
            'status' => 'erro',
            'tentativas' => $this->jobModel->tentativas + 1,
            'erro_mensagem' => substr($mensagem, 0, 255)
        ]);

        Log::error("Job ID {$this->jobModel->id} failed: {$mensagem}");
    }

    public function isAllowedNow(): bool
    {
        // Force business-hours evaluation in a fixed timezone (e.g. America/Boa_Vista)
        $now = Carbon::now('America/Sao_Paulo');

        if ($now->isWeekend()) return false;

        $start = Carbon::createFromTime(9, 0, 0, 'America/Sao_Paulo');
        $end = Carbon::createFromTime(19, 0, 0, 'America/Sao_Paulo');

        return $now->between($start, $end);
    }

    public function secondsUntilNextWindow(): int
    {
        // the window opens at 09:00 on weekdays (same as isAllowedNow): waking up earlier only released the job again and again
        // until its attempts ran out
        $now = Carbon::now('America/Sao_Paulo');
        $next = $now->copy()->setTime(9, 0, 0);

        if ($now->greaterThanOrEqualTo($next)) {
            $next->addDay();
        }
        while ($next->isWeekend()) {
            $next->addDay();
        }

        return max(1, (int) $now->diffInSeconds($next, false));
    }
}
