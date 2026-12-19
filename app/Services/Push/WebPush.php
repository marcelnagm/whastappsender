<?php

namespace App\Services\Push;

use App\Models\PushSubscription;
use App\Models\User;
use Illuminate\Support\Facades\Http;

/**
 * Web Push without a payload ("tickle"): the push service only wakes the service worker, which then asks the
 * server for the newest notification of the signed-in person. No payload encryption is needed, so private text
 * never goes through Google / Mozilla / Apple. Authentication is VAPID (ES256 JWT).
 */
class WebPush
{
    public function configured(): bool
    {
        return (bool) $this->pem();
    }

    private function pem(): ?string
    {
        $b = config('webpush.vapid_private');
        $pem = $b ? base64_decode((string) $b, true) : false;

        return ($pem && str_contains($pem, 'PRIVATE KEY')) ? $pem : null;
    }

    private static function b64(string $s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }

    /** @return array{0:string,1:string} [base64 PEM for .env, public key base64url] */
    public static function generateKeys(): array
    {
        $k = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        openssl_pkey_export($k, $pem);

        return [base64_encode($pem), self::publicFrom($k)];
    }

    private static function publicFrom($key): string
    {
        $d = openssl_pkey_get_details($key)['ec'];

        return self::b64("\x04" . str_pad($d['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['y'], 32, "\0", STR_PAD_LEFT));
    }

    /** The key the browser needs (applicationServerKey). */
    public function publicKey(): ?string
    {
        $pem = $this->pem();

        return $pem ? self::publicFrom(openssl_pkey_get_private($pem)) : null;
    }

    private function jwt(string $audience): string
    {
        $h = self::b64(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
        $c = self::b64(json_encode(['aud' => $audience, 'exp' => time() + 12 * 3600, 'sub' => config('webpush.subject')]));
        openssl_sign("$h.$c", $der, openssl_pkey_get_private($this->pem()), OPENSSL_ALGO_SHA256);

        return "$h.$c." . self::b64(self::derToRaw($der));
    }

    /** ES256 wants r||s (32 bytes each); OpenSSL returns an ASN.1 DER sequence. */
    private static function derToRaw(string $der): string
    {
        $off = 3 + (ord($der[1]) & 0x80 ? ord($der[1]) & 0x7f : 0);
        $rLen = ord($der[$off]);
        $r = substr($der, $off + 1, $rLen);
        $off += 1 + $rLen + 1;
        $sLen = ord($der[$off]);
        $s = substr($der, $off + 1, $sLen);

        return str_pad(ltrim($r, "\0"), 32, "\0", STR_PAD_LEFT) . str_pad(ltrim($s, "\0"), 32, "\0", STR_PAD_LEFT);
    }

    public function subscribe(int $userId, string $endpoint, ?string $p256dh = null, ?string $auth = null, ?string $ua = null): PushSubscription
    {
        abort_unless(str_starts_with($endpoint, 'https://') && strlen($endpoint) <= 1000, 422, __('Invalid push endpoint.'));

        return PushSubscription::updateOrCreate(['endpoint_hash' => hash('sha256', $endpoint)], [
            'user_id' => $userId, 'endpoint' => $endpoint, 'p256dh' => $p256dh, 'auth' => $auth, 'user_agent' => $ua ? mb_substr($ua, 0, 200) : null,
        ]);
    }

    public function unsubscribe(int $userId, string $endpoint): int
    {
        return PushSubscription::where('user_id', $userId)->where('endpoint_hash', hash('sha256', $endpoint))->delete();
    }

    /** Wakes every device of the person. Returns how many accepted it; dead subscriptions (404/410) are removed. Never throws. */
    public function wake(int $userId): int
    {
        if (!$this->configured()) {
            return 0;
        }
        $ok = 0;
        foreach (PushSubscription::where('user_id', $userId)->limit(20)->get() as $sub) {
            try {
                $p = parse_url($sub->endpoint);
                $aud = ($p['scheme'] ?? 'https') . '://' . ($p['host'] ?? '');
                $res = Http::timeout(8)->withoutRedirecting()->withHeaders([
                    'Authorization' => 'vapid t=' . $this->jwt($aud) . ', k=' . $this->publicKey(), 'TTL' => '3600', 'Urgency' => 'normal', 'Content-Length' => '0',
                ])->send('POST', $sub->endpoint);
                if (in_array($res->status(), [404, 410], true)) {
                    $sub->delete();
                } elseif ($res->successful()) {
                    $sub->update(['last_pushed_at' => now()]);
                    $ok++;
                }
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $ok;
    }

    public function notifyUser(User $u): void
    {
        $this->wake((int) $u->id);
    }
}
