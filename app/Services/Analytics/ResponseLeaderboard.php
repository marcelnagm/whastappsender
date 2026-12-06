<?php

namespace App\Services\Analytics;

use App\Models\ChatMessage;
use App\Models\User;

/** Who answers fastest: for each customer message that opens a turn, the wait until the next reply, credited to whoever sent it (or the chat's assignee). */
class ResponseLeaderboard
{
    public function report(int $userId, ?int $days = null): array
    {
        $msgs = ChatMessage::where('user_id', $userId)->where('created_at', '>=', Period::since($days))->orderBy('chat_id')->orderBy('id')->get(['chat_id', 'from_me', 'created_at', 'sent_by', 'source']);
        $waits = [];
        $unanswered = 0;
        foreach ($msgs->groupBy('chat_id') as $chatId => $list) {
            $open = null;
            foreach ($list as $m) {
                if (!$m->from_me) {
                    $open ??= $m;
                } elseif ($open) {
                    $who = (int) ($m->sent_by ?: 0);
                    if (!$who) {
                        $who = (int) (\App\Models\Chat::whereKey($chatId)->value('assigned_to') ?: 0);
                    }
                    $waits[$who][] = max(0, $open->created_at->diffInSeconds($m->created_at) / 60);
                    $open = null;
                }
            }
            $unanswered += $open ? 1 : 0;
        }
        $names = User::whereIn('id', array_keys($waits))->pluck('name', 'id');
        $rows = [];
        foreach ($waits as $id => $w) {
            sort($w);
            $rows[] = ['member_id' => $id ?: null, 'name' => $id ? ($names[$id] ?? '#' . $id) : null, 'replies' => count($w), 'avg_minutes' => round(array_sum($w) / count($w), 1), 'median_minutes' => round($w[(int) floor((count($w) - 1) / 2)], 1)];
        }
        usort($rows, fn ($a, $b) => $a['avg_minutes'] <=> $b['avg_minutes']);

        return ['days' => Period::days($days), 'unanswered_turns' => $unanswered, 'fastest' => $rows[0]['name'] ?? null, 'members' => $rows];
    }
}
