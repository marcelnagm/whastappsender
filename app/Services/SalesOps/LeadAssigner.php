<?php

namespace App\Services\SalesOps;

use App\Models\AssignmentRule;
use App\Models\Chat;
use App\Models\ChatMessage;
use App\Models\Contact;
use App\Models\ContactSegment;
use App\Models\Deal;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Automatic owner for new conversations and deals: first matching rule, round-robin or least-loaded among its agents. */
class LeadAssigner
{
    /** @return \Illuminate\Support\Collection<int,AssignmentRule> */
    public function rules(int $ownerId)
    {
        return AssignmentRule::where('user_id', $ownerId)->where('active', true)->orderBy('priority')->orderBy('id')->get();
    }

    private static function norm(mixed $v): string
    {
        return mb_strtolower(trim(Str::ascii((string) $v)));
    }

    /** Territory of the rule: regions (a contact field), segment and, for deals, a value range; all that are set must hold. */
    public function inTerritory(AssignmentRule $r, ?Contact $contact, ?float $value, bool $isDeal): bool
    {
        if ($r->match_regions) {
            $have = $contact ? self::norm(((array) $contact->custom)[$r->region_field ?: 'state'] ?? '') : '';
            if ($have === '' || !in_array($have, array_map([self::class, 'norm'], (array) $r->match_regions), true)) {
                return false;
            }
        }
        if ($r->match_segment_id) {
            $seg = ContactSegment::where('user_id', $r->user_id)->find($r->match_segment_id);
            if (!$contact || !$seg || !app(\App\Services\Contacts\ContactFilter::class)->query((int) $r->user_id, (array) $seg->filters)->whereKey($contact->id)->exists()) {
                return false;
            }
        }
        if ($r->match_min_value !== null || $r->match_max_value !== null) {
            if (!$isDeal || $value === null || ($r->match_min_value !== null && $value < (float) $r->match_min_value) || ($r->match_max_value !== null && $value > (float) $r->match_max_value)) {
                return false;
            }
        }

        return true;
    }

    public function matches(AssignmentRule $r, ?string $channel, ?string $contact, ?string $source, ?Contact $contactModel = null, ?float $value = null, bool $isDeal = false): bool
    {
        if (!$this->inTerritory($r, $contactModel, $value, $isDeal)) {
            return false;
        }
        if ($r->match_channel && $r->match_channel !== $channel) {
            return false;
        }
        if ($r->match_prefix && !str_starts_with(preg_replace('/\D/', '', (string) $contact), preg_replace('/\D/', '', $r->match_prefix))) {
            return false;
        }
        if ($r->match_source && mb_strtolower($r->match_source) !== mb_strtolower((string) $source)) {
            return false;
        }

        return true;
    }

    /** Active people of the account (owner included) that the rule lists. @return int[] */
    public function agents(AssignmentRule $r): array
    {
        $valid = User::where(fn ($q) => $q->where('id', $r->user_id)->orWhere(fn ($m) => $m->where('parent_user_id', $r->user_id)->where('active', true)))
            ->whereIn('id', (array) $r->agents)->orderBy('id')->pluck('id')->all();

        return $valid;
    }

    public function pick(AssignmentRule $r, array $exclude = []): ?int
    {
        $agents = array_values(array_diff($this->agents($r), $exclude));
        if (!$agents) {
            return null;
        }
        if ($r->strategy === 'least_loaded') {
            $load = Chat::where('user_id', $r->user_id)->where('archived', false)->whereIn('assigned_to', $agents)->select('assigned_to', DB::raw('count(*) c'))->groupBy('assigned_to')->pluck('c', 'assigned_to');
            usort($agents, fn ($a, $b) => [(int) ($load[$a] ?? 0), $a] <=> [(int) ($load[$b] ?? 0), $b]);

            return $agents[0];
        }
        $i = (int) $r->pointer % count($agents);
        $r->update(['pointer' => (int) $r->pointer + 1]);

        return $agents[$i];
    }

    /** Sets assigned_to on the (unsaved) chat; the caller saves. Returns the user id or null. */
    public function assignChat(Chat $chat): ?int
    {
        if ($chat->assigned_to || !$chat->user_id) {
            return null;
        }
        $channel = $chat->instance?->channelKey();
        $contact = $chat->contact?->contact ?? $chat->phone ?? $chat->remote_jid;
        foreach ($this->rules((int) $chat->user_id) as $rule) {
            if ($this->matches($rule, $channel, $contact, null, $chat->contact) && ($id = $this->pick($rule))) {
                $chat->assigned_to = $id;
                $chat->assigned_at = now();

                return $id;
            }
        }

        return null;
    }

