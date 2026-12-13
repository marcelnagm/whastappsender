<?php

namespace App\Services\Channels;

use App\Models\Instance;
use App\Models\User;
use App\Services\Billing\Entitlements;
use App\Services\Email\EmailClient;
use App\Services\Email\EmailException;
use App\Services\Email\EmailPoller;
use App\Services\Email\Mailbox;
use App\Services\Facebook\FacebookClient;
use App\Services\Facebook\FacebookException;
use App\Services\Instagram\InstagramClient;
use App\Services\Instagram\InstagramException;
use App\Services\Telegram\TelegramClient;
use App\Services\Telegram\TelegramException;
use App\Services\TikTok\TikTokClient;
use App\Services\TikTok\TikTokException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

/**
 * Connect, renew and remove Telegram bots, Instagram accounts, Facebook Pages and TikTok accounts.
 * Used by the settings pages and by the REST API / agent tools, so both behave the same.
 */
class ChannelAccounts
{
    // ---- Telegram ----------------------------------------------------------------------------------------------

    /** @throws ChannelException */
    public function connectTelegram(User $user, string $token): Instance
    {
        try {
            $me = (new TelegramClient($token))->getMe();
        } catch (TelegramException $e) {
            throw new ChannelException(__('Telegram rejected this token: :error', ['error' => $e->getMessage()]));
        }

        $username = (string) ($me['username'] ?? '');
        if ($username === '' || Instance::where('channel', 'telegram')->where('telegram_username', $username)->exists()) {
            throw new ChannelException(__('This bot is already connected.'));
        }

        app(Entitlements::class)->authorizeUsage($user, 'instances');

        $instance = $user->instances()->create([
            'name' => (string) ($me['first_name'] ?? $username),
            'instance_name' => 'tg-' . $user->id . '-' . Str::lower(Str::random(8)),
            'status' => 'connected',
            'channel' => 'telegram',
            'telegram_token' => $token,
            'telegram_username' => $username,
            'telegram_secret' => bin2hex(random_bytes(24)),
        ]);

        try {
            $this->registerTelegramWebhook($instance);
        } catch (ChannelException $e) {
            $instance->delete();

            throw $e;
        }

        return $instance;
    }

    /** @throws ChannelException */
    public function registerTelegramWebhook(Instance $instance): void
    {
        $url = rtrim((string) config('app.url'), '/') . route('webhooks.telegram', ['instance' => $instance->id], false);

        try {
            if (!str_starts_with($url, 'https://')) {
                throw new TelegramException(__('Telegram only delivers messages to https addresses. Set APP_URL to your public https domain.'));
            }
            TelegramClient::for($instance)->setWebhook($url, (string) $instance->telegram_secret);
        } catch (TelegramException $e) {
            throw new ChannelException(__('Could not register the webhook: :error', ['error' => $e->getMessage()]));
        }
    }

    // ---- Instagram ----------------------------------------------------------------------------------------------

    /** @throws ChannelException */
    public function connectInstagram(User $user, string $token): Instance
    {
        if (!config('instagram.app_secret') || !config('instagram.verify_token')) {
            throw new ChannelException(__('Instagram is not configured on this server (INSTAGRAM_APP_SECRET and INSTAGRAM_VERIFY_TOKEN).'));
        }

        $client = new InstagramClient($token);
        try {
            $me = $client->me();
        } catch (InstagramException $e) {
            throw new ChannelException(__('Instagram rejected this token: :error', ['error' => $e->getMessage()]));
        }

        $igId = (string) ($me['user_id'] ?? $me['id'] ?? '');
        if ($igId === '' || Instance::where('channel', 'instagram')->where('instagram_id', $igId)->exists()) {
            throw new ChannelException(__('This Instagram account is already connected.'));
        }

        app(Entitlements::class)->authorizeUsage($user, 'instances');

        $username = (string) ($me['username'] ?? $igId);
        $instance = $user->instances()->create([
            'name' => (string) ($me['name'] ?? $username) ?: $username,
            'instance_name' => 'ig-' . $user->id . '-' . Str::lower(Str::random(8)),
            'status' => 'connected',
            'channel' => 'instagram',
            'instagram_token' => $token,
            'instagram_id' => $igId,
            'instagram_username' => $username,
        ]);

        try {
            $client->subscribe();
        } catch (InstagramException $e) {
            $instance->delete();

            throw new ChannelException(__('Could not subscribe the account to messages: :error', ['error' => $e->getMessage()]));
        }

        return $instance;
    }

