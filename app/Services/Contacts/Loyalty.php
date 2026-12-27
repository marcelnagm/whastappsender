<?php

namespace App\Services\Contacts;

use App\Models\Contact;
use App\Models\Deal;
use App\Models\LoyaltyEntry;
use App\Models\LoyaltySetting;
use Illuminate\Support\Facades\DB;

/** Loyalty points: earned when a deal is won, taken back if it is reopened, redeemed by the team. */
class Loyalty
{
    public function settings(int $userId): LoyaltySetting
    {
        return LoyaltySetting::where('user_id', $userId)->first() ?? new LoyaltySetting(['user_id' => $userId, 'enabled' => false, 'points_per_unit' => 1]);
    }

    public function update(int $userId, array $input): LoyaltySetting
    {
        $d = validator($input, ['enabled' => 'sometimes|boolean', 'points_per_unit' => 'sometimes|numeric|min:0|max:1000', 'reward' => 'nullable|string|max:200'])->validate();
        $s = $this->settings($userId)->fill($d);
        $s->save();

        return $s;
    }

    public function syncDeal(Deal $deal): void
    {
        $have = (int) LoyaltyEntry::where('deal_id', $deal->id)->sum('points');
        $s = $this->settings((int) $deal->user_id);
        $want = 0;
        if ($deal->status === 'won' && $deal->contact_id) {
            $want = $have ?: ($s->enabled ? (int) floor((float) $deal->value * $s->points_per_unit) : 0);
        }
        $contact = $deal->contact_id ?: LoyaltyEntry::where('deal_id', $deal->id)->value('contact_id');
        if ($want !== $have && $contact) {
            LoyaltyEntry::create(['user_id' => $deal->user_id, 'contact_id' => $contact, 'deal_id' => $deal->id, 'points' => $want - $have, 'reason' => 'deal']);
        }
    }

    public function redeem(int $userId, string $contact, int $points, ?string $reason, ?int $by): int
    {
        abort_if($points < 1, 422, __('Enter how many points to redeem.'));
        $c = ContactLookup::find($userId, $contact);

        return DB::transaction(function () use ($userId, $c, $points, $reason, $by) {
            Contact::whereKey($c->id)->lockForUpdate()->first(); // one redemption at a time per person
            $balance = (int) LoyaltyEntry::where('user_id', $userId)->where('contact_id', $c->id)->sum('points');
            abort_if($points > $balance, 422, __('Not enough points.'));
            LoyaltyEntry::create(['user_id' => $userId, 'contact_id' => $c->id, 'points' => -$points, 'reason' => mb_substr((string) $reason, 0, 160) ?: 'redeem', 'created_by' => $by]);

            return $balance - $points;
        });
    }

    public function report(int $userId): array
    {
        $rows = LoyaltyEntry::where('user_id', $userId)->selectRaw('contact_id, sum(points) as points')->groupBy('contact_id')->orderByDesc('points')->limit(100)->get();
        $names = Contact::whereIn('id', $rows->pluck('contact_id'))->pluck('name', 'id');
        $s = $this->settings($userId);

        return ['settings' => ['enabled' => (bool) $s->enabled, 'points_per_unit' => $s->points_per_unit, 'reward' => $s->reward],
            'balances' => $rows->map(fn ($r) => ['contact_id' => $r->contact_id, 'contact' => $names[$r->contact_id] ?? null, 'points' => (int) $r->points])->all()];
    }
}
