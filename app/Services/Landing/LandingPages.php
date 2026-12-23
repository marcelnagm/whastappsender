<?php

namespace App\Services\Landing;

use App\Models\ContactForm;
use App\Models\ContactFormSubmission;
use App\Models\Deal;
use App\Models\LandingPage;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Hosted landing pages (/lp/{slug}): headline, text and the account's own contact form. Every visit is counted with its UTM source /
 * campaign (no IP stored: a daily hash tells unique visitors apart); form submissions made on the page carry the same UTM data, so the
 * statistics show visits, leads, conversion and the deals won by each source.
 */
class LandingPages
{
    private const BOT = '/bot|crawl|spider|slurp|preview|facebookexternalhit|headless|monitor|curl|wget/i';

    public function rules(?int $ignore = null): array
    {
        return [
            'name' => 'required|string|min:2|max:120',
            'slug' => ['nullable', 'string', 'regex:/^[a-z0-9]+(-[a-z0-9]+)*$/', 'min:3', 'max:60', Rule::unique('landing_pages', 'slug')->ignore($ignore)],
            'headline' => 'required|string|min:2|max:160', 'subheadline' => 'nullable|string|max:300', 'body' => 'nullable|string|max:5000',
            'image_url' => ['nullable', 'string', 'max:500', 'regex:/^https:\/\//i'], 'accent_color' => ['nullable', 'regex:/^#[0-9a-fA-F]{3,8}$/'],
            'contact_form_id' => 'required|integer', 'active' => 'sometimes|boolean',
        ];
    }

    private function check(User $owner, array $d): array
    {
        if (isset($d['contact_form_id'])) {
            abort_unless(ContactForm::where('user_id', $owner->id)->whereKey($d['contact_form_id'])->exists(), 422, __('Choose one of your forms.'));
        }

        return $d;
    }

    public function create(User $owner, array $data): LandingPage
    {
        $d = $this->check($owner, Validator::make($data, $this->rules())->validate());
        $d['slug'] = $this->slug($d['slug'] ?? null, $d['name']);

        return LandingPage::create($d + ['user_id' => $owner->id]);
    }

    public function update(User $owner, LandingPage $p, array $data): LandingPage
    {
        $rules = array_map(fn ($r) => is_string($r) ? 'sometimes|' . $r : $r, $this->rules($p->id));
        $rules['slug'] = $this->rules($p->id)['slug'];
        $d = $this->check($owner, Validator::make($data, array_diff_key($rules, ['name' => 1]) + ['name' => 'sometimes|string|min:2|max:120'])->validate());
        $p->update($d);

        return $p->fresh();
    }

    private function slug(?string $wanted, string $name): string
    {
        $base = $wanted ?: (Str::slug($name) ?: 'page');
        $base = Str::limit($base, 50, '');
        $s = $base;
        for ($i = 2; LandingPage::where('slug', $s)->exists(); $i++) {
            $s = $base . '-' . $i;
        }

        return $s;
    }

    /** Counts a visit unless it looks like a robot. */
    public function record(LandingPage $p, Request $r): void
    {
        if (preg_match(self::BOT, (string) $r->userAgent())) {
            return;
        }
        $clean = fn ($v) => ($v = trim(strip_tags((string) $v))) === '' ? null : Str::limit($v, 80, '');
        $ref = Str::lower((string) parse_url((string) $r->headers->get('Referer'), PHP_URL_HOST));
        $own = Str::lower((string) parse_url(url('/'), PHP_URL_HOST));
        DB::table('landing_visits')->insert([
            'landing_page_id' => $p->id, 'visitor' => substr(hash('sha256', $r->ip() . '|' . $r->userAgent() . '|' . now()->toDateString() . '|' . config('app.key')), 0, 32),
            'utm_source' => $clean($r->query('utm_source')), 'utm_medium' => $clean($r->query('utm_medium')), 'utm_campaign' => $clean($r->query('utm_campaign')),
            'referrer_host' => $ref && $ref !== $own ? Str::limit($ref, 120, '') : null, 'created_at' => now(),
        ]);
        $p->increment('views_count');
    }

