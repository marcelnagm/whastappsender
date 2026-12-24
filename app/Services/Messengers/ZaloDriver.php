<?php

namespace App\Services\Messengers;

use App\Models\Instance;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * Zalo Official Account API v3. Credentials: app id, app secret, refresh token and the OA secret key (webhook signature).
 * Access tokens last about 25 hours and every refresh returns a new single-use refresh token, stored again in ext_extra.
 */
class ZaloDriver extends MessengerDriver implements SupportsOAuth
{
    private const OAUTH = 'https://oauth.zaloapp.com/v4/oa/access_token';
    private const API = 'https://openapi.zalo.me';

    public function key(): string { return 'zalo'; }
    public function label(): string { return 'Zalo'; }
    public function prefix(): string { return 'zl'; }
    public function icon(): string { return 'bi-chat-quote'; }
    public function replyWindowHours(): ?int { return 168; }
    public function inboundMode(): string { return 'manual'; }

    public function fields(): array
    {
        return [
            'app_id' => ['label' => 'Zalo app ID', 'secret' => false],
            'app_secret' => ['label' => 'Zalo app secret', 'secret' => true],
            'token' => ['label' => 'OA refresh token', 'secret' => true],
            'oa_secret' => ['label' => 'OA secret key (webhook signature)', 'secret' => true],
        ];
    }

    private function refresh(string $appId, string $appSecret, string $refresh): array
    {
        $json = (array) Http::timeout(20)->asForm()->withHeaders(['secret_key' => $appSecret])
            ->post(self::OAUTH, ['refresh_token' => $refresh, 'app_id' => $appId, 'grant_type' => 'refresh_token'])->json();
        if (empty($json['access_token'])) {
            throw new MessengerException('Zalo: ' . ($json['error_description'] ?? $json['error_name'] ?? 'request failed'));
        }

        return ['access_token' => $json['access_token'], 'refresh_token' => $json['refresh_token'] ?? $refresh, 'expires_at' => time() + (int) ($json['expires_in'] ?? 3600) - 300];
    }

    public function authorizeUrl(array $credentials, string $redirectUri, string $state, string $verifier): string
    {
        return 'https://oauth.zaloapp.com/v4/oa/permission?' . http_build_query([
            'app_id' => $credentials['app_id'], 'redirect_uri' => $redirectUri, 'state' => $state,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
        ]);
    }

    public function exchangeCode(array $credentials, string $code, string $redirectUri, string $verifier): string
    {
        $json = (array) Http::timeout(20)->asForm()->withHeaders(['secret_key' => $credentials['app_secret']])
            ->post(self::OAUTH, ['code' => $code, 'app_id' => $credentials['app_id'], 'grant_type' => 'authorization_code', 'code_verifier' => $verifier])->json();
        if (empty($json['refresh_token'])) {
            throw new MessengerException('Zalo: ' . ($json['error_description'] ?? $json['error_name'] ?? 'request failed'));
        }

        return $json['refresh_token'];
    }

    private function token(Instance $instance): string
    {
        return TokenStore::get($instance, fn (array $x) => $this->refresh((string) $x['app_id'], (string) $x['app_secret'], (string) $x['refresh_token']));
    }

    private function check(\Illuminate\Http\Client\Response $r): array
    {
        $json = (array) $r->json();
        if ($r->failed() || (int) ($json['error'] ?? 0) !== 0) {
            throw new MessengerException('Zalo: ' . ($json['message'] ?? 'request failed'));
        }

        return $json;
    }

    public function connect(array $c): array
    {
        $appId = trim((string) ($c['app_id'] ?? ''));
        $secret = trim((string) ($c['app_secret'] ?? ''));
        $t = $this->refresh($appId, $secret, trim((string) ($c['token'] ?? '')));
        $oa = $this->check(Http::timeout(20)->withHeaders(['access_token' => $t['access_token']])->get(self::API . '/v2.0/oa/getoa'))['data'] ?? [];

        return [
            'name' => (string) ($oa['name'] ?? 'Zalo'), 'username' => (string) ($oa['oa_id'] ?? $oa['oaid'] ?? $appId),
            'ext_id' => (string) ($oa['oa_id'] ?? $oa['oaid'] ?? $appId), 'ext_token' => $t['access_token'],
            'ext_extra' => ['app_id' => $appId, 'app_secret' => $secret, 'refresh_token' => $t['refresh_token'], 'expires_at' => $t['expires_at'], 'oa_secret' => trim((string) ($c['oa_secret'] ?? ''))],
        ];
    }

    public function send(Instance $instance, string $remoteId, string $text): string
    {
        $r = $this->check(Http::timeout(20)->withHeaders(['access_token' => $this->token($instance)])
            ->post(self::API . '/v3.0/oa/message/cs', ['recipient' => ['user_id' => $remoteId], 'message' => ['text' => mb_substr($text, 0, 2000)]]));

        return (string) ($r['data']['message_id'] ?? uniqid('zl'));
    }

    public function webhook(Request $request, Instance $instance): array
    {
        $x = (array) $instance->ext_extra;
        $raw = $request->getContent();
        $d = (array) json_decode($raw, true);
        $sig = preg_replace('/^mac=/', '', (string) $request->header('X-ZEvent-Signature', ''));
        $expected = hash('sha256', ($x['app_id'] ?? '') . $raw . ($d['timestamp'] ?? '') . ($x['oa_secret'] ?? ''));
        abort_unless(!empty($x['oa_secret']) && hash_equals($expected, (string) $sig), 401);

        $events = [];
        $name = (string) ($d['event_name'] ?? '');
        if (str_starts_with($name, 'user_send_') && !empty($d['sender']['id'])) {
            $events[] = [
                'remote_id' => (string) $d['sender']['id'], 'name' => null,
                'text' => $name === 'user_send_text' ? (string) ($d['message']['text'] ?? '') : null,
                'type' => $name === 'user_send_text' ? 'text' : 'unsupported',
                'message_id' => (string) ($d['message']['msg_id'] ?? uniqid('zl')),
                'timestamp' => isset($d['timestamp']) ? intdiv((int) $d['timestamp'], 1000) : null,
            ];
        }

        return ['response' => response()->json(['ok' => true]), 'events' => $events];
    }
}
