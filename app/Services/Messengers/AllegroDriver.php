<?php

namespace App\Services\Messengers;

use App\Models\Instance;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * Allegro Message Center (Poland). Credentials: client id, client secret and a refresh token of the seller with the
 * allegro:api:messaging scope. Allegro has no webhooks: messages are read by polling (messengers:poll).
 */
class AllegroDriver extends MessengerDriver implements SupportsOAuth
{
    private const OAUTH = 'https://allegro.pl/auth/oauth/token';
    private const API = 'https://api.allegro.pl';
    private const TYPE = 'application/vnd.allegro.public.v1+json';

    public function key(): string { return 'allegro'; }
    public function label(): string { return 'Allegro'; }
    public function prefix(): string { return 'al'; }
    public function icon(): string { return 'bi-shop'; }
    public function inboundMode(): string { return 'poll'; }

    public function fields(): array
    {
        return [
            'client_id' => ['label' => 'Allegro client ID', 'secret' => false],
            'client_secret' => ['label' => 'Allegro client secret', 'secret' => true],
            'token' => ['label' => 'Refresh token', 'secret' => true],
        ];
    }

    private function refresh(string $id, string $secret, string $refresh): array
    {
        $json = (array) Http::timeout(20)->asForm()->withBasicAuth($id, $secret)->post(self::OAUTH, ['grant_type' => 'refresh_token', 'refresh_token' => $refresh])->json();
        if (empty($json['access_token'])) {
            throw new MessengerException('Allegro: ' . ($json['error_description'] ?? $json['error'] ?? 'request failed'));
        }

        return ['access_token' => $json['access_token'], 'refresh_token' => $json['refresh_token'] ?? $refresh, 'expires_at' => time() + (int) ($json['expires_in'] ?? 3600) - 300];
    }

    public function authorizeUrl(array $credentials, string $redirectUri, string $state, string $verifier): string
    {
        return 'https://allegro.pl/auth/oauth/authorize?' . http_build_query([
            'response_type' => 'code', 'client_id' => $credentials['client_id'], 'redirect_uri' => $redirectUri, 'state' => $state,
        ]);
    }

    public function exchangeCode(array $credentials, string $code, string $redirectUri, string $verifier): string
    {
        $json = (array) Http::timeout(20)->asForm()->withBasicAuth($credentials['client_id'], $credentials['client_secret'])
            ->post(self::OAUTH, ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $redirectUri])->json();
        if (empty($json['refresh_token'])) {
            throw new MessengerException('Allegro: ' . ($json['error_description'] ?? $json['error'] ?? 'request failed'));
        }

        return $json['refresh_token'];
    }

    private function http(string $token)
    {
        return Http::timeout(20)->withToken($token)->withHeaders(['Accept' => self::TYPE]);
    }

    private function token(Instance $instance): string
    {
        return TokenStore::get($instance, fn (array $x) => $this->refresh((string) $x['client_id'], (string) $x['client_secret'], (string) $x['refresh_token']));
    }

    public function connect(array $c): array
    {
        $id = trim((string) ($c['client_id'] ?? ''));
        $secret = trim((string) ($c['client_secret'] ?? ''));
        $t = $this->refresh($id, $secret, trim((string) ($c['token'] ?? '')));
        $me = $this->ensureOk($this->http($t['access_token'])->get(self::API . '/me'), 'Allegro');

        return [
            'name' => 'Allegro ' . ($me['login'] ?? ''), 'username' => (string) ($me['login'] ?? $id), 'ext_id' => (string) ($me['id'] ?? $id),
            'ext_token' => $t['access_token'],
            'ext_extra' => ['client_id' => $id, 'client_secret' => $secret, 'refresh_token' => $t['refresh_token'], 'expires_at' => $t['expires_at'], 'since' => time()],
        ];
    }

    public function send(Instance $instance, string $remoteId, string $text): string
    {
        $r = $this->ensureOk($this->http($this->token($instance))->withBody(json_encode(['text' => mb_substr($text, 0, 2000)]), self::TYPE)
            ->post(self::API . '/messaging/threads/' . rawurlencode($remoteId) . '/messages'), 'Allegro');

        return (string) ($r['id'] ?? uniqid('al'));
    }

    public function poll(Instance $instance): array
    {
        $token = $this->token($instance);
        $since = (int) ($instance->ext_extra['since'] ?? 0);
        $newest = $since;
        $events = [];
        $threads = $this->ensureOk($this->http($token)->get(self::API . '/messaging/threads', ['limit' => 20]), 'Allegro')['threads'] ?? [];

        foreach ($threads as $t) {
            if (strtotime((string) ($t['lastMessageDateTime'] ?? '')) <= $since) {
                continue;
            }
            $messages = $this->ensureOk($this->http($token)->get(self::API . '/messaging/threads/' . rawurlencode($t['id']) . '/messages', ['limit' => 20]), 'Allegro')['messages'] ?? [];
            foreach (array_reverse($messages) as $m) {
                $at = (int) strtotime((string) ($m['createdAt'] ?? ''));
                $newest = max($newest, $at);
                if ($at <= $since || empty($m['author']['isInterlocutor'])) {
                    continue;
                }
                $events[] = [
                    'remote_id' => (string) $t['id'], 'name' => $m['author']['login'] ?? $t['interlocutor']['login'] ?? null,
                    'text' => (string) ($m['text'] ?? ''), 'type' => 'text', 'message_id' => (string) $m['id'], 'timestamp' => $at,
                ];
            }
        }
        TokenStore::put($instance, ['since' => $newest]);

        return $events;
    }
}
