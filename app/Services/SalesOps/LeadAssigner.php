<?php

namespace App\Services\SalesOps;

use App\Models\AssignmentRule;
use App\Models\Chat;
use App\Models\ChatMessage;
use App\Models\Deal;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Automatic owner for new conversations and deals: first matching rule, round-robin or least-loaded among its agents. */
class LeadAssigner
{
    /** @return \Illuminate\Support\Collection<int,AssignmentRule> */
    public function rules(int $ownerId)
    {
        return AssignmentRule::where('user_id', $ownerId)->where('active', true)->orderBy('priority')->orderBy('id')->get();
    }

    public function matches(AssignmentRule $r, ?string $channel, ?string $contact, ?string $source): bool
    {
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
            if ($this->matches($rule, $channel, $contact, null) && ($id = $this->pick($rule))) {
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
            if ($this->matches($rule, null, $deal->contact?->contact, $deal->source) && ($id = $this->pick($rule))) {
                $deal->assigned_to = $id;
                $deal->save();

                return $id;
            }
        }

        return null;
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
