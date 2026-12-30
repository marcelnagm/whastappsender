<?php

namespace App\Services\Messengers;

use App\Models\Instance;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/** VK community messages through the Callback API. Credentials: community access token (messages permission). */
class VkDriver extends MessengerDriver
{
    private const API = 'https://api.vk.com/method/';
    private const V = '5.131';

    public function key(): string { return 'vk'; }
    public function label(): string { return 'VK'; }
    public function prefix(): string { return 'vk'; }
    public function icon(): string { return 'bi-chat-square-text'; }

    public function fields(): array
    {
        return ['token' => ['label' => 'VK community access token', 'secret' => true]];
    }

    private function call(string $token, string $method, array $params = []): mixed
    {
        $json = Http::timeout(20)->asForm()->post(self::API . $method, $params + ['access_token' => $token, 'v' => self::V])->json() ?? [];
        if (isset($json['error'])) {
            throw new MessengerException('VK: ' . ($json['error']['error_msg'] ?? 'request failed'));
        }

        return $json['response'] ?? null;
    }

    public function connect(array $c): array
    {
        $token = trim((string) ($c['token'] ?? ''));
        $r = (array) $this->call($token, 'groups.getById');
        $g = (array) ($r['groups'][0] ?? $r[0] ?? []);
        if (empty($g['id'])) {
            throw new MessengerException(__('VK did not return a community for this token.'));
        }

        return [
            'name' => (string) ($g['name'] ?? 'VK'), 'username' => (string) ($g['screen_name'] ?? $g['id']),
            'ext_id' => (string) $g['id'], 'ext_token' => $token, 'ext_extra' => [],
        ];
    }

    public function register(Instance $instance): void
    {
        $this->requireHttps($instance);
        $t = (string) $instance->ext_token;
        $gid = (int) $instance->ext_id;
        $code = (array) $this->call($t, 'groups.getCallbackConfirmationCode', ['group_id' => $gid]);
        $server = (array) $this->call($t, 'groups.addCallbackServer', [
            'group_id' => $gid, 'url' => $this->webhookUrl($instance), 'title' => 'SAMA', 'secret_key' => (string) $instance->ext_secret,
        ]);
        $sid = (int) ($server['server_id'] ?? 0);
        $this->call($t, 'groups.setCallbackSettings', ['group_id' => $gid, 'server_id' => $sid, 'api_version' => self::V, 'message_new' => 1]);
        $instance->update(['ext_extra' => ['confirmation' => (string) ($code['code'] ?? ''), 'server_id' => $sid]]);
    }

    public function unregister(Instance $instance): void
    {
        try {
            if ($sid = (int) ($instance->ext_extra['server_id'] ?? 0)) {
                $this->call((string) $instance->ext_token, 'groups.deleteCallbackServer', ['group_id' => (int) $instance->ext_id, 'server_id' => $sid]);
            }
        } catch (\Throwable $e) {
        }
    }

    public function send(Instance $instance, string $remoteId, string $text): string
    {
        $id = $this->call((string) $instance->ext_token, 'messages.send', [
            'user_id' => (int) $remoteId, 'random_id' => random_int(1, 2147483647), 'message' => mb_substr($text, 0, 9000),
        ]);

        return (string) (is_array($id) ? ($id[0]['message_id'] ?? uniqid('vk')) : $id);
    }

