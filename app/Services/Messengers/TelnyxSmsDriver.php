<?php

namespace App\Services\Messengers;

use App\Models\Instance;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * SMS through Telnyx (own carrier network, usually the cheapest per segment). ext_token = API v2 key, ext_username = sender number.
 * Inbound: put the URL shown (it carries our secret) as the webhook of the messaging profile.
 */
class TelnyxSmsDriver extends MessengerDriver
{
    private const API = 'https://api.telnyx.com/v2/';

    public function key(): string { return 'sms_telnyx'; }
    public function label(): string { return 'SMS (Telnyx)'; }
    public function contactChannel(): string { return 'sms'; }
    public function prefix(): string { return 'sm'; }
    public function icon(): string { return 'bi-chat-text'; }

    public function inboundMode(): string { return 'manual'; }
    public function secretInUrl(): bool { return true; }

    public function fields(): array
    {
        return [
            'token' => ['label' => 'Telnyx API key', 'secret' => true],
            'from' => ['label' => 'Sender number (+15551234567)', 'secret' => false],
        ];
    }

    public function connect(array $c): array
    {
        $key = trim((string) ($c['token'] ?? ''));
        $from = trim((string) ($c['from'] ?? ''));
        if (!preg_match('/^\+\d{6,15}$/', $from)) {
            throw new MessengerException(__('Sender must be a number like +15551234567 or a Messaging Service SID.'));
        }
        $this->ensureOk(Http::timeout(20)->withToken($key)->get(self::API . 'balance'), 'Telnyx');

        return ['name' => 'Telnyx ' . $from, 'username' => $from, 'ext_id' => $from, 'ext_token' => $key, 'ext_extra' => []];
    }

    public function send(Instance $instance, string $remoteId, string $text): string
    {
        $r = $this->ensureOk(Http::timeout(20)->withToken((string) $instance->ext_token)->post(self::API . 'messages', [
            'from' => $instance->ext_username, 'to' => $remoteId, 'text' => $text,
        ]), 'Telnyx');

        return (string) ($r['data']['id'] ?? uniqid('sm'));
    }

    /** MMS: Telnyx fetches media_urls. */
    public function sendMedia(Instance $instance, string $remoteId, array $media): string
    {
        $r = $this->ensureOk(Http::timeout(30)->withToken((string) $instance->ext_token)->post(self::API . 'messages', [
            'from' => $instance->ext_username, 'to' => $remoteId, 'text' => (string) $media['caption'], 'media_urls' => [$media['url']],
        ]), 'Telnyx');

        return (string) ($r['data']['id'] ?? uniqid('sm'));
    }

    public function webhook(Request $request, Instance $instance): array
    {
        abort_unless(hash_equals((string) $instance->ext_secret, (string) $request->query('s', '')), 401);

        $events = [];
        $d = (array) $request->json('data', []);
        if (($d['event_type'] ?? '') === 'message.received' && ($d['payload']['direction'] ?? 'inbound') === 'inbound') {
            $p = (array) $d['payload'];
            $from = (string) ($p['from']['phone_number'] ?? '');
            $text = (string) ($p['text'] ?? '');
            if ($from !== '') {
                $m0 = (array) ($p['media'][0] ?? []);
                $events[] = [
                    'media' => !empty($m0['url']) ? ['url' => $m0['url'], 'mime' => $m0['content_type'] ?? null] : null,
                    'remote_id' => $from, 'name' => null, 'text' => $text !== '' ? $text : null, 'type' => $text !== '' ? 'text' : 'unsupported',
                    'message_id' => (string) ($p['id'] ?? uniqid('sm')), 'timestamp' => !empty($p['received_at']) ? (strtotime((string) $p['received_at']) ?: null) : null,
                ];
            }
        }

        return ['response' => response()->json(['ok' => true]), 'events' => $events];
    }
}
