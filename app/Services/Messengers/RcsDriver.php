<?php

namespace App\Services\Messengers;

use App\Models\Instance;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * RCS Business Messaging through an aggregator (Infobip RCS API). Credentials: base URL of the account (https://xxxx.api.infobip.com),
 * API key and the approved RCS sender. Inbound messages arrive at a webhook URL configured in the aggregator portal
 * (the URL printed after connecting, which carries a secret).
 */
class RcsDriver extends MessengerDriver
{
    public function key(): string { return 'rcs'; }
    public function label(): string { return 'RCS'; }
    public function prefix(): string { return 'rc'; }
    public function icon(): string { return 'bi-phone'; }

    public function inboundMode(): string { return 'manual'; }
    public function secretInUrl(): bool { return true; }

    public function fields(): array
    {
        return [
            'base_url' => ['label' => 'Infobip base URL (https://xxxxx.api.infobip.com)', 'secret' => false],
            'token' => ['label' => 'API key', 'secret' => true],
            'sender' => ['label' => 'RCS sender', 'secret' => false],
        ];
    }

    private function base(array|Instance $src): string
    {
        $url = is_array($src) ? (string) ($src['base_url'] ?? '') : (string) ($src->ext_extra['base_url'] ?? '');
        $host = parse_url($url, PHP_URL_HOST);
        if (!str_starts_with($url, 'https://') || !$host || !str_ends_with($host, '.infobip.com')) {
            throw new MessengerException(__('Use the https base URL of your Infobip account (…api.infobip.com).'));
        }

        return rtrim($url, '/');
    }

    public function connect(array $c): array
    {
        $base = $this->base($c);
        $sender = trim((string) ($c['sender'] ?? ''));
        $key = trim((string) ($c['token'] ?? ''));
        if ($sender === '' || $key === '') {
            throw new MessengerException(__('API key and RCS sender are required.'));
        }

        return ['name' => 'RCS ' . $sender, 'username' => $sender, 'ext_id' => $sender, 'ext_token' => $key, 'ext_extra' => ['base_url' => $base]];
    }

    public function register(Instance $instance): void
    {
        // inbound delivery is configured in the aggregator portal with webhookUrl($instance, true)
    }

    public function send(Instance $instance, string $remoteId, string $text): string
    {
        $r = $this->ensureOk(
            Http::timeout(20)->withHeaders(['Authorization' => 'App ' . $instance->ext_token])->post($this->base($instance) . '/rcs/2/messages', [
                'messages' => [['sender' => $instance->ext_id, 'destinations' => [['to' => $remoteId]], 'content' => ['type' => 'TEXT', 'text' => $text]]],
            ]),
            'RCS'
        );

        return (string) ($r['messages'][0]['messageId'] ?? $r['bulkId'] ?? uniqid('rc'));
    }

    public function sendMedia(Instance $instance, string $remoteId, array $media): string
    {
        $call = fn (array $content) => $this->ensureOk(
            Http::timeout(30)->withHeaders(['Authorization' => 'App ' . $instance->ext_token])->post($this->base($instance) . '/rcs/2/messages', [
                'messages' => [['sender' => $instance->ext_id, 'destinations' => [['to' => $remoteId]], 'content' => $content]],
            ]),
            'RCS'
        );
        $r = $call(['type' => 'FILE', 'file' => ['url' => $media['url']]]);
        if ($media['caption']) {
            $this->send($instance, $remoteId, $media['caption']);
        }

        return (string) ($r['messages'][0]['messageId'] ?? uniqid('rc'));
    }

    public function webhook(Request $request, Instance $instance): array
    {
        abort_unless(hash_equals((string) $instance->ext_secret, (string) $request->query('s', '')), 401);

        $events = [];
        foreach ((array) $request->json('results', []) as $m) {
            // current Infobip inbound payload names the customer "sender"; older one "from"
            $from = (string) ($m['sender'] ?? $m['from'] ?? '');
            $text = (string) ($m['message']['text'] ?? $m['content']['text'] ?? '');
            if ($from === '' || (!isset($m['message']) && !isset($m['content']))) { // delivery reports carry neither
                continue;
            }
            $events[] = [
                'remote_id' => ltrim($from, '+'), 'name' => null, 'text' => $text !== '' ? $text : null, 'type' => $text !== '' ? 'text' : 'unsupported',
                'message_id' => (string) ($m['messageId'] ?? uniqid('rc')),
                'timestamp' => !empty($m['receivedAt']) ? (strtotime((string) $m['receivedAt']) ?: null) : null,
            ];
        }

        return ['response' => response()->json(['ok' => true]), 'events' => $events];
    }
}