    // ---- Facebook (Messenger for Pages) ------------------------------------------------------------------------------

    /** @throws ChannelException */
    public function connectFacebook(User $user, string $token): Instance
    {
        if (!config('facebook.app_secret') || !config('facebook.verify_token')) {
            throw new ChannelException(__('Facebook is not configured on this server (FACEBOOK_APP_SECRET and FACEBOOK_VERIFY_TOKEN).'));
        }

        $client = new FacebookClient($token);
        try {
            $page = $client->me();
        } catch (FacebookException $e) {
            throw new ChannelException(__('Facebook rejected this token: :error', ['error' => $e->getMessage()]));
        }

        $pageId = (string) ($page['id'] ?? '');
        if ($pageId === '' || Instance::where('channel', 'facebook')->where('facebook_page_id', $pageId)->exists()) {
            throw new ChannelException(__('This Facebook Page is already connected.'));
        }

        app(Entitlements::class)->authorizeUsage($user, 'instances');

        $name = (string) ($page['name'] ?? $pageId);
        $instance = $user->instances()->create([
            'name' => $name,
            'instance_name' => 'fb-' . $user->id . '-' . Str::lower(Str::random(8)),
            'status' => 'connected',
            'channel' => 'facebook',
            'facebook_token' => $token,
            'facebook_page_id' => $pageId,
            'facebook_page_name' => mb_substr($name, 0, 120),
        ]);

        try {
            $client->subscribe();
        } catch (FacebookException $e) {
            $instance->delete();

            throw new ChannelException(__('Could not subscribe the account to messages: :error', ['error' => $e->getMessage()]));
        }

        return $instance;
    }

    // ---- TikTok (OAuth) --------------------------------------------------------------------------------------------

    /** @throws ChannelException */
    public function tiktokAuthUrl(User $user): string
    {
        if (!config('tiktok.app_id') || !config('tiktok.app_secret')) {
            throw new ChannelException(__('TikTok is not configured on this server (TIKTOK_APP_ID and TIKTOK_APP_SECRET).'));
        }

        $state = Crypt::encryptString(json_encode(['u' => $user->id, 'exp' => now()->addMinutes(15)->timestamp, 'n' => Str::random(12)]));

        return TikTokClient::authUrl($state);
    }

    /** User id the OAuth state was issued for, or null when forged / expired. */
    public function tiktokStateUser(?string $state): ?int
    {
        try {
            $s = json_decode(Crypt::decryptString((string) $state), true);
        } catch (\Throwable $e) {
            return null;
        }

        return is_array($s) && (int) ($s['exp'] ?? 0) >= time() ? (int) ($s['u'] ?? 0) : null;
    }

