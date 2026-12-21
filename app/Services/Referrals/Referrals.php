<?php

namespace App\Services\Referrals;

use App\Models\Chat;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Referral;
use App\Models\ReferralSetting;
use App\Models\User;
use App\Notifications\AutomationNotice;
use App\Services\Contacts\ContactDuplicates;
use App\Services\Copilot\ChatSender;
use App\Services\Forms\ContactFormFields;
use App\Services\Pipeline\SalesPipeline;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Referral program: each customer gets a personal link; a friend who leaves their data becomes a contact and a deal
 * (source "referral"); when that deal is won the referral qualifies and the reward is computed. The team pays it by hand
 * and marks it rewarded. Nobody is messaged automatically: the friend never gave consent to the business.
 */
class Referrals
{
    public const MAX_PER_CODE_PER_DAY = 20;

    public function codeFor(User $owner, Contact $contact): string
    {
        abort_unless((int) $contact->user_id === (int) $owner->id, 404);
        abort_unless(ReferralSetting::for($owner->id)->enabled, 422, __('Turn on the referral program first.'));
        $row = DB::table('referral_codes')->where('user_id', $owner->id)->where('contact_id', $contact->id)->first();
        if ($row) {
            return $row->code;
        }
        do {
            $code = Str::lower(Str::random(8));
        } while (DB::table('referral_codes')->where('code', $code)->exists());
        DB::table('referral_codes')->insert(['user_id' => $owner->id, 'contact_id' => $contact->id, 'code' => $code, 'created_at' => now(), 'updated_at' => now()]);

        return $code;
    }

    public function url(string $code): string
    {
        return route('referral.show', $code);
    }

    /** Sends the personal link in the referrer's latest conversation. @return string|null the reason it was not sent */
    public function send(User $owner, Contact $contact, string $url, ?int $by = null): ?string
    {
        $chat = Chat::where('user_id', $owner->id)->where('contact_id', $contact->id)->orderByDesc('last_message_at')->first();
        if (!$chat) {
            return __('The customer has no conversation to send it to.');
        }
        $r = app(ChatSender::class)->send($chat, __('Refer a friend with your personal link: :u', ['u' => $url]), 'referral', $by);

        return is_string($r) ? $r : null;
    }

    /** @return array{setting:ReferralSetting,referrer:Contact} */
    public function resolve(string $code): array
    {
        $row = preg_match('/^[a-z0-9]{8}$/', $code) ? DB::table('referral_codes')->where('code', $code)->first() : null;
        abort_unless($row, 404);
        $setting = ReferralSetting::for((int) $row->user_id);
        abort_unless($setting->enabled, 404);

        return ['setting' => $setting, 'referrer' => Contact::where('user_id', $row->user_id)->findOrFail($row->contact_id)];
    }

    /** A friend leaves their data. Anyone already in the records, or the referrer themselves, is refused with one generic message. */
    public function submit(string $code, string $name, string $phone): Referral
    {
        ['setting' => $s, 'referrer' => $referrer] = $this->resolve($code);
        $uid = (int) $s->user_id;
        $generic = __('This person is already in our records.');
        $digits = ContactFormFields::normalizePhone($phone);
        $key = $digits ? ContactDuplicates::phoneKey($digits) : null;
        abort_if(!$digits || !$key, 422, __('Invalid phone number.'));
        abort_if(Referral::where('user_id', $uid)->where('referrer_contact_id', $referrer->id)->where('created_at', '>=', now()->subDay())->count() >= self::MAX_PER_CODE_PER_DAY, 429);
        abort_if(ContactDuplicates::phoneKey($referrer->contact) === $key, 422, $generic);
        abort_if(Contact::where('user_id', $uid)->get(['id', 'contact'])->contains(fn ($c) => ContactDuplicates::phoneKey($c->contact) === $key), 422, $generic);

        $owner = User::findOrFail($uid);

        return DB::transaction(function () use ($uid, $owner, $referrer, $name, $digits) {
            $contact = Contact::create(['user_id' => $uid, 'contact' => $digits, 'name' => mb_substr($name, 0, 120), 'status' => 'ativo']);
            $pipe = app(SalesPipeline::class);
            $deal = $pipe->open($pipe->defaultFor($owner), ['title' => __('Referral from :n', ['n' => $referrer->name]) . ' · ' . $contact->name, 'contact_id' => $contact->id, 'source' => 'referral']);
            $r = Referral::create(['user_id' => $uid, 'referrer_contact_id' => $referrer->id, 'referred_contact_id' => $contact->id, 'deal_id' => $deal->id, 'status' => 'new']);
            $owner->notify(new AutomationNotice(__('New referral from :a: :b', ['a' => $referrer->name, 'b' => $contact->name]), route('salesops.index', 'referrals')));

            return $r;
        });
    }

    /** A won deal of a referred person qualifies the referral and fixes the reward. */
    public function onDealWon(Deal $deal): void
    {
        $r = Referral::where('user_id', $deal->user_id)->where('referred_contact_id', $deal->contact_id)->where('status', 'new')->first();
        if (!$r) {
            return;
        }
        $s = ReferralSetting::for((int) $deal->user_id);
        $amount = $s->reward_type === 'fixed' ? $s->reward_value : ($s->reward_type === 'percent' ? round((float) $deal->value * $s->reward_value / 100, 2) : null);
        $r->update(['status' => 'qualified', 'deal_id' => $r->deal_id ?: $deal->id, 'qualified_at' => now(), 'reward_amount' => $amount, 'reward_text' => $s->reward_type === 'text' ? $s->reward_text : null]);
        $name = Contact::find($r->referrer_contact_id)?->name;
        User::find($deal->user_id)?->notify(new AutomationNotice(__('Referral qualified: :n earns a reward', ['n' => $name]), route('salesops.index', 'referrals')));
    }

    public function setStatus(Referral $r, string $status): Referral
    {
        abort_unless(in_array($status, ['rewarded', 'rejected'], true), 422);
        abort_if($status === 'rewarded' && $r->status !== 'qualified', 422, __('Only a qualified referral can be marked as rewarded.'));
        abort_if($r->status === 'rewarded', 422, __('Already rewarded.'));
        $r->update(['status' => $status, 'rewarded_at' => $status === 'rewarded' ? now() : null]);

        return $r->fresh();
    }

    /** @return list<array> referrers ranked by qualified referrals */
    public function ranking(int $uid): array
    {
        $rows = Referral::where('user_id', $uid)->whereIn('status', ['new', 'qualified', 'rewarded'])->get()->groupBy('referrer_contact_id');
        $names = Contact::where('user_id', $uid)->whereIn('id', $rows->keys())->pluck('name', 'id');

        return $rows->map(fn ($g, $id) => ['contact_id' => (int) $id, 'name' => $names[$id] ?? '', 'referrals' => $g->count(), 'qualified' => $g->whereIn('status', ['qualified', 'rewarded'])->count(),
            'reward_total' => round((float) $g->whereIn('status', ['qualified', 'rewarded'])->sum('reward_amount'), 2), 'reward_pending' => round((float) $g->where('status', 'qualified')->sum('reward_amount'), 2)])
            ->sortByDesc(fn ($x) => [$x['qualified'], $x['referrals']])->values()->all();
    }
}
