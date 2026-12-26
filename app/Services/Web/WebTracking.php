<?php

namespace App\Services\Web;

use App\Models\Contact;
use App\Models\User;
use App\Models\WebTracker;
use App\Models\WebView;
use App\Models\WebVisitor;
use Illuminate\Support\Str;

/**
 * First-party page tracking of the account's own website. No IP address is stored. A visitor is only tied to a contact when
 * they arrive through a signed link of an e-mail this system sent to that contact.
 */
class WebTracking
{
    public function for(User $owner): WebTracker
    {
        return WebTracker::where('user_id', $owner->id)->first() ?? WebTracker::create(['user_id' => $owner->id, 'key' => Str::random(32)])->fresh();
    }

    public function update(User $owner, array $input): WebTracker
    {
        if (isset($input['domain'])) {
            $input['domain'] = strtolower(trim(preg_replace('~^https?://|/.*$~i', '', trim((string) $input['domain'])))) ?: null;
        }
        $d = validator($input, ['enabled' => 'sometimes|boolean', 'domain' => ['nullable', 'string', 'max:160', 'regex:/^[a-z0-9.-]+\.[a-z]{2,}$/']])->validate();
        $t = $this->for($owner);
        $t->fill($d);
        abort_if($t->enabled && !$t->domain, 422, __('Enter your website domain first.'));
        $t->save();

        return $t;
    }

    public function present(WebTracker $t): array
    {
        return ['enabled' => $t->enabled, 'domain' => $t->domain, 'snippet' => '<script async src="' . route('track.script', $t->key) . '"></script>'];
    }

    public static function belongs(string $url, ?string $domain): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return $domain && $host !== '' && ($host === $domain || str_ends_with($host, '.' . $domain));
    }

    private static function sign(int $contactId): string
    {
        return $contactId . '.' . substr(hash_hmac('sha256', 'visitor|' . $contactId, (string) config('app.key')), 0, 24);
    }

    /** Adds the signed contact mark to a link of an e-mail, only for the account's own website with tracking on. */
    public function decorate(int $userId, int $contactId, string $url): string
    {
        $t = WebTracker::where('user_id', $userId)->where('enabled', true)->first();
        if (!$t || !self::belongs($url, $t->domain)) {
            return $url;
        }
        [$base, $fragment] = array_pad(explode('#', $url, 2), 2, null);

        return $base . (str_contains($base, '?') ? '&' : '?') . 'sv=' . self::sign($contactId) . ($fragment !== null ? '#' . $fragment : '');
    }

    public function record(WebTracker $t, array $p): void
    {
        $uid = (string) ($p['v'] ?? '');
        $url = (string) ($p['u'] ?? '');
        if (!preg_match('/^[a-zA-Z0-9]{16,40}$/', $uid) || !self::belongs($url, $t->domain) || !preg_match('~^https?://~i', $url)) {
            return;
        }
        $visitor = WebVisitor::firstOrCreate(['user_id' => $t->user_id, 'uid' => $uid], ['first_seen_at' => now()]);
        if (WebView::where('visitor_id', $visitor->id)->where('created_at', '>=', now()->subDay())->count() >= 200) {
            return;
        }
        if (preg_match('/^(\d+)\.[a-f0-9]{24}$/', (string) ($p['sv'] ?? ''), $m) && hash_equals(self::sign((int) $m[1]), $p['sv'])
            && Contact::where('user_id', $t->user_id)->whereKey($m[1])->exists()) {
            $visitor->contact_id = (int) $m[1];
        }
        if (!$visitor->last_seen_at || $visitor->last_seen_at->lt(now()->subMinutes(30))) {
            $visitor->visits++;
        }
        $visitor->pageviews++;
        $visitor->last_seen_at = now();
        $visitor->save();
        // the mark itself is never kept in the address
        WebView::create(['visitor_id' => $visitor->id, 'url' => mb_substr(preg_replace('/([?&])sv=[^&#]*&?/', '$1', $url), 0, 500), 'title' => mb_substr((string) ($p['t'] ?? ''), 0, 200) ?: null,
            'referrer' => mb_substr((string) ($p['r'] ?? ''), 0, 500) ?: null, 'created_at' => now()]);
    }

    public function visitors(int $userId, int $limit = 100): array
    {
        $rows = WebVisitor::where('user_id', $userId)->orderByDesc('last_seen_at')->limit($limit)->get();
        $names = Contact::where('user_id', $userId)->whereIn('id', $rows->pluck('contact_id')->filter())->pluck('name', 'id');

        return $rows->map(fn ($v) => ['id' => $v->id, 'contact_id' => $v->contact_id, 'contact' => $names[$v->contact_id] ?? null, 'visits' => $v->visits, 'pageviews' => $v->pageviews,
            'last_seen_at' => $v->last_seen_at?->toIso8601String(), 'last_page' => WebView::where('visitor_id', $v->id)->latest('id')->value('url')])->all();
    }

    public function views(int $userId, int $visitorId): array
    {
        $v = WebVisitor::where('user_id', $userId)->findOrFail($visitorId);

        return WebView::where('visitor_id', $v->id)->latest('id')->limit(200)->get(['url', 'title', 'referrer', 'created_at'])->toArray();
    }

    /** Page history is kept for $days days. */
    public function prune(int $days = 90): int
    {
        $n = WebView::where('created_at', '<', now()->subDays($days))->delete();
        WebVisitor::where('last_seen_at', '<', now()->subDays($days))->delete();

        return $n;
    }
}
