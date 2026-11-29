<?php

namespace App\Services\Copilot;

use App\Models\ChatMessage;
use App\Models\Contact;
use App\Models\PrivacySetting;
use App\Services\Contacts\ContactPrivacy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Active privacy: keeps data only as long as the account decided. Old message texts and media are wiped (the conversation and its dates
 * stay for statistics) and contacts that were inactive for long, with no open deal and no active subscription, are anonymised with the
 * same routine as a data-subject erasure. Always has a dry run.
 */
class RetentionRunner
{
    /** @return array{messages:int,contacts:int} */
    public function run(PrivacySetting $cfg, bool $dryRun = false): array
    {
        $r = ['messages' => 0, 'contacts' => 0];
        $uid = (int) $cfg->user_id;

        if ($cfg->message_retention_months) {
            $q = ChatMessage::where('user_id', $uid)->where('message_timestamp', '<', now()->subMonths($cfg->message_retention_months))->where(fn ($w) => $w->whereNotNull('body')->orWhereNotNull('media_path'));
            if ($dryRun) {
                $r['messages'] = $q->count();
            } else {
                (clone $q)->whereNotNull('media_path')->pluck('media_path')->each(function ($p) {
                    try {
                        Storage::delete($p);
                    } catch (\Throwable $e) {
                    }
                });
                $r['messages'] = $q->toBase()->update(['body' => null, 'media_path' => null, 'file_name' => null, 'quoted_preview' => null, 'reactions' => null]);
            }
        }

        if ($cfg->inactive_contact_months) {
            $cut = now()->subMonths($cfg->inactive_contact_months);
            $contacts = Contact::where('user_id', $uid)->where(fn ($q) => $q->whereNull('deactivated_reason')->orWhere('deactivated_reason', '!=', ContactPrivacy::ERASED))
                ->where('created_at', '<', $cut)
                ->whereNotExists(fn ($e) => $e->select(DB::raw(1))->from('deals')->whereColumn('deals.contact_id', 'contacts.id')->where(fn ($w) => $w->where('deals.status', 'open')->orWhere(fn ($x) => $x->where('deals.status', 'won')->whereNotNull('deals.billing_cycle')->whereNull('deals.churned_at'))))
                ->whereNotExists(fn ($e) => $e->select(DB::raw(1))->from('chats')->join('chat_messages', 'chat_messages.chat_id', '=', 'chats.id')->whereColumn('chats.contact_id', 'contacts.id')->where('chat_messages.message_timestamp', '>=', $cut))
                ->limit(500)->get();
            foreach ($contacts as $c) {
                if (!$dryRun) {
                    app(ContactPrivacy::class)->erase($c);
                }
                $r['contacts']++;
            }
        }

        return $r;
    }

    public function runAll(bool $dryRun = false): array
    {
        $t = ['messages' => 0, 'contacts' => 0];
        foreach (PrivacySetting::where(fn ($q) => $q->whereNotNull('message_retention_months')->orWhereNotNull('inactive_contact_months'))->get() as $cfg) {
            foreach ($this->run($cfg, $dryRun) as $k => $v) {
                $t[$k] += $v;
            }
        }

        return $t;
    }
}
