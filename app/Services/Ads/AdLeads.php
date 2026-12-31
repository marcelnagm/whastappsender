<?php

namespace App\Services\Ads;

use App\Models\AdConnection;
use App\Models\AdLead;
use App\Models\Contact;
use App\Models\CurrencySetting;
use App\Models\Deal;
use App\Models\User;
use App\Services\Billing\Entitlements;
use App\Services\Chat\ChatMessageRecorder;
use App\Services\Pipeline\LeadDeals;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Leads from Meta (Facebook / Instagram) and Google Ads lead forms become contacts and deals; when such a deal is won,
 * the conversion goes back to Meta (Conversions API) and is listed in the CSV that Google Ads imports.
 */
class AdLeads
{
    public function connection(User $owner): AdConnection
    {
        return AdConnection::where('user_id', $owner->id)->first()
            ?? AdConnection::create(['user_id' => $owner->id, 'key' => Str::random(40), 'meta_verify_token' => Str::random(32), 'google_key' => Str::random(32)])->fresh();
    }

    public function update(User $owner, array $input): AdConnection
    {
        $d = validator($input, ['meta_app_secret' => 'nullable|string|max:200', 'meta_page_token' => 'nullable|string|max:600', 'meta_pixel_id' => 'nullable|regex:/^\d{5,30}$/',
            'meta_capi_token' => 'nullable|string|max:600', 'grant_consent' => 'sometimes|boolean', 'send_conversions' => 'sometimes|boolean'])->validate();
        $c = $this->connection($owner);
        foreach (['meta_app_secret', 'meta_page_token', 'meta_capi_token'] as $secret) {
            if (empty($d[$secret])) {
                unset($d[$secret]); // empty = keep the stored one
            }
        }
        $c->update($d);

        return $c;
    }

    public function present(AdConnection $c): array
    {
        return ['meta_webhook_url' => route('webhooks.ads.meta', $c->key), 'meta_verify_token' => $c->meta_verify_token,
            'google_webhook_url' => route('webhooks.ads.google', $c->key), 'google_key' => $c->google_key,
            'meta_app_secret_set' => (bool) $c->meta_app_secret, 'meta_page_token_set' => (bool) $c->meta_page_token, 'meta_capi_token_set' => (bool) $c->meta_capi_token,
            'meta_pixel_id' => $c->meta_pixel_id, 'grant_consent' => $c->grant_consent, 'send_conversions' => $c->send_conversions];
    }

    /** Reads the answers of a Meta lead (the webhook only carries its id). False = try again later. */
    public function fromMeta(AdConnection $c, string $leadgenId): bool
    {
        if (AdLead::where(['user_id' => $c->user_id, 'provider' => 'meta', 'external_id' => $leadgenId])->exists()) {
            return true;
        }
        if (!$c->meta_page_token) {
            return false;
        }
        $res = Http::timeout(15)->withToken($c->meta_page_token)->get(config('facebook.graph_url') . '/' . config('facebook.api_version') . '/' . $leadgenId);
        if (!$res->successful()) {
            return false;
        }
        $f = collect($res->json('field_data', []))->mapWithKeys(fn ($x) => [(string) ($x['name'] ?? '') => (string) ($x['values'][0] ?? '')]);
        $this->store($c, 'meta', $leadgenId, $f['full_name'] ?? trim(($f['first_name'] ?? '') . ' ' . ($f['last_name'] ?? '')), $f['email'] ?? null, $f['phone_number'] ?? null,
            ['form_id' => mb_substr((string) $res->json('form_id'), 0, 60)]);

        return true;
    }

    public function fromGoogle(AdConnection $c, array $p): void
    {
        $f = collect((array) ($p['user_column_data'] ?? []))->mapWithKeys(fn ($x) => [(string) ($x['column_id'] ?? '') => (string) ($x['string_value'] ?? '')]);
        $this->store($c, 'google', mb_substr((string) $p['lead_id'], 0, 190), $f['FULL_NAME'] ?? trim(($f['FIRST_NAME'] ?? '') . ' ' . ($f['LAST_NAME'] ?? '')),
            $f['EMAIL'] ?? $f['WORK_EMAIL'] ?? null, $f['PHONE_NUMBER'] ?? $f['WORK_PHONE'] ?? null,
            ['form_id' => mb_substr((string) ($p['form_id'] ?? ''), 0, 60), 'click_id' => mb_substr((string) ($p['gcl_id'] ?? ''), 0, 255) ?: null, 'test' => (bool) ($p['is_test'] ?? false)]);
    }

