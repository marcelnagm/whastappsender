<?php

namespace App\Services\Messengers;

use App\Models\Instance;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/** MAX messenger bot platform (platform-api2.max.ru). Token goes in the Authorization header; webhook calls carry X-Max-Bot-Api-Secret. */
class MaxDriver extends MessengerDriver
{
    private const API = 'https://platform-api2.max.ru';

    public function key(): string { return 'max'; }
    public function label(): string { return 'MAX'; }
    public function prefix(): string { return 'mx'; }
    public function icon(): string { return 'bi-chat-heart'; }

    public function fields(): array
    {
        return ['token' => ['label' => 'MAX bot token', 'secret' => true]];
    }

    private function http(string $token)
    {
        return Http::timeout(20)->withHeaders(['Authorization' => $token]);
    }

    public function connect(array $c): array
    {
        $token = trim((string) ($c['token'] ?? ''));
        $me = $this->ensureOk($this->http($token)->get(self::API . '/me'), 'MAX');
        $id = (string) ($me['user_id'] ?? '');
        if ($id === '') {
            throw new MessengerException(__('MAX rejected this token.'));
        }

        return [
            'name' => (string) ($me['name'] ?? $me['first_name'] ?? 'MAX'), 'username' => (string) ($me['username'] ?? $id),
            'ext_id' => $id, 'ext_token' => $token, 'ext_extra' => [],
        ];
    }

    public function register(Instance $instance): void
    {
        $this->requireHttps($instance);
        $this->ensureOk($this->http((string) $instance->ext_token)->post(self::API . '/subscriptions', [
            'url' => $this->webhookUrl($instance), 'update_types' => ['message_created'], 'secret' => (string) $instance->ext_secret,
        ]), 'MAX');
    }

    public function unregister(Instance $instance): void
    {
        try {
            $this->http((string) $instance->ext_token)->delete(self::API . '/subscriptions?url=' . urlencode($this->webhookUrl($instance)));
        } catch (\Throwable $e) {
        }
    }

    public function send(Instance $instance, string $remoteId, string $text): string
    {
        $r = $this->ensureOk($this->http((string) $instance->ext_token)->post(self::API . '/messages?user_id=' . urlencode($remoteId), ['text' => mb_substr($text, 0, 4000)]), 'MAX');

        return (string) ($r['message']['body']['mid'] ?? uniqid('mx'));
    }

    /** Upload first (POST /uploads?type=...), then attach the token to the message. */
    public function sendMedia(Instance $instance, string $remoteId, array $media): string
    {
        $type = ['image' => 'image', 'video' => 'video', 'audio' => 'audio'][$media['type']] ?? 'file';
        $http = $this->http((string) $instance->ext_token);
        $slot = $this->ensureOk($http->post(self::API . '/uploads?type=' . $type), 'MAX');
        if (empty($slot['url'])) {
            throw new MessengerException('MAX: no upload URL');
        }
        $up = $this->ensureOk(Http::timeout(60)->attach('data', ($media['binary'])(), $media['name'])->post($slot['url']), 'MAX upload');
        $token = $slot['token'] ?? $up['token'] ?? collect($up['photos'] ?? [])->pluck('token')->first();
        if (!$token) {
            throw new MessengerException('MAX: upload returned no token');
        }
        $body = ['text' => mb_substr((string) $media['caption'], 0, 4000), 'attachments' => [['type' => $type, 'payload' => ['token' => $token]]]];
        // MAX processes uploads asynchronously and answers "attachment.not.ready" until it is done
        foreach ([2, 5, 15, 30, null] as $wait) {
            $res = $this->http((string) $instance->ext_token)->post(self::API . '/messages?user_id=' . urlencode($remoteId), $body);
            if ($wait === null || $res->json('code') !== 'attachment.not.ready') {
                break;
            }
            Sleep::for($wait)->seconds();
        }
        $r = $this->ensureOk($res, 'MAX');

        return (string) ($r['message']['body']['mid'] ?? uniqid('mx'));
    }

    public function webhook(Request $request, Instance $instance): array
    {
        abort_unless(hash_equals((string) $instance->ext_secret, (string) $request->header('X-Max-Bot-Api-Secret', '')), 401);

        $d = $request->json()->all();
        $events = [];
        if (($d['update_type'] ?? '') === 'message_created') {
            $m = (array) ($d['message'] ?? []);
            $sender = (array) ($m['sender'] ?? []);
            if (!empty($sender['user_id']) && empty($sender['is_bot'])) {
                $text = (string) ($m['body']['text'] ?? '');
                $att = collect($m['body']['attachments'] ?? [])->first(fn ($a) => in_array($a['type'] ?? '', ['image', 'file', 'video', 'audio'], true) && !empty($a['payload']['url']));
                $events[] = [
                    'media' => $att ? ['url' => $att['payload']['url'], 'name' => $att['payload']['filename'] ?? $att['filename'] ?? null] : null,
                    'remote_id' => (string) $sender['user_id'], 'name' => $sender['name'] ?? $sender['first_name'] ?? null,
                    'text' => $text !== '' ? $text : null, 'type' => $text !== '' ? 'text' : 'unsupported',
                    'message_id' => (string) ($m['body']['mid'] ?? uniqid('mx')),
                    'timestamp' => isset($m['timestamp']) ? intdiv((int) $m['timestamp'], 1000) : (isset($d['timestamp']) ? intdiv((int) $d['timestamp'], 1000) : null),
                ];
            }
        }

        return ['response' => response()->json(['ok' => true]), 'events' => $events];
    }
}
