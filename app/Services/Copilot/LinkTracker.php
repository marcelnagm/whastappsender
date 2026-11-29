<?php

namespace App\Services\Copilot;

use App\Models\CopilotSetting;
use App\Models\TrackedLink;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Link tracking: a link in a message is replaced by a short address of this system (`/l/{code}`) that records the click and redirects.
 * One link per (account, address, campaign, contact), so a click always says WHO and WHICH campaign. Only a keyed hash of the visitor's
 * address is kept (to count distinct visitors) and visits by link-preview robots (WhatsApp, Telegram, Facebook...) are not counted.
 * Opt-in per account (`track_links`); the destination must be http(s).
 */
class LinkTracker
{
    private const BOTS = '/bot|crawl|spider|preview|facebookexternalhit|whatsapp|telegram|slack|discord|skype|twitter|embedly|curl|wget|python-requests|headless/i';

    public static function enabled(int $userId): bool
    {
        return (bool) CopilotSetting::where('user_id', $userId)->value('track_links');
    }

    public static function validUrl(string $url): bool
    {
        return mb_strlen($url) <= 2000 && preg_match('#^https?://[^\s]+$#i', $url) && filter_var($url, FILTER_VALIDATE_URL) !== false;
    }

    /** @param array{campaign_id?:?int,contact_id?:?int,chat_id?:?int,label?:?string} $ctx */
    public function create(int $userId, string $url, array $ctx = []): TrackedLink
    {
        abort_if(!self::validUrl($url), 422, __('Enter a valid http(s) address.'));
        $key = ['user_id' => $userId, 'url' => $url, 'campaign_id' => $ctx['campaign_id'] ?? null, 'contact_id' => $ctx['contact_id'] ?? null];
        if ($found = TrackedLink::where($key)->first()) {
            return $found;
        }
        do {
            $code = Str::random(7);
        } while (TrackedLink::where('code', $code)->exists());

        return TrackedLink::create($key + ['code' => $code, 'chat_id' => $ctx['chat_id'] ?? null, 'label' => isset($ctx['label']) ? mb_substr($ctx['label'], 0, 120) : null]);
    }

    /** Replaces every http(s) link of the text (links of this system are left alone). */
    public function rewrite(string $text, int $userId, array $ctx = []): string
    {
        $own = parse_url(config('app.url'), PHP_URL_HOST);

        return preg_replace_callback('#https?://[^\s<>"\']+#i', function ($m) use ($userId, $ctx, $own) {
            $url = rtrim($m[0], '.,;:!?)');
            $tail = substr($m[0], strlen($url));
            if (($own && parse_url($url, PHP_URL_HOST) === $own && str_contains($url, '/l/')) || !self::validUrl($url)) {
                return $m[0];
            }

            return $this->create($userId, $url, $ctx)->shortUrl() . $tail;
        }, $text) ?? $text;
    }

    /** Rewrites only when the account turned tracking on. */
    public function rewriteIfEnabled(string $text, int $userId, array $ctx = []): string
    {
        return self::enabled($userId) ? $this->rewrite($text, $userId, $ctx) : $text;
    }

    /** Records the click unless it comes from a link-preview robot. */
    public function click(TrackedLink $link, Request $request): void
    {
        $agent = (string) $request->userAgent();
        if ($request->isMethod('HEAD') || $agent === '' || preg_match(self::BOTS, $agent)) {
            return;
        }
        DB::table('link_clicks')->insert(['link_id' => $link->id, 'visitor' => hash_hmac('sha256', (string) $request->ip(), (string) config('app.key')), 'agent' => mb_substr($agent, 0, 120), 'created_at' => now()]);
        DB::table('tracked_links')->where('id', $link->id)->update(['clicks' => DB::raw('clicks + 1'), 'last_clicked_at' => now(), 'first_clicked_at' => DB::raw('coalesce(first_clicked_at, ' . DB::getPdo()->quote(now()->toDateTimeString()) . ')')]);
    }

    /** @return array<int,array{id:int,code:string,url:string,short_url:string,label:?string,campaign_id:?int,contact_id:?int,clicks:int,unique:int,last_clicked_at:?string}> */
    public function stats(int $userId, ?int $campaignId = null, ?int $contactId = null, int $limit = 50): array
    {
        $links = TrackedLink::where('user_id', $userId)->when($campaignId, fn ($q) => $q->where('campaign_id', $campaignId))->when($contactId, fn ($q) => $q->where('contact_id', $contactId))
            ->orderByDesc('clicks')->orderByDesc('id')->limit($limit)->get();
        $unique = DB::table('link_clicks')->whereIn('link_id', $links->pluck('id'))->groupBy('link_id')->selectRaw('link_id, count(distinct visitor) as n')->pluck('n', 'link_id');

        return $links->map(fn (TrackedLink $l) => ['id' => $l->id, 'code' => $l->code, 'url' => $l->url, 'short_url' => $l->shortUrl(), 'label' => $l->label, 'campaign_id' => $l->campaign_id, 'contact_id' => $l->contact_id,
            'clicks' => (int) $l->clicks, 'unique' => (int) ($unique[$l->id] ?? 0), 'last_clicked_at' => optional($l->last_clicked_at)->toDateTimeString()])->all();
    }

    /** Campaign totals: links, clicks and contacts who clicked. @return array<int,array{links:int,clicks:int,contacts:int}> by campaign id */
    public function byCampaign(int $userId): array
    {
        return TrackedLink::where('user_id', $userId)->whereNotNull('campaign_id')->selectRaw('campaign_id, count(*) as links, sum(clicks) as clicks, sum(case when clicks > 0 then 1 else 0 end) as contacts')
            ->groupBy('campaign_id')->get()->mapWithKeys(fn ($r) => [(int) $r->campaign_id => ['links' => (int) $r->links, 'clicks' => (int) $r->clicks, 'contacts' => (int) $r->contacts]])->all();
    }
}
