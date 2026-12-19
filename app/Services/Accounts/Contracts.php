<?php

namespace App\Services\Accounts;

use App\Models\Contract;
use App\Models\Deal;
use App\Models\User;
use App\Notifications\AutomationNotice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Contract from a deal, online signature (name + consent, with a hash of what was shown) and renewal with annual adjustment. */
class Contracts
{
    public const DEFAULT_BODY = "CONTRACT No. {{number}}\n\nCustomer: {{customer}}\nSupplier: {{company}}\n\nObject: {{title}}\nItems:\n{{items}}\n\nTotal: {{total}}\nTerm: {{start}} to {{end}} ({{months}} months).\nAdjustment at each renewal: {{adjustment}}%.\n\nBy signing online the customer accepts these terms.";

    public function createFromDeal(User $owner, Deal $deal, array $d = [], ?User $actor = null): Contract
    {
        abort_if((int) $deal->user_id !== (int) $owner->id, 404);
        $months = max(1, min(120, (int) ($d['term_months'] ?? 12)));
        $start = !empty($d['starts_on']) ? \Carbon\Carbon::parse($d['starts_on']) : now();
        $total = isset($d['total']) ? (float) $d['total'] : (float) $deal->value;
        $items = $deal->items()->get()->map(fn ($i) => '- ' . $i->name . ' x' . rtrim(rtrim(number_format((float) $i->quantity, 2, '.', ''), '0'), '.'))->implode("\n") ?: '-';

        return DB::transaction(function () use ($owner, $deal, $d, $months, $start, $total, $items, $actor) {
            $number = 1 + (int) Contract::where('user_id', $owner->id)->lockForUpdate()->max('number');
            $adj = max(0, min(100, (float) ($d['adjustment_pct'] ?? 0)));
            $end = $start->copy()->addMonths($months)->subDay();
            $body = $d['body'] ?? strtr(self::DEFAULT_BODY, [
                '{{number}}' => $number, '{{customer}}' => $deal->contact?->name ?: '-', '{{company}}' => $owner->name, '{{title}}' => $deal->title,
                '{{items}}' => $items, '{{total}}' => number_format($total, 2, ',', '.'), '{{start}}' => $start->format('d/m/Y'), '{{end}}' => $end->format('d/m/Y'),
                '{{months}}' => $months, '{{adjustment}}' => $adj,
            ]);

            return Contract::create([
                'user_id' => $owner->id, 'deal_id' => $deal->id, 'contact_id' => $deal->contact_id, 'number' => $number, 'token' => Str::lower(Str::random(40)),
                'title' => mb_substr((string) ($d['title'] ?? $deal->title), 0, 200), 'body' => $body, 'total' => $total, 'starts_on' => $start->toDateString(),
                'ends_on' => $end->toDateString(), 'term_months' => $months, 'auto_renew' => (bool) ($d['auto_renew'] ?? false), 'adjustment_pct' => $adj,
                'notice_days' => max(0, min(365, (int) ($d['notice_days'] ?? 30))), 'status' => 'draft', 'created_by' => $actor?->id ?? $owner->id,
            ]);
        });
    }

    public function url(Contract $c): string
    {
        return url('/c/' . $c->token);
    }

    public function send(Contract $c): Contract
    {
        abort_if(!in_array($c->status, ['draft', 'sent'], true), 422, __('This contract can no longer be sent.'));
        $c->update(['status' => 'sent', 'sent_at' => now()]);

        return $c;
    }

    public function hashOf(Contract $c): string
    {
        return hash('sha256', $c->body . '|' . number_format((float) $c->total, 2, '.', '') . '|' . $c->starts_on?->toDateString() . '|' . $c->ends_on?->toDateString());
    }

    public function sign(Contract $c, string $name, string $ip): Contract
    {
        abort_if($c->status !== 'sent', 422, __('This contract is not open for signature.'));
        $c->update(['status' => 'signed', 'signed_name' => mb_substr(trim($name), 0, 120), 'signed_ip' => $ip, 'signed_hash' => $this->hashOf($c), 'signed_at' => now()]);
        $this->notify($c, __('Contract #:n was signed', ['n' => $c->number]));
        $this->emit('contract.signed', $c);

        return $c;
    }

    public function decline(Contract $c, string $ip): Contract
    {
        abort_if($c->status !== 'sent', 422, __('This contract is not open for signature.'));
        $c->update(['status' => 'declined', 'signed_ip' => $ip]);
        $this->notify($c, __('Contract #:n was declined', ['n' => $c->number]));
        $this->emit('contract.declined', $c);

        return $c;
    }

    public function cancel(Contract $c): Contract
    {
        abort_if($c->status === 'cancelled', 422, __('This contract is already cancelled.'));
        $c->update(['status' => 'cancelled']);

        return $c;
    }

    public function intact(Contract $c): bool
    {
        return $c->signed_hash !== null && hash_equals($c->signed_hash, $this->hashOf($c));
    }

    /** Daily: warn before the end, renew the automatic ones with the adjustment, expire the others. @return array{notified:int,renewed:int,expired:int} */
    public function renewals(): array
    {
        $out = ['notified' => 0, 'renewed' => 0, 'expired' => 0];
        foreach (Contract::where('status', 'signed')->whereNotNull('ends_on')->get() as $c) {
            if ($c->ends_on->lt(today())) {
                if ($c->auto_renew) {
                    $total = round((float) $c->total * (1 + (float) $c->adjustment_pct / 100), 2);
                    $c->update(['starts_on' => $c->ends_on->copy()->addDay(), 'ends_on' => $c->ends_on->copy()->addMonths($c->term_months), 'total' => $total, 'renewals' => $c->renewals + 1, 'notified_at' => null]);
                    $this->notify($c, __('Contract #:n was renewed', ['n' => $c->number]));
                    $out['renewed']++;
                } else {
                    $c->update(['status' => 'expired']);
                    $out['expired']++;
                }
            } elseif (!$c->notified_at && $c->ends_on->lte(today()->addDays($c->notice_days))) {
                $c->update(['notified_at' => now()]);
                $this->notify($c, __('Contract #:n ends on :date', ['n' => $c->number, 'date' => $c->ends_on->format('d/m/Y')]));
                $out['notified']++;
            }
        }

        return $out;
    }

    private function emit(string $event, Contract $c): void
    {
        app(\App\Services\Webhooks\OutboundWebhooks::class)->emit($event, (int) $c->user_id, ['extra' => ['contract' => ['id' => $c->id, 'number' => $c->number, 'title' => $c->title, 'status' => $c->status, 'total' => (float) ($c->total ?? 0)]]]);
    }

    private function notify(Contract $c, string $message): void
    {
        try {
            $deal = $c->deal_id ? Deal::find($c->deal_id) : null;
            User::find($deal?->assigned_to ?: $c->user_id)?->notify(new AutomationNotice($message . ' · ' . $c->title, url('/contracts/' . $c->id)));
        } catch (\Throwable $e) {
        }
    }
}