    /** Upload to VK first (photo, or document for everything else), then send the attachment id. */
    public function sendMedia(Instance $instance, string $remoteId, array $media): string
    {
        $t = (string) $instance->ext_token;
        $peer = (int) $remoteId;
        $bin = ($media['binary'])();
        if ($media['type'] === 'image') {
            $srv = (array) $this->call($t, 'photos.getMessagesUploadServer', ['peer_id' => $peer]);
            $up = (array) Http::timeout(60)->attach('photo', $bin, $media['name'])->post((string) ($srv['upload_url'] ?? ''))->json();
            $saved = (array) $this->call($t, 'photos.saveMessagesPhoto', ['server' => $up['server'] ?? '', 'photo' => $up['photo'] ?? '', 'hash' => $up['hash'] ?? '']);
            $p = (array) ($saved[0] ?? []);
            $att = 'photo' . ($p['owner_id'] ?? '') . '_' . ($p['id'] ?? '') . (!empty($p['access_key']) ? '_' . $p['access_key'] : '');
        } else {
            $srv = (array) $this->call($t, 'docs.getMessagesUploadServer', ['type' => $media['type'] === 'audio' ? 'audio_message' : 'doc', 'peer_id' => $peer]);
            $up = (array) Http::timeout(60)->attach('file', $bin, $media['name'])->post((string) ($srv['upload_url'] ?? ''))->json();
            $saved = (array) $this->call($t, 'docs.save', ['file' => $up['file'] ?? '', 'title' => $media['name']]);
            $d = (array) ($saved['doc'] ?? $saved['audio_message'] ?? $saved);
            $kind = isset($saved['audio_message']) ? 'audio_message' : 'doc';
            $att = $kind . ($d['owner_id'] ?? '') . '_' . ($d['id'] ?? '') . (!empty($d['access_key']) ? '_' . $d['access_key'] : '');
        }
        if (!preg_match('/\d_\d/', $att)) {
            throw new MessengerException('VK: upload failed');
        }
        $id = $this->call($t, 'messages.send', ['user_id' => $peer, 'random_id' => random_int(1, 2147483647), 'message' => mb_substr((string) $media['caption'], 0, 9000), 'attachment' => $att]);

        return (string) (is_array($id) ? ($id[0]['message_id'] ?? uniqid('vk')) : $id);
    }

    public function webhook(Request $request, Instance $instance): array
    {
        $d = $request->json()->all();
        abort_unless((string) ($d['group_id'] ?? '') === (string) $instance->ext_id, 404);

        if (($d['type'] ?? '') === 'confirmation') {
            return ['response' => response((string) ($instance->ext_extra['confirmation'] ?? ''), 200)->header('Content-Type', 'text/plain'), 'events' => []];
        }
        abort_unless(hash_equals((string) $instance->ext_secret, (string) ($d['secret'] ?? '')), 401);

        $events = [];
        if (($d['type'] ?? '') === 'message_new') {
            $m = (array) ($d['object']['message'] ?? $d['object'] ?? []);
            if (!empty($m['from_id']) && (int) $m['from_id'] > 0) {
                $text = (string) ($m['text'] ?? '');
                $att = collect($m['attachments'] ?? [])->first(fn ($a) => in_array($a['type'] ?? '', ['photo', 'doc'], true));
                $media = null;
                if (($att['type'] ?? '') === 'photo') {
                    $best = collect($att['photo']['sizes'] ?? [])->sortByDesc(fn ($s) => ($s['width'] ?? 0) * ($s['height'] ?? 0))->first();
                    $media = !empty($best['url']) ? ['url' => $best['url'], 'mime' => 'image/jpeg'] : null;
                } elseif (($att['type'] ?? '') === 'doc' && !empty($att['doc']['url'])) {
                    $media = ['url' => $att['doc']['url'], 'name' => $att['doc']['title'] ?? null];
                }
                $events[] = [
                    'media' => $media,
                    'remote_id' => (string) $m['from_id'], 'name' => null, 'text' => $text !== '' ? $text : null,
                    'type' => $text !== '' ? 'text' : 'unsupported', 'message_id' => (string) ($m['id'] ?? $m['conversation_message_id'] ?? uniqid('vk')),
                    'timestamp' => isset($m['date']) ? (int) $m['date'] : null,
                ];
            }
        }

        return ['response' => response('ok', 200)->header('Content-Type', 'text/plain'), 'events' => $events];
    }
}
