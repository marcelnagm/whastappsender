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
            'user_id' => (int) $remoteId, 'random_id' => random_int(1, PHP_INT_MAX >> 1), 'message' => $text,
        ]);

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
                $events[] = [
                    'remote_id' => (string) $m['from_id'], 'name' => null, 'text' => $text !== '' ? $text : null,
                    'type' => $text !== '' ? 'text' : 'unsupported', 'message_id' => (string) ($m['id'] ?? $m['conversation_message_id'] ?? uniqid('vk')),
                    'timestamp' => isset($m['date']) ? (int) $m['date'] : null,
                ];
            }
        }

        return ['response' => response('ok', 200)->header('Content-Type', 'text/plain'), 'events' => $events];
    }
}