    private function store(AdConnection $c, string $provider, string $id, ?string $name, ?string $email, ?string $phone, array $extra): void
    {
        $owner = User::findOrFail($c->user_id);
        DB::transaction(function () use ($c, $owner, $provider, $id, $name, $email, $phone, $extra) {
            $lead = AdLead::firstOrCreate(['user_id' => $c->user_id, 'provider' => $provider, 'external_id' => $id], $extra);
            if (!$lead->wasRecentlyCreated || $lead->test) {
                return; // test leads are listed but never enter the CRM
            }
            $phone = preg_replace('/\D+/', '', (string) $phone);
            $email = filter_var(mb_strtolower(trim((string) $email)), FILTER_VALIDATE_EMAIL) ?: null;
            $name = mb_substr(trim((string) $name), 0, 120) ?: null;
            if ($phone === '' && !$email) {
                return;
            }
            $contact = $phone !== '' ? app(ChatMessageRecorder::class)->findContact((int) $owner->id, $phone) : Contact::where('user_id', $owner->id)->where('email', $email)->first();
            if (!$contact) {
                if (!app(Entitlements::class)->allows($owner, 'contacts')) {
                    return;
                }
                $contact = Contact::create(['user_id' => $owner->id, 'contact' => $phone, 'name' => $name ?: ($email ?: '+' . $phone), 'email' => $email, 'status' => 'ativo']);
            } elseif ($email && !$contact->email) {
                $contact->update(['email' => $email]);
            }
            // an opt-out is never undone by a new ad form
            if ($c->grant_consent && $contact->consent_status !== 'revoked') {
                app(\App\Services\Consent\Consent::class)->grant($contact, 'ads', $provider . ' lead form ' . ($extra['form_id'] ?? ''));
            }
            $origin = $provider === 'meta' ? 'Meta Ads' : 'Google Ads';
            $deal = app(LeadDeals::class)->fromForm($owner, $contact, null, $origin . ' — ' . $contact->name, $origin);
            $lead->update(['contact_id' => $contact->id, 'deal_id' => $deal?->id]);
        });
    }

    private function won(int $userId, string $provider)
    {
        return AdLead::where('ad_leads.user_id', $userId)->where('provider', $provider)->where('test', false)
            ->join('deals', 'deals.id', '=', 'ad_leads.deal_id')->where('deals.status', 'won')
            ->select('ad_leads.*', 'deals.value as deal_value', 'deals.currency as deal_currency', 'deals.closed_at as won_at');
    }

    /** Sends won Meta leads to the Conversions API. @return int how many were accepted */
    public function sendConversions(AdConnection $c): int
    {
        if (!$c->send_conversions || !$c->meta_pixel_id || !$c->meta_capi_token) {
            return 0;
        }
        $ok = 0;
        // Meta refuses events older than 7 days
        foreach ($this->won($c->user_id, 'meta')->whereNull('conversion_sent_at')->where('conversion_attempts', '<', 3)->where('deals.closed_at', '>=', now()->subDays(7))->limit(100)->get() as $lead) {
            $contact = Contact::find($lead->contact_id);
            $hash = fn (?string $v) => $v ? [hash('sha256', $v)] : null;
            $res = Http::timeout(15)->withToken($c->meta_capi_token)->post(config('facebook.graph_url') . '/' . config('facebook.api_version') . '/' . $c->meta_pixel_id . '/events', ['data' => [[
                'event_name' => 'Purchase', 'event_time' => \Illuminate\Support\Carbon::parse($lead->won_at)->timestamp, 'event_id' => 'deal-' . $lead->deal_id, 'action_source' => 'system_generated',
                'user_data' => array_filter(['lead_id' => ctype_digit($lead->external_id) ? (int) $lead->external_id : null, 'em' => $hash(mb_strtolower(trim((string) $contact?->email))), 'ph' => $hash(preg_replace('/\D+/', '', (string) $contact?->contact))]),
                'custom_data' => ['event_source' => 'crm', 'lead_event_source' => (string) config('app.name'), 'value' => (float) $lead->deal_value, 'currency' => $lead->deal_currency ?: CurrencySetting::baseFor($c->user_id)],
            ]]]);
            AdLead::whereKey($lead->id)->update(['conversion_attempts' => $lead->conversion_attempts + 1, 'conversion_status' => $res->successful() ? 'sent' : 'failed',
                'conversion_error' => $res->successful() ? null : mb_substr((string) $res->json('error.message', 'HTTP ' . $res->status()), 0, 300), 'conversion_sent_at' => $res->successful() ? now() : null]);
            $ok += (int) $res->successful();
        }

        return $ok;
    }

    /** The file Google Ads imports (Tools > Conversions > Uploads); clicks older than 90 days are refused there. */
    public function googleCsv(int $userId, string $conversionName = 'CRM sale'): string
    {
        $name = str_replace([',', '"', "\n", "\r"], ' ', ltrim(trim($conversionName), "=+-@ \t")) ?: 'CRM sale';
        $rows = ['Google Click ID,Conversion Name,Conversion Time,Conversion Value,Conversion Currency'];
        foreach ($this->won($userId, 'google')->whereNotNull('click_id')->where('deals.closed_at', '>=', now()->subDays(90))->get() as $lead) {
            if (!preg_match('/^[A-Za-z0-9_\-]+$/', $lead->click_id) || str_starts_with($lead->click_id, '-')) {
                continue;
            }
            $rows[] = implode(',', [$lead->click_id, $name, \Illuminate\Support\Carbon::parse($lead->won_at)->format('Y-m-d H:i:sP'), number_format((float) $lead->deal_value, 2, '.', ''), $lead->deal_currency ?: CurrencySetting::baseFor($userId)]);
        }

        return implode("\n", $rows) . "\n";
    }
}
