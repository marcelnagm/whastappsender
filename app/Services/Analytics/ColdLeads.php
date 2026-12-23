<?php

namespace App\Services\Analytics;

use App\Models\Chat;
use App\Models\User;

/** Chats where the customer wrote last and nobody answered: who to call back right now, longest wait first. */
class ColdLeads
{
    public function report(int $userId, ?int $days = null, int $afterHours = 24, int $limit = 50, ?int $only = null): array
    {
        $days = Period::days($days, 30);
        $afterHours = min(max($afterHours, 1), 24 * 30);
        $q = Chat::where('user_id', $userId)->where('archived', false)->where('last_message_from_me', false)
            ->whereNotNull('last_message_at')->where('last_message_at', '>=', now()->subDays($days))->where('last_message_at', '<=', now()->subHours($afterHours))
            ->where(fn ($w) => $w->whereNull('snoozed_until')->orWhere('snoozed_until', '<=', now()));
        if ($only) { // an attendant who sees only their own (and unassigned) conversations
            $q->where(fn ($w) => $w->whereNull('assigned_to')->orWhere('assigned_to', $only));
        }
        $count = (clone $q)->count();
        $chats = $q->orderBy('last_message_at')->limit(max(1, min($limit, 200)))->get(['id', 'name', 'phone', 'contact_id', 'assigned_to', 'last_message_preview', 'last_message_at']);
        $names = User::whereIn('id', $chats->pluck('assigned_to')->filter()->unique())->pluck('name', 'id');
        $list = $chats->map(fn ($c) => ['chat_id' => $c->id, 'name' => $c->name ?: $c->phone, 'phone' => $c->phone, 'contact_id' => $c->contact_id, 'assigned_to' => $c->assigned_to ? ($names[$c->assigned_to] ?? '#' . $c->assigned_to) : null,
            'hours_waiting' => (int) $c->last_message_at->diffInHours(now(), true), 'last_message' => $c->last_message_preview])->all();

        return ['days' => $days, 'after_hours' => $afterHours, 'count' => $count, 'longest_wait_hours' => $list[0]['hours_waiting'] ?? null, 'leads' => $list];
    }
}
