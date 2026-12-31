<?php

namespace App\Services\Calendar;

use App\Models\Booking;
use App\Models\CalendarBusy;
use App\Models\CalendarConnection;
use App\Models\CalendarLink;
use App\Models\Deal;
use App\Models\Task;
use Carbon\Carbon;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * Two-way sync with Google Calendar (Meet links) and Microsoft Outlook (Teams meeting links) through OAuth.
 * Out: open tasks with a due date, confirmed bookings and expected closes become calendar events (created, updated and
 *      removed as the CRM changes). In: events of the next 30 days become busy blocks that bookings avoid.
 * Endpoints follow Google Calendar API v3 and Microsoft Graph v1.0 documentation; they were exercised only against
 * fakes here, so test with your own OAuth app before relying on them.
 */
class CalendarSync
{
    public const PROVIDERS = ['google', 'microsoft'];
    private const WINDOW_DAYS = 30;

    public function configured(string $provider): bool
    {
        $c = config('services.' . $provider . '_calendar');

        return ! empty($c['client_id']) && ! empty($c['client_secret']);
    }

    public function redirectUri(string $provider): string
    {
        return url('/sales-ops/calendar/callback/' . $provider);
    }

    public function authUrl(string $provider, string $state): string
    {
        abort_unless($this->configured($provider), 422, __('This calendar is not configured on the server.'));
        $c = config('services.' . $provider . '_calendar');
        if ($provider === 'google') {
            return 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
                'client_id' => $c['client_id'], 'redirect_uri' => $this->redirectUri($provider), 'response_type' => 'code', 'access_type' => 'offline', 'prompt' => 'consent',
                'scope' => 'openid email https://www.googleapis.com/auth/calendar.events', 'state' => $state,
            ]);
        }

        return 'https://login.microsoftonline.com/' . ($c['tenant'] ?: 'common') . '/oauth2/v2.0/authorize?' . http_build_query([
            'client_id' => $c['client_id'], 'redirect_uri' => $this->redirectUri($provider), 'response_type' => 'code', 'response_mode' => 'query',
            'scope' => 'offline_access User.Read Calendars.ReadWrite', 'state' => $state, 'prompt' => 'select_account',
        ]);
    }

    private function tokenUrl(string $provider): string
    {
        return $provider === 'google' ? 'https://oauth2.googleapis.com/token'
            : 'https://login.microsoftonline.com/' . (config('services.microsoft_calendar.tenant') ?: 'common') . '/oauth2/v2.0/token';
    }

    /** Exchanges the OAuth code and stores the connection. */
    public function connect(int $ownerId, string $provider, string $code): CalendarConnection
    {
        $c = config('services.' . $provider . '_calendar');
        $res = Http::asForm()->timeout(30)->post($this->tokenUrl($provider), [
            'client_id' => $c['client_id'], 'client_secret' => $c['client_secret'], 'code' => $code, 'grant_type' => 'authorization_code', 'redirect_uri' => $this->redirectUri($provider),
        ]);
        if (! $res->successful() || ! $res->json('access_token')) {
            throw new \RuntimeException('Calendar authorization failed: ' . ($res->json('error_description') ?: 'HTTP ' . $res->status()));
        }
        $email = $provider === 'google'
            ? Http::withToken($res->json('access_token'))->get('https://www.googleapis.com/oauth2/v2/userinfo')->json('email')
            : (Http::withToken($res->json('access_token'))->get('https://graph.microsoft.com/v1.0/me')->json('mail') ?: Http::withToken($res->json('access_token'))->get('https://graph.microsoft.com/v1.0/me')->json('userPrincipalName'));
        $old = CalendarConnection::where('user_id', $ownerId)->where('provider', $provider)->first();

        return CalendarConnection::updateOrCreate(['user_id' => $ownerId, 'provider' => $provider], [
            'account_email' => $email, 'access_token' => $res->json('access_token'), 'refresh_token' => $res->json('refresh_token') ?: $old?->refresh_token,
            'expires_at' => now()->addSeconds((int) $res->json('expires_in', 3600) - 60), 'status' => 'connected', 'last_error' => null,
        ])->fresh();
    }

    public function disconnect(CalendarConnection $c): void
    {
        CalendarLink::where('user_id', $c->user_id)->where('provider', $c->provider)->delete();
        CalendarBusy::where('user_id', $c->user_id)->where('provider', $c->provider)->delete();
        $c->delete();
    }

    private function token(CalendarConnection $c): string
    {
        if ($c->access_token && $c->expires_at && $c->expires_at->isFuture()) {
            return $c->access_token;
        }
        if (! $c->refresh_token) {
            throw new \RuntimeException('Calendar authorization expired: connect again');
        }
        $cfg = config('services.' . $c->provider . '_calendar');
        $res = Http::asForm()->timeout(30)->post($this->tokenUrl($c->provider), [
            'client_id' => $cfg['client_id'], 'client_secret' => $cfg['client_secret'], 'refresh_token' => $c->refresh_token, 'grant_type' => 'refresh_token',
        ]);
        if (! $res->successful() || ! $res->json('access_token')) {
            throw new \RuntimeException('Calendar authorization expired: connect again');
        }
        $c->update(['access_token' => $res->json('access_token'), 'refresh_token' => $res->json('refresh_token') ?: $c->refresh_token, 'expires_at' => now()->addSeconds((int) $res->json('expires_in', 3600) - 60)]);

        return $c->access_token;
    }

    private function http(CalendarConnection $c): PendingRequest
    {
        return Http::withToken($this->token($c))->acceptJson()->timeout(30);
    }

    // ---- what goes out ----------------------------------------------------------------------------------------------------

    /** @return array<string,array> "kind:id" => item */
    private function items(int $owner): array
    {
        $out = [];
        foreach (Task::where('user_id', $owner)->whereNull('done_at')->whereNotNull('due_at')->where('due_at', '>=', now()->subDay())->limit(300)->get() as $t) {
            $out["task:{$t->id}"] = ['kind' => 'task', 'id' => $t->id, 'title' => (string) $t->title, 'start' => $t->due_at, 'end' => $t->due_at->copy()->addMinutes(30), 'desc' => (string) $t->notes, 'allDay' => false, 'meeting' => false];
        }
        foreach (Booking::where('user_id', $owner)->where('status', 'confirmed')->where('starts_at', '>=', now()->subDay())->limit(300)->get() as $b) {
            $out["booking:{$b->id}"] = ['kind' => 'booking', 'id' => $b->id, 'title' => 'Booking: ' . $b->name, 'start' => $b->starts_at, 'end' => $b->ends_at ?? $b->starts_at->copy()->addHour(), 'desc' => trim($b->phone . ' ' . $b->email), 'allDay' => false, 'meeting' => true];
        }
        foreach (Deal::where('user_id', $owner)->where('status', 'open')->whereNotNull('expected_close_date')->where('expected_close_date', '>=', now()->toDateString())->limit(300)->get() as $d) {
            $out["deal:{$d->id}"] = ['kind' => 'deal', 'id' => $d->id, 'title' => 'Expected close: ' . $d->title, 'start' => Carbon::parse($d->expected_close_date), 'end' => Carbon::parse($d->expected_close_date)->addDay(), 'desc' => number_format((float) $d->value, 2), 'allDay' => true, 'meeting' => false];
        }

        return $out;
    }

    private function payload(CalendarConnection $c, array $i, bool $create): array
    {
        $meet = $i['meeting'] && $c->video_meetings && $create;
        if ($c->provider === 'google') {
            $p = ['summary' => mb_substr($i['title'], 0, 200), 'description' => $i['desc']];
            $p += $i['allDay']
                ? ['start' => ['date' => $i['start']->format('Y-m-d')], 'end' => ['date' => $i['end']->format('Y-m-d')]]
                : ['start' => ['dateTime' => $i['start']->copy()->utc()->format('Y-m-d\TH:i:s\Z')], 'end' => ['dateTime' => $i['end']->copy()->utc()->format('Y-m-d\TH:i:s\Z')]];
            if ($meet) {
                $p['conferenceData'] = ['createRequest' => ['requestId' => 'sama-' . $i['kind'] . $i['id'] . '-' . now()->timestamp, 'conferenceSolutionKey' => ['type' => 'hangoutsMeet']]];
            }

            return $p;
        }
        $fmt = fn (Carbon $d) => ['dateTime' => $d->copy()->utc()->format('Y-m-d\TH:i:s'), 'timeZone' => 'UTC'];
        $p = ['subject' => mb_substr($i['title'], 0, 200), 'body' => ['contentType' => 'text', 'content' => $i['desc']], 'start' => $fmt($i['start']), 'end' => $fmt($i['end']), 'isAllDay' => $i['allDay']];
        if ($i['allDay']) {
            $p['start'] = ['dateTime' => $i['start']->format('Y-m-d') . 'T00:00:00', 'timeZone' => 'UTC'];
            $p['end'] = ['dateTime' => $i['end']->format('Y-m-d') . 'T00:00:00', 'timeZone' => 'UTC'];
        }
        if ($meet) {
            $p += ['isOnlineMeeting' => true, 'onlineMeetingProvider' => 'teamsForBusiness'];
        }

        return $p;
    }

    private function base(CalendarConnection $c): string
    {
        return $c->provider === 'google' ? 'https://www.googleapis.com/calendar/v3/calendars/primary/events' : 'https://graph.microsoft.com/v1.0/me/events';
    }

    private function push(CalendarConnection $c): array
    {
        $items = $this->items($c->user_id);
        $links = CalendarLink::where('user_id', $c->user_id)->where('provider', $c->provider)->get()->keyBy(fn ($l) => $l->kind . ':' . $l->ref_id);
        $n = ['created' => 0, 'updated' => 0, 'deleted' => 0];

        foreach ($items as $key => $i) {
            $hash = md5(json_encode([$i['title'], $i['start']->timestamp, $i['end']->timestamp, $i['desc']]));
            $link = $links->get($key);
            if ($link && $link->hash === $hash) {
                continue;
            }
            if ($link) {
                $res = $this->http($c)->patch($this->base($c) . '/' . rawurlencode($link->external_id), $this->payload($c, $i, false));
                if ($res->status() === 404 || $res->status() === 410) { // removed on the calendar side: recreate
                    $link->delete();
                    $link = null;
                } elseif (! $res->successful()) {
                    throw new \RuntimeException('Calendar update failed: HTTP ' . $res->status());
                } else {
                    $link->update(['hash' => $hash]);
                    $n['updated']++;
                    continue;
                }
            }
            $url = $this->base($c) . ($c->provider === 'google' ? '?conferenceDataVersion=1' : '');
            $res = $this->http($c)->post($url, $this->payload($c, $i, true));
            if (! $res->successful() || ! $res->json('id')) {
                throw new \RuntimeException('Calendar create failed: HTTP ' . $res->status());
            }
            CalendarLink::create(['user_id' => $c->user_id, 'provider' => $c->provider, 'kind' => $i['kind'], 'ref_id' => $i['id'], 'external_id' => $res->json('id'), 'hash' => $hash]);
            $n['created']++;
            $join = $c->provider === 'google' ? $res->json('hangoutLink') : $res->json('onlineMeeting.joinUrl');
            if ($join && $i['kind'] === 'booking') {
                Booking::whereKey($i['id'])->whereNull('meeting_url')->update(['meeting_url' => mb_substr($join, 0, 500)]);
            }
        }
        foreach ($links as $key => $link) {
            if (! isset($items[$key])) {
                $this->http($c)->delete($this->base($c) . '/' . rawurlencode($link->external_id));
                $link->delete();
                $n['deleted']++;
            }
        }

        return $n;
    }

    // ---- what comes in ------------------------------------------------------------------------------------------------------

    private function pull(CalendarConnection $c): int
    {
        $from = now()->startOfDay();
        $to = now()->addDays(self::WINDOW_DAYS)->endOfDay();
        $ours = CalendarLink::where('user_id', $c->user_id)->where('provider', $c->provider)->pluck('external_id')->all();
        $rows = [];
        if ($c->provider === 'google') {
            $query = ['timeMin' => $from->copy()->utc()->format('Y-m-d\TH:i:s\Z'), 'timeMax' => $to->copy()->utc()->format('Y-m-d\TH:i:s\Z'), 'singleEvents' => 'true', 'maxResults' => 250];
            foreach ($this->pages($c, $this->http($c), $this->base($c), $query) as $e) {
                if (($e['status'] ?? '') === 'cancelled' || ($e['transparency'] ?? '') === 'transparent' || in_array($e['id'] ?? '', $ours, true) || empty($e['start']['dateTime'])) {
                    continue; // all-day, free or our own events do not block slots
                }
                $rows[] = [$e['id'], Carbon::parse($e['start']['dateTime']), Carbon::parse($e['end']['dateTime'])];
            }
        } else {
            $query = [
                'startDateTime' => $from->copy()->utc()->format('Y-m-d\TH:i:s'), 'endDateTime' => $to->copy()->utc()->format('Y-m-d\TH:i:s'), '$top' => 250, '$select' => 'id,start,end,isAllDay,showAs,isCancelled'];
            $http = $this->http($c)->withHeaders(['Prefer' => 'outlook.timezone="UTC"']);
            foreach ($this->pages($c, $http, 'https://graph.microsoft.com/v1.0/me/calendarView', $query) as $e) {
                if (! empty($e['isCancelled']) || ! empty($e['isAllDay']) || in_array($e['showAs'] ?? 'busy', ['free', 'workingElsewhere'], true) || in_array($e['id'] ?? '', $ours, true)) {
                    continue;
                }
                $rows[] = [$e['id'], Carbon::parse($e['start']['dateTime'], 'UTC'), Carbon::parse($e['end']['dateTime'], 'UTC')];
            }
        }
        CalendarBusy::where('user_id', $c->user_id)->where('provider', $c->provider)->delete();
        foreach ($rows as [$id, $s, $e]) {
            CalendarBusy::create(['user_id' => $c->user_id, 'provider' => $c->provider, 'external_id' => $id, 'starts_at' => $s->copy()->utc(), 'ends_at' => $e->copy()->utc()]);
        }

        return count($rows);
    }

    /** Every event of a listing: Google continues with nextPageToken, Graph with the full @odata.nextLink address. */
    private function pages(CalendarConnection $c, PendingRequest $http, string $url, ?array $query): \Generator
    {
        for ($i = 0; $url && $i < 40; $i++) {
            $res = $query === null ? $http->get($url) : $http->get($url, $query);
            if (! $res->successful()) {
                throw new \RuntimeException('Calendar read failed: HTTP ' . $res->status());
            }
            $body = (array) $res->json();
            yield from (array) ($body[$c->provider === 'google' ? 'items' : 'value'] ?? []);
            if ($c->provider === 'google') {
                $token = $body['nextPageToken'] ?? null;
                $query['pageToken'] = $token;
                $url = $token ? $url : null;
            } else {
                $url = $body['@odata.nextLink'] ?? null;
                $query = null; // the link already carries the parameters
            }
        }
    }

    public function sync(CalendarConnection $c): array
    {
        try {
            $r = ['out' => $c->sync_out ? $this->push($c) : null, 'busy' => $c->sync_in ? $this->pull($c) : null];
            $c->update(['status' => 'connected', 'last_error' => null, 'last_sync_at' => now(), 'last_result' => $r]);

            return $r;
        } catch (\Throwable $e) {
            $c->update(['status' => 'error', 'last_error' => mb_substr($e->getMessage(), 0, 500)]);
            throw $e;
        }
    }
}
