<?php

namespace App\Services\Messengers;

use App\Models\Instance;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * Apple Messages for Business through Infobip (an Apple approved Messaging Service Provider), using the Infobip Messages API.
 * Only customers start conversations. Credentials: Infobip base URL, API key and the business id (sender).
 */
class AppleDriver extends MessengerDriver
{
    public function key(): string { return 'apple'; }
    public function label(): string { return 'Apple Messages'; }
    public function prefix(): string { return 'am'; }
    public function icon(): string { return 'bi-apple'; }
    public function inboundMode(): string { return 'manual'; }
    public function secretInUrl(): bool { return true; }

    public function fields(): array
    {
        return [
            'base_url' => ['label' => 'Infobip base URL (https://xxxxx.api.infobip.com)', 'secret' => false],
            'token' => ['label' => 'API key', 'secret' => true],
            'sender' => ['label' => 'Apple business ID', 'secret' => false],
        ];
    }

    private function base(string $url): string
    {
        $host = parse_url($url, PHP_URL_HOST);
        if (!str_starts_with($url, 'https://') || !$host || !str_ends_with($host, '.infobip.com')) {
            throw new MessengerException(__('Use the https base URL of your Infobip account (…api.infobip.com).'));
        }

        return rtrim($url, '/');
    }

    public function connect(array $c): array
    {
        $base = $this->base((string) ($c['base_url'] ?? ''));
        $sender = trim((string) ($c['sender'] ?? ''));
        $key = trim((string) ($c['token'] ?? ''));
        if ($sender === '' || $key === '') {
            throw new MessengerException(__('Fill in all the credentials.'));
        }

        return ['name' => 'Apple Messages', 'username' => $sender, 'ext_id' => $sender, 'ext_token' => $key, 'ext_extra' => ['base_url' => $base]];
    }

    public function send(Instance $instance, string $remoteId, string $text): string
    {
        $r = $this->ensureOk(
            Http::timeout(20)->withHeaders(['Authorization' => 'App ' . $instance->ext_token])->post($this->base((string) ($instance->ext_extra['base_url'] ?? '')) . '/messages-api/1/messages', [
                'messages' => [[
                    'channel' => 'APPLE_MB', 'sender' => $instance->ext_id, 'destinations' => [['to' => $remoteId]],
                    'content' => ['body' => ['type' => 'TEXT', 'text' => $text]],
                ]],
            ]),
            'Apple Messages'
        );

        return (string) ($r['messages'][0]['messageId'] ?? uniqid('am'));
    }

    public function webhook(Request $request, Instance $instance): array
    {
        abort_unless(hash_equals((string) $instance->ext_secret, (string) $request->query('s', '')), 401);

        $events = [];
        foreach ((array) $request->json('results', []) as $m) {
            $from = (string) ($m['sender'] ?? $m['from'] ?? '');
            if ($from === '' || ($m['event'] ?? 'MO') !== 'MO') {
                continue;
            }
            $content = (array) ($m['content'] ?? []);
            $first = (array) ($content[0] ?? $content['body'] ?? $m['message'] ?? []);
            $text = (string) ($first['text'] ?? '');
            $events[] = [
                'remote_id' => $from, 'name' => null, 'text' => $text !== '' ? $text : null, 'type' => $text !== '' ? 'text' : 'unsupported',
                'message_id' => (string) ($m['messageId'] ?? uniqid('am')),
                'timestamp' => !empty($m['receivedAt']) ? (strtotime((string) $m['receivedAt']) ?: null) : null,
            ];
        }

        return ['response' => response()->json(['ok' => true]), 'events' => $events];
    }
}
