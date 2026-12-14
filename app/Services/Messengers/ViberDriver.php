<?php

namespace App\Services\Messengers;

use App\Models\Instance;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/** Viber Bot API (chatapi.viber.com/pa). Webhook calls are signed: X-Viber-Content-Signature = HMAC-SHA256(body, token). */
class ViberDriver extends MessengerDriver
{
    private const API = 'https://chatapi.viber.com/pa/';

    public function key(): string { return 'viber'; }
    public function label(): string { return 'Viber'; }
    public function prefix(): string { return 'vb'; }
    public function icon(): string { return 'bi-telephone'; }

    public function fields(): array
    {
        return ['token' => ['label' => 'Viber bot token', 'secret' => true]];
    }

    private function call(string $token, string $method, array $body): array
    {
        $json = Http::timeout(20)->withHeaders(['X-Viber-Auth-Token' => $token])->post(self::API . $method, $body)->json() ?? [];
        if ((int) ($json['status'] ?? 1) !== 0) {
            throw new MessengerException('Viber: ' . ($json['status_message'] ?? 'request failed'));
        }

        return $json;
    }

    public function connect(array $c): array
    {
        $token = trim((string) ($c['token'] ?? ''));
        $info = $this->call($token, 'get_account_info', []);

        return [
            'name' => (string) ($info['name'] ?? 'Viber'), 'username' => (string) ($info['uri'] ?? ($info['id'] ?? '')),
            'ext_id' => (string) ($info['id'] ?? ''), 'ext_token' => $token, 'ext_extra' => [],
        ];
    }

    public function register(Instance $instance): void
    {
        $this->requireHttps($instance);
        $this->call((string) $instance->ext_token, 'set_webhook', [
            'url' => $this->webhookUrl($instance), 'event_types' => ['message', 'conversation_started'], 'send_name' => true,
        ]);
    }

    public function unregister(Instance $instance): void
    {
        try {
            $this->call((string) $instance->ext_token, 'set_webhook', ['url' => '']);
        } catch (\Throwable $e) {
        }
    }

    public function send(Instance $instance, string $remoteId, string $text): string
    {
        $r = $this->call((string) $instance->ext_token, 'send_message', [
            'receiver' => $remoteId, 'min_api_version' => 1, 'sender' => ['name' => mb_substr($instance->name ?: 'Support', 0, 28)],
            'type' => 'text', 'text' => $text,
        ]);

        return (string) ($r['message_token'] ?? uniqid('vb'));
    }

    public function sendMedia(Instance $instance, string $remoteId, array $media): string
    {
        $base = ['receiver' => $remoteId, 'min_api_version' => 1, 'sender' => ['name' => mb_substr($instance->name ?: 'Support', 0, 28)]];
        $body = match ($media['type']) {
            'image' => ['type' => 'picture', 'media' => $media['url'], 'text' => mb_substr($media['caption'] ?: ' ', 0, 120)],
            'video' => ['type' => 'video', 'media' => $media['url'], 'size' => (int) $media['size']],
            default => ['type' => 'file', 'media' => $media['url'], 'size' => (int) $media['size'], 'file_name' => $media['name']],
        };
        $r = $this->call((string) $instance->ext_token, 'send_message', $base + $body);
        if ($media['caption'] && $media['type'] !== 'image') {
            $this->send($instance, $remoteId, $media['caption']);
        }

        return (string) ($r['message_token'] ?? uniqid('vb'));
    }

    public function webhook(Request $request, Instance $instance): array
    {
        $sig = (string) $request->header('X-Viber-Content-Signature', '');
        abort_unless($sig !== '' && hash_equals(hash_hmac('sha256', $request->getContent(), (string) $instance->ext_token), strtolower($sig)), 401);

        $d = $request->json()->all();
        $events = [];
        if (($d['event'] ?? '') === 'message' && !empty($d['sender']['id'])) {
            $m = (array) ($d['message'] ?? []);
            $media = in_array($m['type'] ?? '', ['picture', 'video', 'file'], true) && !empty($m['media'])
                ? ['url' => $m['media'], 'name' => $m['file_name'] ?? null] : null;
            $events[] = [
                'media' => $media,
                'remote_id' => (string) $d['sender']['id'], 'name' => $d['sender']['name'] ?? null,
                'text' => in_array($m['type'] ?? 'text', ['text', 'picture'], true) ? (string) ($m['text'] ?? '') : null,
                'type' => ($m['type'] ?? 'text') === 'text' ? 'text' : 'unsupported',
                'message_id' => (string) ($d['message_token'] ?? uniqid('vb')),
                'timestamp' => isset($d['timestamp']) ? intdiv((int) $d['timestamp'], 1000) : null,
            ];
        }

        return ['response' => response()->json(['ok' => true]), 'events' => $events];
    }
}
