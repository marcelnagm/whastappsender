<?php

namespace App\Http\Controllers\Api;

use App\Models\Instance;
use App\Services\Billing\Entitlements;
use App\Services\Channels\ChannelAccounts;
use App\Services\Channels\ChannelException;
use App\Services\Stats\ChannelStats;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** Telegram / Instagram / Facebook / TikTok / e-mail accounts (WhatsApp numbers stay in InstanceController). */
class ChannelController extends ApiController
{
    private const CHANNELS = ['telegram', 'instagram', 'facebook', 'tiktok', 'email', 'viber', 'vk', 'wechat', 'max', 'rcs', 'sms_twilio', 'sms_telnyx', 'line', 'zalo', 'allegro', 'trendyol', 'avito', 'apple'];

    public function index(Request $request)
    {
        $channel = $request->input('channel');

        $rows = $this->scopedToUser(Instance::query())
            ->when(in_array($channel, array_merge(self::CHANNELS, ['whatsapp']), true), fn ($q) => $channel === 'whatsapp'
                ? $q->where(fn ($w) => $w->whereNull('channel')->orWhere('channel', 'whatsapp'))
                : $q->where('channel', $channel))
            ->orderBy('id')->get()
            ->map(fn (Instance $i) => $this->present($i));

        return $this->success($rows);
    }

    public function connectTelegram(Request $request, ChannelAccounts $accounts)
    {
        $data = $request->validate(['token' => ['required', 'string', 'max:200', 'regex:/^\d{5,}:[A-Za-z0-9_-]{30,}$/']]);

        return $this->run(fn () => $this->success($this->present($accounts->connectTelegram(Auth::user(), trim($data['token']))), 'Telegram bot connected.', 201));
    }

    /** Viber / VK / WeChat / MAX / RCS. Body: the driver's fields (token; WeChat app_id + token; RCS base_url + token + sender). */
    public function connectMessenger(Request $request, ChannelAccounts $accounts)
    {
        $channel = (string) ($request->route('channel') ?: $request->input('channel'));
        abort_unless(in_array($channel, \App\Services\Messengers\Messengers::KEYS, true), 422, 'Unknown channel.');
        $driver = \App\Services\Messengers\Messengers::driver($channel);
        $rules = collect($driver->fields())->mapWithKeys(fn ($f, $k) => [$k => 'required|string|max:500'])->all();
        $data = $request->validate($rules);

        return $this->run(fn () => $this->success($this->present($accounts->connectMessenger(Auth::user(), $channel, array_map('trim', $data))), $driver->label() . ' account connected.', 201));
    }

    /** Link the account owner opens in a browser (signed in to the CRM) to connect Allegro or Zalo without pasting a token. */
    public function messengerConnectUrl(Request $request, \App\Services\Messengers\MessengerOAuth $oauth)
    {
        $channel = (string) ($request->route('channel') ?: $request->input('channel'));
        abort_unless(in_array($channel, $oauth::channels(), true), 422, 'Unknown channel.');
        $data = $request->validate(collect($oauth::fields($channel))->map(fn () => 'required|string|max:500')->all());

        return $this->success([
            'url' => $oauth->start(Auth::user(), $channel, array_map('trim', $data)),
            'redirect_uri' => $oauth::redirectUri($channel), 'expires_in_minutes' => $oauth::TTL_MINUTES,
        ], 'Open the link in a browser signed in to the CRM.');
    }

    /** Reads new messages now (channels without webhooks: Allegro, Trendyol). */
    public function sync(Instance $instance, \App\Services\Messengers\MessengerSync $sync)
    {
        $this->authorizeOwner($instance);
        abort_unless($instance->isMessenger(), 422, 'Only messenger accounts can be synchronized.');
        try {
            return $this->success(['new_messages' => $sync->run($instance)], 'Synchronized.');
        } catch (\App\Services\Messengers\MessengerException $e) {
            return $this->error($e->getMessage(), 422);
        }
    }

    public function connectInstagram(Request $request, ChannelAccounts $accounts)
    {
        $data = $request->validate(['token' => 'required|string|min:20|max:1000']);

        return $this->run(fn () => $this->success($this->present($accounts->connectInstagram(Auth::user(), trim($data['token']))), 'Instagram account connected.', 201));
    }

    public function connectFacebook(Request $request, ChannelAccounts $accounts)
    {
        $data = $request->validate(['token' => 'required|string|min:20|max:1000']);

        return $this->run(fn () => $this->success($this->present($accounts->connectFacebook(Auth::user(), trim($data['token']))), 'Facebook Page connected.', 201));
    }

    public function connectEmail(Request $request, ChannelAccounts $accounts)
    {
        $data = $request->validate([
            'email' => 'required|email|max:190', 'from_name' => 'nullable|string|max:120',
            'smtp_host' => 'required|string|max:190', 'smtp_port' => 'required|integer|between:1,65535',
            'smtp_encryption' => 'required|in:ssl,tls,none', 'smtp_username' => 'required|string|max:190', 'smtp_password' => 'required|string|max:500',
            'imap_host' => 'nullable|string|max:190', 'imap_port' => 'nullable|integer|between:1,65535', 'imap_encryption' => 'nullable|in:ssl,tls,none',
            'imap_username' => 'nullable|string|max:190', 'imap_password' => 'nullable|string|max:500',
        ]);

        return $this->run(fn () => $this->success($this->present($accounts->connectEmail(Auth::user(), $data)), 'E-mail account connected.', 201));
    }

    /** TikTok needs a browser: the person opens this URL, authorises, and the callback stores the account. */
    public function tiktokUrl(ChannelAccounts $accounts)
    {
        return $this->run(fn () => $this->success(['url' => $accounts->tiktokAuthUrl(Auth::user())]));
    }

    public function renew(Instance $instance, ChannelAccounts $accounts)
    {
        $this->authorizeChannel($instance);

        return $this->run(function () use ($accounts, $instance) {
            $accounts->renew($instance);

            return $this->success($this->present($instance->fresh()), 'Connection renewed.');
        });
    }

    public function destroy(Instance $instance, ChannelAccounts $accounts)
    {
        $this->authorizeChannel($instance);
        $accounts->remove($instance);

        return $this->success(null, 'Channel account removed.');
    }

    public function stats(Request $request, ChannelStats $stats)
    {
        return $this->success($stats->summary(Auth::user(), (int) $request->input('days', 30)));
    }

    private function authorizeChannel(Instance $instance): void
    {
        abort_unless(!$instance->isWhatsapp(), 422, 'Use the instances endpoints for WhatsApp numbers.');
        $this->authorizeOwner($instance);
    }

    private function run(\Closure $fn)
    {
        try {
            return $fn();
        } catch (ChannelException $e) {
            return $this->error($e->getMessage(), 422);
        }
    }

    private function present(Instance $i): array
    {
        return [
            'id' => $i->id, 'name' => $i->name, 'channel' => $i->channelKey(),
            'status' => $i->status, 'account' => $i->isEmail() ? $i->email_address : $i->instance_name,
        ] + ($i->isMessenger() ? ['webhook_url' => \App\Services\Messengers\Messengers::driver($i->channel)->webhookUrl($i, \App\Services\Messengers\Messengers::driver($i->channel)->secretInUrl()), 'inbound' => \App\Services\Messengers\Messengers::driver($i->channel)->inboundMode(), 'verify_token' => $i->channel === 'wechat' ? $i->ext_secret : null] : []);
    }
}
