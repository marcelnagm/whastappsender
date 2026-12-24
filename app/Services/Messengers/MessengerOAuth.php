<?php

namespace App\Services\Messengers;

use App\Models\Instance;
use App\Models\User;
use App\Services\Channels\ChannelAccounts;
use App\Services\Channels\ChannelException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

/**
 * Authorization-code flow. The state is random, single use, short lived and bound to the CRM user who started it, so
 * a link started by someone else can never attach an account to their CRM.
 */
class MessengerOAuth
{
    public const TTL_MINUTES = 10;

    public function __construct(private ChannelAccounts $accounts)
    {
    }

    public static function channels(): array
    {
        return array_keys(array_filter(Messengers::all(), fn ($d) => $d instanceof SupportsOAuth));
    }

    /** Fields asked before the redirect: everything but the token the provider will give. */
    public static function fields(string $channel): array
    {
        return array_diff_key(Messengers::driver($channel)->fields(), ['token' => true]);
    }

    public static function redirectUri(string $channel): string
    {
        return rtrim((string) config('app.url'), '/') . '/messengers/oauth/' . $channel . '/callback';
    }

    public function start(User $user, string $channel, array $credentials): string
    {
        $driver = $this->driver($channel);
        $state = Str::random(48);
        $verifier = Str::random(64);
        Cache::put('messenger-oauth:' . $state, Crypt::encrypt(['user_id' => $user->id, 'channel' => $channel, 'credentials' => $credentials, 'verifier' => $verifier]), now()->addMinutes(self::TTL_MINUTES));

        return $driver->authorizeUrl($credentials, self::redirectUri($channel), $state, $verifier);
    }

    /** @throws ChannelException */
    public function finish(User $user, string $channel, string $state, string $code): Instance
    {
        $key = 'messenger-oauth:' . $state;
        $stored = $state !== '' ? Cache::get($key) : null;
        $data = $stored ? Crypt::decrypt($stored) : null;
        if (!$data || (int) $data['user_id'] !== (int) $user->id || $data['channel'] !== $channel || $code === '') {
            throw new ChannelException(__('This authorization link is invalid or has expired. Start again.'));
        }
        Cache::forget($key);

        try {
            $token = $this->driver($channel)->exchangeCode($data['credentials'], $code, self::redirectUri($channel), $data['verifier']);
        } catch (MessengerException $e) {
            throw new ChannelException($e->getMessage());
        }

        return $this->accounts->connectMessenger($user, $channel, $data['credentials'] + ['token' => $token]);
    }

    private function driver(string $channel): MessengerDriver&SupportsOAuth
    {
        abort_unless(in_array($channel, self::channels(), true), 404);

        return Messengers::driver($channel);
    }
}