    public function assignDeal(Deal $deal): ?int
    {
        if ($deal->assigned_to) {
            return null;
        }
        foreach ($this->rules((int) $deal->user_id) as $rule) {
            if ($this->matches($rule, null, $deal->contact?->contact, $deal->source, $deal->contact, (float) $deal->value, true) && ($id = $this->pick($rule))) {
                $deal->assigned_to = $id;
                $deal->save();

                return $id;
            }
        }

        return null;
    }

    /** First matching rule of a contact (channel WhatsApp), without moving any pointer. */
    private function ruleFor(Contact $c, $rules, ?float $value = null, bool $isDeal = false): ?AssignmentRule
    {
        foreach ($rules as $r) {
            if ($this->matches($r, 'whatsapp', $c->contact, null, $c, $value, $isDeal)) {
                return $r;
            }
        }

        return null;
    }

    /** What each rule (territory) covers today: contacts, open deals and their value, and the contacts no rule covers. */
    public function coverage(int $ownerId): array
    {
        $rules = $this->rules($ownerId);
        $rows = $rules->mapWithKeys(fn ($r) => [$r->id => ['rule_id' => $r->id, 'name' => $r->name, 'contacts' => 0, 'open_deals' => 0, 'open_value' => 0.0, 'unassigned_deals' => 0]])->all();
        $uncovered = 0;
        $total = 0;
        Contact::where('user_id', $ownerId)->where('status', 'ativo')->orderBy('id')->limit(50000)->get()->each(function (Contact $c) use ($rules, &$rows, &$uncovered, &$total, $ownerId) {
            $total++;
            $r = $this->ruleFor($c, $rules);
            $r ? $rows[$r->id]['contacts']++ : $uncovered++;
        });
        Deal::where('user_id', $ownerId)->where('status', 'open')->with('contact')->limit(20000)->get()->each(function (Deal $d) use ($rules, &$rows) {
            foreach ($rules as $r) {
                if ($d->contact && $this->matches($r, null, $d->contact->contact, $d->source, $d->contact, (float) $d->value, true)) {
                    $rows[$r->id]['open_deals']++;
                    $rows[$r->id]['open_value'] = round($rows[$r->id]['open_value'] + (float) $d->value, 2);
                    $d->assigned_to ?: $rows[$r->id]['unassigned_deals']++;
                    break;
                }
            }
        });

        return ['territories' => array_values($rows), 'contacts_total' => $total, 'contacts_uncovered' => $uncovered];
    }

    /** Hands the open deals nobody owns to the people of the matching rule. @return int deals assigned */
    public function assignOpenDeals(int $ownerId): int
    {
        $n = 0;
        Deal::where('user_id', $ownerId)->where('status', 'open')->whereNull('assigned_to')->with('contact')->orderBy('id')->limit(500)->get()->each(function (Deal $d) use (&$n) {
            $this->assignDeal($d) && $n++;
        });

        return $n;
    }

    /** Conversations nobody answered within the rule's fallback time go to the next person. @return int moved */
    public function reassignStale(?int $ownerId = null): int
    {
        $moved = 0;
        $rules = AssignmentRule::where('active', true)->whereNotNull('fallback_hours')->when($ownerId, fn ($q) => $q->where('user_id', $ownerId))->get();
        foreach ($rules as $rule) {
            $chats = Chat::where('user_id', $rule->user_id)->where('archived', false)->whereIn('assigned_to', (array) $rule->agents)
                ->where('assigned_at', '<', now()->subHours((int) $rule->fallback_hours))->where('last_message_from_me', false)->limit(200)->get();
            foreach ($chats as $chat) {
                $answered = ChatMessage::where('chat_id', $chat->id)->where('from_me', true)->where('created_at', '>=', $chat->assigned_at)->exists();
                $next = $answered ? null : $this->pick($rule, [(int) $chat->assigned_to]);
                if ($next) {
                    $chat->update(['assigned_to' => $next, 'assigned_at' => now()]);
                    $moved++;
                }
            }
        }

        return $moved;
    }
}