    /**
     * @return array{0:Instance,1:string} the instance and "created" | "renewed"
     * @throws ChannelException
     */
    public function connectTikTok(User $user, string $code): array
    {
        try {
            $tokens = TikTokClient::exchange($code);
        } catch (TikTokException $e) {
            throw new ChannelException(__('TikTok rejected the authorization: :error', ['error' => $e->getMessage()]));
        }

        $openId = (string) ($tokens['open_id'] ?? $tokens['business_id'] ?? '');
        if ($openId === '' || empty($tokens['access_token'])) {
            throw new ChannelException(__('TikTok rejected the authorization: :error', ['error' => 'no account returned']));
        }

        $existing = Instance::where('channel', 'tiktok')->where('tiktok_open_id', $openId)->first();
        if ($existing && (int) $existing->user_id !== (int) $user->id) {
            throw new ChannelException(__('This TikTok account is already connected.'));
        }
        if ($existing) { // authorising again renews the tokens
            TikTokClient::storeTokens($existing, $tokens);
            $existing->update(['status' => 'connected']);

            return [$existing, 'renewed'];
        }

        app(Entitlements::class)->authorizeUsage($user, 'instances');

        $name = (string) ($tokens['display_name'] ?? $tokens['username'] ?? 'TikTok ' . substr($openId, -6));
        $instance = $user->instances()->create([
            'name' => $name,
            'instance_name' => 'tt-' . $user->id . '-' . Str::lower(Str::random(8)),
            'status' => 'connected',
            'channel' => 'tiktok',
            'tiktok_open_id' => $openId,
            'tiktok_username' => $name,
        ]);
        TikTokClient::storeTokens($instance, $tokens);

        return [$instance, 'created'];
    }

    // ---- E-mail (the user's own mailbox) -------------------------------------------------------------------------------

    /**
     * @param array{email:string,from_name?:?string,smtp_host:string,smtp_port:int,smtp_encryption:string,smtp_username:string,smtp_password:string,
     *              imap_host?:?string,imap_port?:?int,imap_encryption?:?string,imap_username?:?string,imap_password?:?string} $d
     * @throws ChannelException
     */
    public function connectEmail(User $user, array $d): Instance
    {
        $address = strtolower(trim($d['email']));
        if (Instance::where('channel', 'email')->where('email_address', $address)->exists()) {
            throw new ChannelException(__('This e-mail address is already connected.'));
        }

        $attrs = [
            'email_address' => $address,
            'email_from_name' => isset($d['from_name']) ? mb_substr(trim((string) $d['from_name']), 0, 120) : null,
            'smtp_host' => strtolower(trim($d['smtp_host'])), 'smtp_port' => (int) $d['smtp_port'], 'smtp_encryption' => $d['smtp_encryption'],
            'smtp_username' => $d['smtp_username'], 'smtp_password' => $d['smtp_password'],
            'imap_host' => !empty($d['imap_host']) ? strtolower(trim($d['imap_host'])) : null,
            'imap_port' => !empty($d['imap_host']) ? (int) ($d['imap_port'] ?: 993) : null,
            'imap_encryption' => !empty($d['imap_host']) ? ($d['imap_encryption'] ?: 'ssl') : null,
            'imap_username' => !empty($d['imap_username']) ? $d['imap_username'] : null,
            'imap_password' => !empty($d['imap_password']) ? $d['imap_password'] : null,
        ];
        $probe = new Instance($attrs);
        $box = $this->checkEmail($probe);

        app(Entitlements::class)->authorizeUsage($user, 'instances');

        return $user->instances()->create($attrs + [
            'name' => $address,
            'instance_name' => 'em-' . $user->id . '-' . Str::lower(Str::random(8)),
            'status' => 'connected',
            'channel' => 'email',
            // only mail that arrives from now on is imported
            'email_uidvalidity' => $box['uidvalidity'] ?? null,
            'email_last_uid' => $box ? max(0, (int) ($box['uidnext'] ?? 1) - 1) : 0,
            'email_checked_at' => $box ? now() : null,
        ]);
    }

    /** Opens SMTP (and IMAP when set) with the given credentials. @return array|null IMAP mailbox info @throws ChannelException */
    public function checkEmail(Instance $i): ?array
    {
        try {
            EmailClient::for($i)->check();
            if (!$i->imap_host) {
                return null;
            }
            $client = Mailbox::open($i);
            $box = $client->status();
            $client->close();

            return $box;
        } catch (EmailException $e) {
            throw new ChannelException($e->getMessage());
        }
    }

    // ---- Viber / VK / WeChat / MAX / RCS ----------------------------------------------------------------------------

