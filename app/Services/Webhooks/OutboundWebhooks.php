<?php

namespace App\Services\Webhooks;

use App\Jobs\DeliverWebhookJob;
use App\Models\OutboundWebhook;
use App\Models\WebhookDelivery;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/** Sends what happens in the CRM to the customer's own URLs (Zapier, n8n, Make...), signed with HMAC-SHA256. */
class OutboundWebhooks
{
    public const EVENTS = [
        'message.received', 'deal.created', 'deal.stage', 'deal.won', 'deal.lost', 'tag.added',
        'proposal.accepted', 'proposal.declined', 'deal.stale', 'bot.handoff', 'contact.birthday', 'deal.renewal', 'conversation.closed', 'survey.answered',
        'ticket.created', 'ticket.solved', 'contract.signed', 'contract.declined', 'commission.created', 'booking.created', 'discount.requested', 'partner.registration', 'order.created', 'payment.received', 'payment.overdue',
    ];
    public const MAX_HOOKS = 10;
    public const DISABLE_AFTER = 15;

    /** Queues one delivery per active endpoint that listens to the event. Never throws. */
    public function emit(string $event, int $userId, array $ctx): void
    {
        try {
            $hooks = OutboundWebhook::where('user_id', $userId)->where('active', true)->get()->filter(fn ($h) => in_array($event, (array) $h->events, true));
            if ($hooks->isEmpty()) {
                return;
            }
            $data = Payloads::build($ctx);
            foreach ($hooks as $hook) {
                $this->queue($hook, $event, $data);
            }
        } catch (\Throwable $e) {
            Log::warning('Outbound webhook emit failed: ' . $e->getMessage());
        }
    }

    public function queue(OutboundWebhook $hook, string $event, array $data): WebhookDelivery
    {
        $uuid = (string) Str::uuid();
        $payload = json_encode(['id' => $uuid, 'event' => $event, 'created_at' => now()->toIso8601String(), 'data' => $data], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $delivery = WebhookDelivery::create(['webhook_id' => $hook->id, 'event' => $event, 'uuid' => $uuid, 'payload' => $payload]);
        DeliverWebhookJob::dispatch($delivery->id)->onQueue('default');

        return $delivery;
    }

    /** Sends the same event again (after fixing the receiving side). Keeps the delivery id, so the receiver can de-duplicate. */
    public function redeliver(WebhookDelivery $d): WebhookDelivery
    {
        $d->update(['ok' => false, 'attempts' => 0, 'status_code' => null, 'error' => null]);
        DeliverWebhookJob::dispatch($d->id)->onQueue('default');

        return $d;
    }

    /** Example body per event, for people wiring Zapier / Make / n8n before a real event happens. */
    public static function samples(): array
    {
        $contact = ['id' => 1, 'name' => 'Maria', 'phone' => '5595999990000'];
        $deal = ['id' => 10, 'title' => 'Proposal', 'value' => 1500.0, 'status' => 'open', 'stage' => 'Negotiation', 'origin' => 'whatsapp', 'contact' => $contact];
        $out = [];
        foreach (self::EVENTS as $e) {
            $out[$e] = match (true) {
                $e === 'message.received' => ['chat' => ['id' => 5, 'name' => 'Maria', 'phone' => '5595999990000', 'assigned_to' => 2], 'message' => ['id' => 99, 'type' => 'text', 'text' => 'Hello']],
                str_starts_with($e, 'deal.') || str_starts_with($e, 'proposal.') => ['deal' => $deal],
                $e === 'ticket.created' || $e === 'ticket.solved' => ['ticket' => ['id' => 3, 'number' => 12, 'subject' => 'Broken item', 'priority' => 'high', 'status' => 'open', 'due_at' => now()->addHours(8)->toIso8601String()]],
                str_starts_with($e, 'contract.') => ['contract' => ['id' => 4, 'number' => 7, 'title' => 'Service contract', 'status' => 'signed', 'total' => 1500.0], 'deal' => $deal],
                $e === 'commission.created' => ['commission' => ['id' => 8, 'deal_id' => 10, 'base' => 1500.0, 'pct' => 5.0, 'amount' => 75.0, 'status' => 'pending']],
                $e === 'booking.created' => ['booking' => ['id' => 2, 'name' => 'Maria', 'phone' => '5595999990000', 'starts_at' => now()->addDays(2)->toIso8601String(), 'ends_at' => now()->addDays(2)->addHour()->toIso8601String()]],
                $e === 'discount.requested' => ['approval' => ['id' => 6, 'deal_id' => 10, 'discount_pct' => 18.0, 'reason' => 'Large order'], 'deal' => $deal],
                $e === 'payment.received' || $e === 'payment.overdue' => ['payment' => ['id' => 3, 'order_id' => 5, 'deal_id' => 10, 'method' => 'pix', 'amount' => 1500.0, 'status' => $e === 'payment.received' ? 'paid' : 'overdue', 'due_date' => now()->toDateString()]],
                $e === 'order.created' => ['order' => ['id' => 5, 'number' => 5, 'status' => 'new', 'total' => 1500.0, 'customer_name' => 'Maria', 'customer_phone' => '5595999990000', 'deal_id' => 10], 'deal' => $deal],
                $e === 'partner.registration' => ['registration' => ['id' => 9, 'partner' => 'Reseller', 'name' => 'Acme', 'phone' => '5595999990001', 'status' => 'pending']],
                default => ['contact' => $contact],
            };
        }

        return $out;
    }

    public static function sign(string $payload, string $secret): string
    {
        return 'sha256=' . hash_hmac('sha256', $payload, $secret);
    }

    /** Only public https addresses: a webhook must not reach the server's own network. */
    public static function urlAllowed(string $url): bool
    {
        $p = parse_url($url);
        if (!$p || ($p['scheme'] ?? '') !== 'https' || empty($p['host']) || isset($p['user'])) {
            return false;
        }
        $host = $p['host'];
        $ip = filter_var($host, FILTER_VALIDATE_IP) ? $host : gethostbyname($host);
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return false;
        }

        return (bool) filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
    }
}