    public function stats(LandingPage $p, int $days = 30): array
    {
        $days = max(1, min(365, $days));
        $from = now()->subDays($days)->startOfDay();
        $visits = DB::table('landing_visits')->where('landing_page_id', $p->id)->where('created_at', '>=', $from)->get(['visitor', 'utm_source', 'utm_campaign', 'referrer_host']);
        $subs = ContactFormSubmission::where('contact_form_id', $p->contact_form_id)->where('created_at', '>=', $from)->orderByDesc('id')->limit(20000)->get(['id', 'contact_id', 'utm'])
            ->filter(fn ($s) => (($s->utm ?? [])['page'] ?? null) === '/lp/' . $p->slug);

        $src = fn ($v) => $v ?: 'direct';
        $bySource = [];
        foreach ($visits as $v) {
            $k = $src($v->utm_source);
            $bySource[$k] ??= ['source' => $k, 'visits' => 0, 'leads' => 0, 'won_deals' => 0, 'won_value' => 0.0, '_v' => [], '_c' => []];
            $bySource[$k]['visits']++;
            $bySource[$k]['_v'][$v->visitor] = 1;
        }
        foreach ($subs as $s) {
            $k = $src(($s->utm ?? [])['utm_source'] ?? null);
            $bySource[$k] ??= ['source' => $k, 'visits' => 0, 'leads' => 0, 'won_deals' => 0, 'won_value' => 0.0, '_v' => [], '_c' => []];
            $bySource[$k]['leads']++;
            if ($s->contact_id) {
                $bySource[$k]['_c'][$s->contact_id] = 1;
            }
        }
        $totalWon = ['deals' => 0, 'value' => 0.0];
        foreach ($bySource as &$row) {
            $ids = array_keys($row['_c']);
            if ($ids) {
                $won = Deal::where('user_id', $p->user_id)->where('status', 'won')->whereIn('contact_id', $ids);
                $row['won_deals'] = (clone $won)->count();
                $row['won_value'] = round((float) (clone $won)->sum('value'), 2);
            }
            $row['unique_visitors'] = count($row['_v']);
            $row['conversion_pct'] = $row['visits'] ? round(min($row['leads'], $row['visits']) / $row['visits'] * 100, 1) : null;
            $totalWon['deals'] += $row['won_deals'];
            $totalWon['value'] += $row['won_value'];
            unset($row['_v'], $row['_c']);
        }
        unset($row);
        usort($bySource, fn ($a, $b) => $b['visits'] <=> $a['visits']);
        $n = $visits->count();
        $byRef = $visits->whereNotNull('referrer_host')->countBy('referrer_host')->sortDesc()->take(10)->map(fn ($c, $h) => ['referrer' => $h, 'visits' => $c])->values()->all();
        $byCampaign = $visits->whereNotNull('utm_campaign')->countBy('utm_campaign')->sortDesc()->take(10)->map(fn ($c, $h) => ['campaign' => $h, 'visits' => $c])->values()->all();

        return ['page' => $p->slug, 'days' => $days, 'visits' => $n, 'unique_visitors' => $visits->pluck('visitor')->unique()->count(), 'leads' => $subs->count(),
            'conversion_pct' => $n ? round(min($subs->count(), $n) / $n * 100, 1) : null, 'won_deals' => $totalWon['deals'], 'won_value' => round($totalWon['value'], 2),
            'by_source' => $bySource, 'by_referrer' => $byRef, 'by_campaign' => $byCampaign];
    }

    public function present(LandingPage $p): array
    {
        return $p->only(['id', 'slug', 'name', 'headline', 'subheadline', 'body', 'image_url', 'accent_color', 'contact_form_id', 'active', 'views_count']) + ['url' => $p->url()];
    }
}
