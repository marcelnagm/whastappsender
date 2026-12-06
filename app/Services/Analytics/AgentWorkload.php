<?php

namespace App\Services\Analytics;

use App\Models\Chat;
use App\Models\Deal;
use App\Models\User;

/** The load of each person on the team right now: open conversations, unread messages and open deals with their value; plus what nobody owns yet. */
class AgentWorkload
{
    public function report(int $userId): array
    {
        $chats = Chat::where('user_id', $userId)->whereNull('closed_at')->where('archived', false)->get(['assigned_to', 'unread_count']);
        $deals = Deal::where('user_id', $userId)->where('status', 'open')->get(['assigned_to', 'value']);
        $team = User::where(fn ($q) => $q->where('id', $userId)->orWhere('parent_user_id', $userId))->get(['id', 'name', 'team_role', 'active']);
        $row = fn ($id, $name, $role) => ['member_id' => $id, 'name' => $name, 'role' => $role, 'open_chats' => $chats->where('assigned_to', $id)->count(), 'unread' => (int) $chats->where('assigned_to', $id)->sum('unread_count'),
            'open_deals' => $deals->where('assigned_to', $id)->count(), 'open_value' => round((float) $deals->where('assigned_to', $id)->sum('value'), 2)];
        $members = $team->filter(fn ($u) => $u->id === $userId || $u->active)->map(fn ($u) => $row($u->id, $u->name, $u->id === $userId ? 'owner' : $u->team_role))->sortByDesc('open_chats')->values()->all();

        return ['members' => $members, 'unassigned' => ['open_chats' => $chats->whereNull('assigned_to')->count(), 'unread' => (int) $chats->whereNull('assigned_to')->sum('unread_count'),
            'open_deals' => $deals->whereNull('assigned_to')->count(), 'open_value' => round((float) $deals->whereNull('assigned_to')->sum('value'), 2)],
            'busiest' => $members[0]['name'] ?? null];
    }
}