    /** @throws ChannelException */
    public function connectMessenger(User $user, string $channel, array $credentials): Instance
    {
        $driver = \App\Services\Messengers\Messengers::driver($channel);
        try {
            $info = $driver->connect($credentials);
        } catch (\App\Services\Messengers\MessengerException $e) {
            throw new ChannelException($e->getMessage());
        }

        if (Instance::where('channel', $channel)->where('ext_id', $info['ext_id'])->where('ext_username', $info['username'])->exists()) {
            throw new ChannelException(__('This account is already connected.'));
        }

        app(Entitlements::class)->authorizeUsage($user, 'instances');

        $instance = $user->instances()->create([
            'name' => mb_substr($info['name'], 0, 120), 'instance_name' => $channel . '-' . $user->id . '-' . Str::lower(Str::random(8)),
            'status' => 'connected', 'channel' => $channel, 'ext_token' => $info['ext_token'], 'ext_id' => $info['ext_id'],
            'ext_username' => mb_substr($info['username'], 0, 120), 'ext_secret' => bin2hex(random_bytes(20)), 'ext_extra' => $info['ext_extra'],
        ]);

        try {
            $driver->register($instance);
        } catch (\App\Services\Messengers\MessengerException $e) {
            $instance->delete();

            throw new ChannelException($e->getMessage());
        }

        return $instance;
    }

    // ---- common ------------------------------------------------------------------------------------------------------

    /** Renews tokens / webhook of a Telegram, Instagram, Facebook or TikTok account. @throws ChannelException */
    public function renew(Instance $instance): void
    {
        try {
            if ($instance->isMessenger()) {
                try {
                    \App\Services\Messengers\Messengers::driver($instance->channel)->register($instance);
                } catch (\App\Services\Messengers\MessengerException $e) {
                    throw new ChannelException($e->getMessage());
                }
            } elseif ($instance->isTelegram()) {
                $this->registerTelegramWebhook($instance);
            } elseif ($instance->isInstagram()) {
                $client = InstagramClient::for($instance);
                if ($new = $client->refresh()) {
                    $instance->update(['instagram_token' => $new]);
                    $client = new InstagramClient($new);
                }
                $client->subscribe();
            } elseif ($instance->isFacebook()) {
                // Page tokens do not expire: check it still works and subscribe the Page again
                FacebookClient::for($instance)->me();
                FacebookClient::for($instance)->subscribe();
            } elseif ($instance->isTiktok()) {
                TikTokClient::for($instance)->refreshIfNeeded(true);
            } elseif ($instance->isEmail()) {
                try {
                    $this->checkEmail($instance);
                } catch (ChannelException $e) {
                    $instance->update(['status' => 'disconnected', 'email_error' => mb_substr($e->getMessage(), 0, 250)]);

                    throw $e;
                }
                $instance->update(['status' => 'connected', 'email_error' => null]);
            } else {
                throw new ChannelException(__('Only Telegram, Instagram, Facebook, TikTok and e-mail accounts can be renewed here.'));
            }
        } catch (InstagramException | FacebookException | TikTokException $e) {
            throw new ChannelException(__('Could not renew the connection: :error', ['error' => $e->getMessage()]));
        }
    }

    /** Removes a Telegram, Instagram, Facebook or TikTok account (best-effort cleanup at the provider). */
    public function remove(Instance $instance): void
    {
        try {
            if ($instance->isMessenger()) {
                \App\Services\Messengers\Messengers::driver($instance->channel)->unregister($instance);
            } elseif ($instance->isTelegram()) {
                TelegramClient::for($instance)->deleteWebhook();
            } elseif ($instance->isInstagram()) {
                InstagramClient::for($instance)->unsubscribe();
            } elseif ($instance->isFacebook()) {
                FacebookClient::for($instance)->unsubscribe();
            }
        } catch (\Throwable $e) {
            // the token may already be revoked: remove it anyway
        }

        $instance->delete();
    }
}
