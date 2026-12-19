<?php

namespace App\Services\Partners;

use App\Models\Contact;
use App\Models\Deal;
use App\Models\Partner;
use App\Models\PartnerRegistration;
use App\Models\User;
use App\Services\Pipeline\SalesPipeline;
use Illuminate\Support\Str;

/** Resellers: API key, deal registration with lead protection (default 90 days), and commissions on won deals. */
class Partners
{
    public const PROTECTION_DAYS = 90;

    public function create(int $ownerId, array $d): Partner
    {
        return Partner::create([
            'user_id' => $ownerId, 'name' => mb_substr((string) $d['name'], 0, 120), 'email' => $d['email'] ?? null,
            'commission_pct' => max(0, min(100, (float) ($d['commission_pct'] ?? 10))), 'active' => true, 'api_key' => 'pk_' . Str::lower(Str::random(40)),
        ]);
    }

    public function digits(?string $phone): string
    {
        return preg_replace('/\D/', '', (string) $phone);
    }

    /** Called with the partner's own key. A number the account already has, or another partner registered recently, becomes a "conflict". */
    public function register(Partner $partner, array $d): PartnerRegistration
    {
        $phone = $this->digits($d['phone'] ?? '');
        abort_if(strlen($phone) < 8 || strlen($phone) > 15, 422, __('Invalid phone number.'));

        $known = Contact::where('user_id', $partner->user_id)->where('contact', 'like', '%' . substr($phone, -9))->exists();
        $protected = PartnerRegistration::where('user_id', $partner->user_id)->where('status', 'approved')->where('protected_until', '>', now())
            ->where('phone', $phone)->where('partner_id', '!=', $partner->id)->exists();

        $reg = PartnerRegistration::create([
            'user_id' => $partner->user_id, 'partner_id' => $partner->id, 'name' => mb_substr((string) $d['name'], 0, 120), 'phone' => $phone,
            'company' => isset($d['company']) ? mb_substr((string) $d['company'], 0, 120) : null, 'notes' => $d['notes'] ?? null,
            'status' => ($known || $protected) ? 'conflict' : 'pending',
        ]);
        app(\App\Services\Webhooks\OutboundWebhooks::class)->emit('partner.registration', (int) $partner->user_id, ['extra' => ['registration' => ['id' => $reg->id, 'partner' => $partner->name, 'name' => $reg->name, 'phone' => $reg->phone, 'status' => $reg->status]]]);

        return $reg;
    }

    public function approve(User $owner, PartnerRegistration $r): PartnerRegistration
    {
        abort_if(!in_array($r->status, ['pending', 'conflict'], true), 422, __('This registration was already decided.'));
        $contact = Contact::firstOrCreate(['user_id' => $owner->id, 'contact' => $r->phone], ['name' => $r->name, 'status' => 'ativo']);
        $f = app(SalesPipeline::class);
        $deal = $f->open($f->defaultFor($owner), ['title' => $r->company ?: $r->name, 'contact_id' => $contact->id, 'source' => 'partner']);
        $deal->partner_id = $r->partner_id;
        $deal->save();
        $r->update(['status' => 'approved', 'deal_id' => $deal->id, 'protected_until' => now()->addDays(self::PROTECTION_DAYS)]);

        return $r;
    }

    public function reject(PartnerRegistration $r): PartnerRegistration
    {
        abort_if(!in_array($r->status, ['pending', 'conflict'], true), 422, __('This registration was already decided.'));
        $r->update(['status' => 'rejected']);

        return $r;
    }
}
