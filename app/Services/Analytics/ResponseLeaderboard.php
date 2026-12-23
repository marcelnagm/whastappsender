<?php

namespace App\Services\Analytics;

use App\Models\ChatMessage;
use App\Models\User;

/** Who answers fastest: for each customer message that opens a turn, the wait until the next reply, credited to whoever sent it (or the chat's assignee). */
class ResponseLeaderboard
{
    public function report(int $userId, ?int $days = null): array
    {
        // streamed in chat order (one pass, no list in memory) and the assignee of each chat read once, not once per reply
        $assignee = \App\Models\Chat::where('user_id', $userId)->pluck('assigned_to', 'id');
        $waits = [];
        $unanswered = 0;
        $chat = null;
        $open = null;
        $close = function () use (&$open, &$unanswered) {
            $unanswered += $open ? 1 : 0;
            $open = null;
        };
        $rows = ChatMessage::where('user_id', $userId)->where('created_at', '>=', Period::since($days))->orderBy('chat_id')->orderBy('id')->select('chat_id', 'from_me', 'created_at', 'sent_by')->cursor();
        foreach ($rows as $m) {
            if ($m->chat_id !== $chat) {
                $close();
                $chat = $m->chat_id;
            }
            if (!$m->from_me) {
                $open ??= $m;
            } elseif ($open) {
                $who = (int) ($m->sent_by ?: ($assignee[$m->chat_id] ?? 0));
                $waits[$who][] = max(0, (int) $open->created_at->diffInSeconds($m->created_at, true) / 60);
                $open = null;
            }
        }
        $close();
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
