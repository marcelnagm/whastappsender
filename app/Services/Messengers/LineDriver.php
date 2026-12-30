<?php

namespace App\Services\Messengers;

use App\Models\Instance;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/** LINE Messaging API. Credentials: channel access token (long-lived) and channel secret. Webhooks: X-Line-Signature = base64(HMAC-SHA256(body, secret)). */
class LineDriver extends MessengerDriver
{
    private const API = 'https://api.line.me/v2/bot';

    public function key(): string { return 'line'; }
    public function label(): string { return 'LINE'; }
    public function prefix(): string { return 'ln'; }
    public function icon(): string { return 'bi-line'; }

    public function fields(): array
    {
        return [
            'token' => ['label' => 'Channel access token', 'secret' => true],
            'channel_secret' => ['label' => 'Channel secret', 'secret' => true],
        ];
    }

    private function http(string $token)
    {
        return Http::timeout(20)->withToken($token);
    }

    public function connect(array $c): array
    {
        $token = trim((string) ($c['token'] ?? ''));
        $secret = trim((string) ($c['channel_secret'] ?? ''));
        if ($token === '' || $secret === '') {
            throw new MessengerException(__('Fill in all the credentials.'));
        }
        $info = $this->ensureOk($this->http($token)->get(self::API . '/info'), 'LINE');

        return [
            'name' => (string) ($info['displayName'] ?? 'LINE'), 'username' => (string) ($info['basicId'] ?? $info['userId'] ?? ''),
            'ext_id' => (string) ($info['userId'] ?? ''), 'ext_token' => $token, 'ext_extra' => ['channel_secret' => $secret],
        ];
    }

    public function register(Instance $instance): void
    {
        $this->requireHttps($instance);
        $this->ensureOk($this->http((string) $instance->ext_token)->put(self::API . '/channel/webhook/endpoint', ['endpoint' => $this->webhookUrl($instance)]), 'LINE');
    }

    private function push(Instance $instance, string $to, array $message): string
    {
        $r = $this->ensureOk($this->http((string) $instance->ext_token)->post(self::API . '/message/push', ['to' => $to, 'messages' => [$message]]), 'LINE');

        return (string) ($r['sentMessages'][0]['id'] ?? uniqid('ln'));
    }

    public function send(Instance $instance, string $remoteId, string $text): string
    {
        return $this->push($instance, $remoteId, ['type' => 'text', 'text' => $this->clip($text)]);
    }

    /** LINE counts the 5000 limit in UTF-16 code units (most emoji count as 2); never cut a character in half. */
    private function clip(string $text): string
    {
        $cut = mb_substr($text, 0, 5000);
        while (strlen(mb_convert_encoding($cut, 'UTF-16LE', 'UTF-8')) > 10000) {
            $cut = mb_substr($cut, 0, -1);
        }

        return $cut;
    }

    public function sendMedia(Instance $instance, string $remoteId, array $media): string
    {
        if ($media['type'] !== 'image') {
            throw new MessengerException(__(':channel only accepts text and images here.', ['channel' => $this->label()]));
        }
        if (!in_array($media['mime'], ['image/jpeg', 'image/png'], true) || (int) $media['size'] > 10 * 1024 * 1024) {
            throw new MessengerException(__(':channel only accepts text and images here.', ['channel' => $this->label()]));
        }
        $id = $this->push($instance, $remoteId, ['type' => 'image', 'originalContentUrl' => $media['url'], 'previewImageUrl' => $media['url']]);
        if ($media['caption']) {
            $this->send($instance, $remoteId, $media['caption']);
        }

        return $id;
    }

    public function webhook(Request $request, Instance $instance): array
    {
        $secret = (string) ($instance->ext_extra['channel_secret'] ?? '');
        $sig = (string) $request->header('X-Line-Signature', '');
        abort_unless($secret !== '' && $sig !== '' && hash_equals(base64_encode(hash_hmac('sha256', $request->getContent(), $secret, true)), $sig), 401);

        $events = [];
        foreach ((array) $request->json('events', []) as $e) {
            $user = (string) ($e['source']['userId'] ?? '');
            if (($e['type'] ?? '') !== 'message' || ($e['source']['type'] ?? 'user') !== 'user' || $user === '') {
                continue; // groups and rooms are not handled
            }
            $m = (array) ($e['message'] ?? []);
            $type = $m['type'] ?? 'text';
            $name = null;
            try {
                $name = $this->http((string) $instance->ext_token)->get(self::API . '/profile/' . rawurlencode($user))->json('displayName');
            } catch (\Throwable $ex) {
            }
            $events[] = [
                'remote_id' => $user, 'name' => $name,
                'text' => $type === 'text' ? (string) ($m['text'] ?? '') : null,
                'type' => $type === 'text' ? 'text' : 'unsupported',
                'message_id' => (string) ($m['id'] ?? uniqid('ln')),
                'timestamp' => isset($e['timestamp']) ? intdiv((int) $e['timestamp'], 1000) : null,
            ];
        }

        return ['response' => response()->json(['ok' => true]), 'events' => $events];
    }
}
