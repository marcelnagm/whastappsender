<?php

namespace App\Services\Analytics;

use App\Models\ChatMessage;
use App\Models\User;

/**
 * How the service is doing, in numbers anyone can read: of the conversations that started in the period, how many were answered, how fast
 * (median and the slowest 10%), at what time of day customers wait longest and how many messages a conversation takes, overall and per person.
 * The wait is the time from the customer's first message in the period to the first reply of the team.
 */
class ServiceQuality
{
    public const MAX_MESSAGES = 50000;

    public function report(int $userId, ?int $days = null, ?\Carbon\Carbon $until = null): array
    {
        $days = Period::days($days, 30);
        $since = Period::since($days, 30, $until);
        $msgs = ChatMessage::where('user_id', $userId)->where('created_at', '>=', $since)->when($until, fn ($q) => $q->where('created_at', '<=', $until))->orderBy('id')->limit(self::MAX_MESSAGES)->get(['chat_id', 'from_me', 'created_at'])->groupBy('chat_id');
        $assigned = \App\Models\Chat::whereIn('id', $msgs->keys())->pluck('assigned_to', 'id');
        $waits = [];
        $hour = [];
        $person = [];
        $chats = 0;
        $answered = 0;
        $out = 0;
        foreach ($msgs as $cid => $g) {
            $first = $g->first(fn ($m) => !$m->from_me);
            if (!$first) {
                continue;
            }
            $chats++;
            $who = (int) ($assigned[$cid] ?? 0);
            $reply = $g->first(fn ($m) => $m->from_me && $m->created_at >= $first->created_at);
            $sent = $g->where('from_me', true)->count();
            $out += $sent;
            $person[$who]['chats'] = ($person[$who]['chats'] ?? 0) + 1;
            $person[$who]['out'] = ($person[$who]['out'] ?? 0) + $sent;
            $h = (int) $first->created_at->format('G');
            $hour[$h]['chats'] = ($hour[$h]['chats'] ?? 0) + 1;
            if ($reply) {
                $answered++;
                $w = max(0, (int) $first->created_at->diffInSeconds($reply->created_at, true) / 60);
                $waits[] = $w;
                $hour[$h]['waits'][] = $w;
                $person[$who]['answered'] = ($person[$who]['answered'] ?? 0) + 1;
                $person[$who]['waits'][] = $w;
            }
        }
        $names = User::whereIn('id', array_filter(array_keys($person)))->pluck('name', 'id');
        $by_hour = [];
        for ($h = 0; $h < 24; $h++) {
            $by_hour[] = ['hour' => $h, 'chats' => $hour[$h]['chats'] ?? 0, 'median_minutes' => $this->pct($hour[$h]['waits'] ?? [], 50)];
        }
        $by_person = [];
        foreach ($person as $id => $p) {
            $by_person[] = ['member_id' => $id ?: null, 'name' => $id ? ($names[$id] ?? '#' . $id) : null, 'chats' => $p['chats'], 'answered' => $p['answered'] ?? 0,
                'median_minutes' => $this->pct($p['waits'] ?? [], 50), 'messages_per_chat' => round($p['out'] / $p['chats'], 1)];
        }
        usort($by_person, fn ($a, $b) => [$b['chats'], $a['member_id']] <=> [$a['chats'], $b['member_id']]);
        $slow = collect($by_hour)->filter(fn ($r) => $r['median_minutes'] !== null && $r['chats'] >= 3)->sortByDesc('median_minutes')->first();

        return ['days' => $days, 'chats' => $chats, 'answered' => $answered, 'unanswered' => $chats - $answered, 'answered_pct' => $chats ? round($answered / $chats * 100, 1) : null,
            'median_minutes' => $this->pct($waits, 50), 'p90_minutes' => $this->pct($waits, 90), 'messages_per_chat' => $chats ? round($out / $chats, 1) : null,
            'slowest_hour' => $slow['hour'] ?? null, 'by_hour' => $by_hour, 'by_person' => $by_person];
    }

    private function pct(array $v, int $p): ?float
    {
        if (!$v) {
            return null;
        }
        sort($v);

        return round($v[(int) max(0, ceil(count($v) * $p / 100) - 1)], 1);
    }
}
