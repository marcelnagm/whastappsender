<?php

namespace App\Services\Messengers;

use App\Models\Instance;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * Avito Messenger API (Russia). Credentials: client id and client secret of the Avito for Business account.
 * Avito webhooks carry no signature, so the URL has a secret.
 */
class AvitoDriver extends MessengerDriver
{
    private const API = 'https://api.avito.ru';

    public function key(): string { return 'avito'; }
    public function label(): string { return 'Avito'; }
    public function prefix(): string { return 'av'; }
    public function icon(): string { return 'bi-tags'; }
    public function secretInUrl(): bool { return true; }

    public function fields(): array
    {
        return [
            'client_id' => ['label' => 'Avito client ID', 'secret' => false],
            'token' => ['label' => 'Avito client secret', 'secret' => true],
        ];
    }

    private function fetchToken(string $id, string $secret): array
    {
        $json = (array) Http::timeout(20)->asForm()->post(self::API . '/token', ['grant_type' => 'client_credentials', 'client_id' => $id, 'client_secret' => $secret])->json();
        if (empty($json['access_token'])) {
            throw new MessengerException('Avito: ' . ($json['error_description'] ?? $json['error'] ?? 'request failed'));
        }

        return ['access_token' => $json['access_token'], 'expires_at' => time() + (int) ($json['expires_in'] ?? 3600) - 300];
    }

    private function http(Instance $i)
    {
        $token = TokenStore::get($i, fn (array $x) => $this->fetchToken((string) $x['client_id'], (string) $x['client_secret']));

        return Http::timeout(20)->withToken($token);
    }

    public function connect(array $c): array
    {
        $id = trim((string) ($c['client_id'] ?? ''));
        $secret = trim((string) ($c['token'] ?? ''));
        $t = $this->fetchToken($id, $secret);
        $me = $this->ensureOk(Http::timeout(20)->withToken($t['access_token'])->get(self::API . '/core/v1/accounts/self'), 'Avito');

        return [
            'name' => (string) ($me['name'] ?? 'Avito'), 'username' => (string) ($me['id'] ?? $id), 'ext_id' => (string) ($me['id'] ?? ''),
            'ext_token' => $t['access_token'], 'ext_extra' => ['client_id' => $id, 'client_secret' => $secret, 'expires_at' => $t['expires_at']],
        ];
    }

    public function register(Instance $instance): void
    {
        $this->requireHttps($instance);
        $this->ensureOk($this->http($instance)->post(self::API . '/messenger/v3/webhook', ['url' => $this->webhookUrl($instance, true)]), 'Avito');
    }

    public function unregister(Instance $instance): void
    {
        try {
            $this->http($instance)->post(self::API . '/messenger/v1/webhook/unsubscribe', ['url' => $this->webhookUrl($instance, true)]);
        } catch (\Throwable $e) {
        }
    }

    public function send(Instance $instance, string $remoteId, string $text): string
    {
        $r = $this->ensureOk($this->http($instance)->post(self::API . '/messenger/v1/accounts/' . $instance->ext_id . '/chats/' . rawurlencode($remoteId) . '/messages', [
            'type' => 'text', 'message' => ['text' => mb_substr($text, 0, 1000)],
        ]), 'Avito');

        return (string) ($r['id'] ?? uniqid('av'));
    }

    public function webhook(Request $request, Instance $instance): array
    {
        abort_unless(hash_equals((string) $instance->ext_secret, (string) $request->query('s', '')), 401);

        $v = (array) $request->json('payload.value', []);
        $events = [];
        if ($request->json('payload.type') === 'message' && !empty($v['chat_id']) && (string) ($v['author_id'] ?? '') !== (string) $instance->ext_id) {
            $text = ($v['type'] ?? '') === 'text' ? (string) ($v['content']['text'] ?? '') : null;
            $events[] = [
                'remote_id' => (string) $v['chat_id'], 'name' => null, 'text' => $text, 'type' => $text !== null ? 'text' : 'unsupported',
                'message_id' => (string) ($v['id'] ?? uniqid('av')), 'timestamp' => isset($v['created']) ? (int) $v['created'] : null,
            ];
        }

        return ['response' => response()->json(['ok' => true]), 'events' => $events];
    }
}
