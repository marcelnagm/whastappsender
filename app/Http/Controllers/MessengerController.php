<?php

namespace App\Http\Controllers;

use App\Models\Instance;
use App\Services\Channels\ChannelAccounts;
use App\Services\Channels\ChannelException;
use App\Services\Messengers\Messengers;
use Illuminate\Http\Request;

/** Settings page: connect Viber, VK, WeChat, MAX and RCS accounts (instances with channel = that key). */
class MessengerController extends Controller
{
    public function index(Request $request)
    {
        return view('messengers.index', [
            'drivers' => Messengers::all(),
            'accounts' => $request->user()->instances()->whereIn('channel', Messengers::KEYS)->latest()->get(),
            'httpsReady' => str_starts_with((string) config('app.url'), 'https://'),
        ]);
    }

    public function store(Request $request, ChannelAccounts $accounts, string $channel)
    {
        $driver = Messengers::driver($channel);
        $data = $request->validate(collect($driver->fields())->mapWithKeys(fn ($f, $k) => [$k => 'required|string|max:500'])->all());

        try {
            $accounts->connectMessenger($request->user(), $channel, array_map('trim', $data));
        } catch (ChannelException $e) {
            return back()->withErrors([array_key_first($driver->fields()) => $e->getMessage()])->withInput($request->except('token'));
        }

        return redirect()->route('messengers.index')->with('success', __(':channel account connected.', ['channel' => $driver->label()]));
    }

    public function reconnect(Request $request, Instance $instance, ChannelAccounts $accounts)
    {
        $this->own($request, $instance);
        try {
            $accounts->renew($instance);
        } catch (ChannelException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', __('Webhook registered again.'));
    }

    public function oauthStart(Request $request, \App\Services\Messengers\MessengerOAuth $oauth, string $channel)
    {
        $data = $request->validate(collect($oauth::fields($channel))->map(fn () => 'required|string|max:500')->all());

        return redirect()->away($oauth->start($request->user(), $channel, array_map('trim', $data)));
    }

    public function oauthCallback(Request $request, \App\Services\Messengers\MessengerOAuth $oauth, string $channel)
    {
        try {
            $oauth->finish($request->user(), $channel, (string) $request->query('state', ''), (string) $request->query('code', ''));
        } catch (ChannelException $e) {
            return redirect()->route('messengers.index')->with('error', $e->getMessage());
        }

        return redirect()->route('messengers.index')->with('success', __(':channel account connected.', ['channel' => Messengers::driver($channel)->label()]));
    }

    public function sync(Request $request, Instance $instance, \App\Services\Messengers\MessengerSync $sync)
    {
        $this->own($request, $instance);
        try {
            $new = $sync->run($instance);
        } catch (\App\Services\Messengers\MessengerException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', __(':n new messages.', ['n' => $new]));
    }

    public function destroy(Request $request, Instance $instance, ChannelAccounts $accounts)
    {
        $this->own($request, $instance);
        $accounts->remove($instance);

        return redirect()->route('messengers.index')->with('success', __('Account removed.'));
    }

    private function own(Request $request, Instance $instance): void
    {
        abort_unless($instance->isMessenger() && (int) $instance->user_id === (int) $request->user()->id, 404);
    }
}
