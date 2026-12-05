<?php

namespace App\Services\Copilot;

use App\Models\Chat;
use App\Models\ChatMessage;
use App\Models\ChatQa;
use App\Models\Deal;
use App\Models\User;
use App\Services\Chat\ChatAssignment;

/**
 * Who should take a conversation: a ranking of the team by three transparent signals. Familiarity (the person already answered this customer, or
 * owns a deal with them), current load (fewer open conversations is better) and quality (average AI score of their conversations in the last 30
 * days, when there are any). Every point comes with its reason. It only suggests; applying it is an explicit call and uses the normal assignment.
 */
class SmartAssign
{
    public function __construct(private ChatAssignment $team)
    {
    }

    /** @return array<int,array{user_id:int,name:string,score:int,open_chats:int,reasons:array<int,string>}> best first */
    public function suggest(Chat $chat, User $owner): array
    {
        $people = $this->team->people($owner);
        $open = Chat::where('user_id', $owner->id)->where('archived', false)->whereNull('closed_at')->whereIn('assigned_to', $people->pluck('id'))->selectRaw('assigned_to, count(*) as n')->groupBy('assigned_to')->pluck('n', 'assigned_to');
        $max = max(1, (int) $open->max());
        $answered = ChatMessage::where('chat_id', $chat->id)->where('from_me', true)->whereIn('sent_by', $people->pluck('id'))->selectRaw('sent_by, count(*) as n')->groupBy('sent_by')->pluck('n', 'sent_by');
        $deals = $chat->contact_id ? Deal::where('user_id', $owner->id)->where('contact_id', $chat->contact_id)->whereNotNull('assigned_to')->selectRaw('assigned_to, count(*) as n')->groupBy('assigned_to')->pluck('n', 'assigned_to') : collect();
        $quality = ChatQa::where('user_id', $owner->id)->where('updated_at', '>=', now()->subDays(30))->selectRaw('agent_id, avg(score) as s')->groupBy('agent_id')->pluck('s', 'agent_id');

        $rows = $people->map(function (User $u) use ($open, $max, $answered, $deals, $quality, $chat) {
            $score = 0;
            $why = [];
            if ($chat->assigned_to === $u->id) {
                $why[] = __('Already has the conversation');
            }
            if (($answered[$u->id] ?? 0) > 0) {
                $score += 30;
                $why[] = __('Already answered this customer');
            }
            if (($deals[$u->id] ?? 0) > 0) {
                $score += 25;
                $why[] = __('Owns a deal with this customer');
            }
            $n = (int) ($open[$u->id] ?? 0);
            $score += (int) round(30 * (1 - $n / ($max + 1)));
            $why[] = __(':n open conversations', ['n' => $n]);
            if (isset($quality[$u->id])) {
                $score += (int) round(15 * ((float) $quality[$u->id] / 5));
                $why[] = __('Quality :s of 5', ['s' => round((float) $quality[$u->id], 1)]);
            }

            return ['user_id' => $u->id, 'name' => $u->name, 'score' => $score, 'open_chats' => $n, 'reasons' => $why];
        })->all();
        usort($rows, fn ($a, $b) => [$b['score'], $a['open_chats'], $a['user_id']] <=> [$a['score'], $b['open_chats'], $b['user_id']]);

        return $rows;
    }

    /** Assigns to the best person (or to $userId when given). @return array{assigned_to:int,name:string} */
    public function apply(Chat $chat, User $owner, ?int $userId = null): array
    {
        $rank = $this->suggest($chat, $owner);
        $pick = $userId ? collect($rank)->firstWhere('user_id', $userId) : ($rank[0] ?? null);
        abort_if(!$pick, 422, __('This person is not part of the team.'));
        $this->team->assign($chat, $pick['user_id']);

        return ['assigned_to' => $pick['user_id'], 'name' => $pick['name']];
    }
}
