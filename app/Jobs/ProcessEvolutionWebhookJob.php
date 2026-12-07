<?php

namespace App\Jobs;

use App\Models\Instance;
use App\Models\Contact;
use App\Models\User;
use App\Models\WhatsappJob;
use App\Services\AI\AiAutoReplyService;
use App\Services\AI\AiInboundMessageRecorder;
use App\Services\AI\AgentResponder;
use App\Services\AI\AiProfileResolver;
use App\Services\Chat\ChatMessageRecorder;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Log;

class ProcessEvolutionWebhookJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected $payload;

    public function __construct(array $payload)
    {
        $this->payload = $payload;
    }

    public function handle()
    {
        $event = $this->payload['event'] ?? null;
        $instanceName = $this->payload['instance'] ?? null;
        $data = $this->payload['data'] ?? [];

        // Chat (WhatsApp Web clone): persist messages/statuses. Never blocks the existing flows below.
        $this->recordChat((string) $event, (string) $instanceName, (array) $data);

        try {
            switch ($event) {
                case 'messages.update':
                    // Single-message status payload
                    $this->handleMessageStatus($data);
                    break;

                case 'messages.upsert':
                    $this->handleNewMessage($instanceName, $data);
                    break;

                case 'connection.update':
                    $this->handleInstanceUpdate($instanceName, $data);
                    break;
            }
        } catch (\Exception $e) {
            Log::error("ProcessEvolutionWebhookJob failed: " . $e->getMessage());
            throw $e;
        }
    }

    /**
     * Feeds the chat tables from Evolution events.
     * "send.message" is emitted for messages sent through the API (campaigns, AI, chat).
     */
    private function recordChat(string $event, string $instanceName, array $data): void
    {
        if ($instanceName === '' || !in_array($event, ['messages.upsert', 'send.message', 'messages.update', 'messages.set', 'messaging-history.set'], true)) {
            return;
        }

        // History delivered by WhatsApp right after pairing ({messages: [...]}, a list, or one record)
        if (in_array($event, ['messages.set', 'messaging-history.set'], true)) {
            $this->recordHistory($instanceName, $data);

            return;
        }

        try {
            $recorder = app(ChatMessageRecorder::class);
            $items = isset($data[0]) && is_array($data[0]) ? $data : [$data];

            foreach ($items as $item) {
                if ($event === 'messages.update') {
                    $recorder->recordStatus($instanceName, (array) $item);
                } else {
                    $recorder->recordUpsert($instanceName, (array) $item);
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Chat recorder failed: ' . $e->getMessage());
        }
    }

    /**
     * Handle status for one outbound message (Evolution v2.3).
     */
    private function handleMessageStatus(array $data)
    {
if(config('whatsapp.debug_webhook_status'))
Log::info(json_encode($data));
        // Direct extraction of message id and status (uppercase keys in map)
        $msgId = $data['keyId'] ?? null;
        
        // v2.3 often nests the new status under 'update'
        $statusRaw = $data['status'] ?? null;

        if (!$msgId || !$statusRaw) {
            if (config('app.debug')) Log::warning('Webhook status: incomplete payload', ['id' => $msgId, 'status' => $statusRaw]);
            return;
        }

        $this->updateJobStatus($msgId, (string) $statusRaw);

        // LID sync: use ACK event to map LID <-> phone contact
        $remoteJid = $data['key']['remoteJid'] ?? null;
        $senderPn = $data['key']['senderPn'] ?? null;
        if ($remoteJid && str_contains($remoteJid, '@lid') && $senderPn) {
            $this->syncLidWithContact($remoteJid, $senderPn);
        }
    }

    /**
     * Map Evolution status and persist on our job row.
     */
    private function updateJobStatus(string $msgId, string $statusRaw)
    {
        $map = [
            'SERVER_ACK'   => 'sent',
            'DELIVERY_ACK' => 'delivered',
            'READ'         => 'read',
            'PLAYED'       => 'played',
            'ERROR'        => 'error'
        ];

        // Normalize whitespace/case so downstream consumers stay consistent
        $statusKey = strtoupper(trim($statusRaw));
        $finalStatus =$statusRaw;
        $affected = WhatsappJob::where('message_id', $msgId)->update([
            'evolution_status' => $finalStatus,
            'updated_at' => now()
        ]);

        // A receipt finally arrived: a contact deactivated for being unreachable is reachable again
        if ($affected > 0 && in_array(strtolower($finalStatus), \App\Services\Contacts\UnresponsiveContacts::DELIVERED, true)) {
            $contactId = WhatsappJob::where('message_id', $msgId)->value('contact_id');
            if ($contactId) {
                \App\Services\Contacts\UnresponsiveContacts::reactivate((int) $contactId);
            }
        }

        if ($affected === 0) {
            #Log::warning("ACK received ($statusKey) but message_id not found: $msgId");
        } elseif (config('app.debug')) {
            Log::info("Job updated: $msgId -> $finalStatus");
        }
    }

    private function handleNewMessage($instanceName, $data)
    {
        $this->debugWebhook('New message received (messages.upsert)', [
            'instance' => $instanceName,
            'remoteJid' => $data['key']['remoteJid'] ?? null,
            'messageId' => $data['key']['id'] ?? null,
            'fromMe' => $data['key']['fromMe'] ?? null,
            'payload' => $data,
        ]);

        if ($this->isGroupMessage($data)) {
            $this->debugWebhook('Message ignored (group chat)', [
                'remoteJid' => $data['key']['remoteJid'] ?? null,
            ]);
            return;
        }

        // if ($data['key']['fromMe'] ?? false) {
        //     $this->debugWebhook('Message ignored (fromMe)', [
        //         'remoteJid' => $data['key']['remoteJid'] ?? null,
        //     ]);
        //     return;
        // }

        $whatsappId = $this->resolveContactId($data);
        if (!$whatsappId) {
            $this->debugWebhook('Message ignored: contact could not be resolved', [
                'remoteJid' => $data['key']['remoteJid'] ?? null,
                'senderPn' => $data['key']['senderPn'] ?? null,
            ]);
            return;
        }

        $text = $data['message']['conversation'] 
              ?? $data['message']['extendedTextMessage']['text'] 
              ?? '';

        app(AiInboundMessageRecorder::class)->record((string) $instanceName, (array) $data, (string) $text);
        $this->debugWebhook('Inbound message recorded for AI', [
            'instance' => $instanceName,
            'whatsappId' => $whatsappId,
            'textPreview' => mb_substr(trim((string) $text), 0, 200),
        ]);

        // only what the customer types counts: an attendant writing "stop" must not opt the customer out
        if (!($data['key']['fromMe'] ?? false) && \App\Services\Consent\Consent::keyword($text)) {
            $this->processConsentKeyword((string) $instanceName, (string) $whatsappId, (string) $text);
            $this->debugWebhook('Consent keyword processed', [
                'instance' => $instanceName,
                'whatsappId' => $whatsappId,
            ]);
            return;
        }

        if ($this->handleWelcomeReply((string) $instanceName, (string) $whatsappId, (string) $text)) {
            $this->debugWebhook('Inbound reply handled by welcome flow', [
                'instance' => $instanceName,
                'whatsappId' => $whatsappId,
            ]);
            return;
        }

        $this->debugWebhook('Forwarding message to AI flow', [
            'instance' => $instanceName,
            'whatsappId' => $whatsappId,
        ]);
        app(AiAutoReplyService::class)->handleInbound((string) $instanceName, (array) $data, (string) $text);
    }

    private function isGroupMessage(array $data): bool
    {
        $remoteJid = $data['key']['remoteJid'] ?? '';
        return str_contains($remoteJid, '@g.us');
    }

    private function recordHistory(string $instanceName, array $data): void
    {
        $items = $data['messages'] ?? (isset($data[0]) ? $data : [$data]);
        $recorder = app(ChatMessageRecorder::class);

        foreach ((array) $items as $item) {
            try {
                $recorder->recordUpsert($instanceName, (array) $item, true);
            } catch (\Throwable $e) {
                Log::warning('History message not recorded: ' . $e->getMessage());
            }
        }
    }

    private function handleInstanceUpdate($name, $data)
    {
        $state = $data['state'] ?? null;
        $instance = Instance::where('instance_name', $name)->first();
        if (!$instance || $state === null) {
            return;
        }

        // 'connecting' is a transient state of a session that is (re)pairing: only 'open' / 'close' decide
        if ($state === 'connecting') {
            return;
        }

        app(\App\Services\Instances\InstanceHealth::class)->report($instance, $state === 'open');
    }

    private function syncLidWithContact($lid, $senderPn)
    {
        if (str_contains($lid, '@g')) return;
        $cleanNumber = explode('@', $senderPn)[0];
        Contact::where('contact', $cleanNumber)->update(['lid' => $lid]);
    }

    private function resolveContactId($data)
    {
        $remoteJid = $data['key']['remoteJid'] ?? '';
        $senderPn = $data['key']['senderPn'] ?? null;
        return (str_contains($remoteJid, '@lid') && $senderPn) 
            ? explode('@', $senderPn)[0] 
            : explode('@', $remoteJid)[0];
    }

    /** "#sair" / "#entrar" (and the configured words): only the contact of the account that owns this number is touched. */
    private function processConsentKeyword(string $instanceName, string $whatsappId, string $text): void
    {
        $instance = Instance::where('instance_name', $instanceName)->first();
        if (!$instance) {
            return;
        }

        $consent = app(\App\Services\Consent\Consent::class);
        foreach (Contact::where('user_id', $instance->user_id)->where('contact', $whatsappId)->get() as $contact) {
            $action = $consent->handleKeyword($contact, $text, $instance);
            try { // the database is the record; this set is only a fast copy for the send workers
                $action === 'revoked'
                    ? Redis::sadd("blacklist:instance:{$instanceName}", $whatsappId)
                    : Redis::srem("blacklist:instance:{$instanceName}", $whatsappId);
            } catch (\Throwable $e) {
                Log::warning('Opt-out list not updated in Redis: ' . $e->getMessage());
            }
        }
    }

    private function handleWelcomeReply(string $instanceName, string $whatsappId, string $text): bool
    {
        $instance = Instance::where('instance_name', $instanceName)->first();
        if (!$instance) {
            return false;
        }

        $pendingKey = "welcome:pending_reply:user:{$instance->user_id}";
        if (!Redis::sismember($pendingKey, $whatsappId)) {
            return false;
        }

        $contact = Contact::where('user_id', $instance->user_id)
            ->where('contact', $whatsappId)
            ->first();

        if (!$contact) {
            return false;
        }

        $user = User::find($instance->user_id);
        if (!$user) {
            return false;
        }

        $campaignItemId = Redis::hget("welcome:contact_campaign:user:{$instance->user_id}", $whatsappId) ?: null;
        $reply = $this->generateWelcomeReply($user, $instance, $text);

        $job = WhatsappJob::create([
            'endpoint' => '/message/sendText/',
            'status' => 'pendente',
            'payload' => [
                'number' => $contact->contact,
                'text' => $reply,
            ],
            'campaign_item_id' => $campaignItemId,
            'user_id' => $instance->user_id,
            'contact_id' => $contact->id,
            // answer through the number the lead wrote to
            'instance_id' => $instance->id,
            'tentativas' => 0,
        ]);

        \App\Jobs\EnviarMensagemJob::dispatch($job)->onQueue('disparos');

        Redis::srem($pendingKey, $whatsappId);
        Redis::hdel("welcome:contact_campaign:user:{$instance->user_id}", $whatsappId);

        return true;
    }

    private function generateWelcomeReply(User $user, Instance $instance, string $text): string
    {
        $fallback = 'Perfect — thanks for replying. Can I walk you through the next details now?';

        $profile = app(AiProfileResolver::class)->forInstance($user, $instance);
        if (!$profile) {
            return $fallback;
        }

        $result = app(AgentResponder::class)->generateReply($profile, [
            [
                'role' => 'user',
                'content' => "Inbound message from lead after first contact: {$text}. Generate a short, friendly reply that moves the conversation forward.",
            ],
        ]);

        return trim((string) ($result['reply'] ?? '')) ?: $fallback;
    }

    private function debugWebhook(string $message, array $context = []): void
    {
        if (!config('services.ai.debug_webhook', false)) {
            return;
        }

        Log::info('[AI_WEBHOOK_DEBUG] ' . $message, $context);
    }
}

