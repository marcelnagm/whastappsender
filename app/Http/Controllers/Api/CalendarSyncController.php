<?php

namespace App\Http\Controllers\Api;

use App\Models\CalendarConnection;
use App\Services\Calendar\CalendarSync;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;

/** Two-way sync with Google Calendar (Meet) and Outlook (Teams). */
class CalendarSyncController extends ApiController
{
    public static function state(int $ownerId, string $provider): string
    {
        return Crypt::encryptString(json_encode(['u' => $ownerId, 'p' => $provider, 'exp' => now()->addMinutes(15)->timestamp]));
    }

    /** @return bool whether the state was issued for this account and provider and has not expired */
    public static function stateValid(string $state, int $ownerId, string $provider): bool
    {
        try {
            $d = json_decode(Crypt::decryptString($state), true);
        } catch (\Throwable) {
            return false;
        }

        return is_array($d) && ($d['u'] ?? 0) === $ownerId && ($d['p'] ?? '') === $provider && ($d['exp'] ?? 0) >= now()->timestamp;
    }

    public function connections(CalendarSync $s)
    {
        $rows = CalendarConnection::where('user_id', Auth::id())->get()->keyBy('provider');

        return $this->success(['providers' => collect(CalendarSync::PROVIDERS)->map(fn ($p) => [
            'provider' => $p, 'configured' => $s->configured($p), 'connection' => $rows->get($p),
        ])->values()]);
    }

    public function connectUrl(CalendarSync $s, string $provider)
    {
        abort_unless(in_array($provider, CalendarSync::PROVIDERS, true), 404);

        return $this->success(['url' => $s->authUrl($provider, self::state((int) Auth::id(), $provider)), 'redirect_uri' => $s->redirectUri($provider)], 'Open the url in a browser, sign in and allow access.');
    }

    public function update(Request $r, string $provider)
    {
        $d = $r->validate(['sync_out' => 'sometimes|boolean', 'sync_in' => 'sometimes|boolean', 'video_meetings' => 'sometimes|boolean']);
        $c = CalendarConnection::where('user_id', Auth::id())->where('provider', $provider)->firstOrFail();
        $c->update($d);

        return $this->success($c->fresh());
    }

    public function disconnect(CalendarSync $s, string $provider)
    {
        $s->disconnect(CalendarConnection::where('user_id', Auth::id())->where('provider', $provider)->firstOrFail());

        return $this->success(['disconnected' => true]);
    }

    public function sync(CalendarSync $s)
    {
        $out = [];
        foreach (CalendarConnection::where('user_id', Auth::id())->get() as $c) {
            try {
                $out[$c->provider] = $s->sync($c);
            } catch (\Throwable $e) {
                $out[$c->provider] = ['error' => $e->getMessage()];
            }
        }
        abort_if(! $out, 404, __('No calendar connected.'));

        return $this->success($out);
    }
}
