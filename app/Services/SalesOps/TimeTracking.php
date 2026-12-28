<?php

namespace App\Services\SalesOps;

use App\Models\Deal;
use App\Models\Ticket;
use App\Models\TimeEntry;
use App\Models\User;

/** Hours worked, optionally on a deal or a ticket. */
class TimeTracking
{
    public function add(int $userId, User $actor, array $input): TimeEntry
    {
        $d = validator($input, ['minutes' => 'required|integer|min:1|max:1440', 'worked_on' => 'required|date|before_or_equal:tomorrow', 'deal_id' => 'nullable|integer', 'ticket_id' => 'nullable|integer',
            'billable' => 'sometimes|boolean', 'note' => 'nullable|string|max:300'])->validate();
        abort_if(!empty($d['deal_id']) && !Deal::where('user_id', $userId)->whereKey($d['deal_id'])->exists(), 422, __('Deal not found.'));
        abort_if(!empty($d['ticket_id']) && !Ticket::where('user_id', $userId)->where('number', $d['ticket_id'])->exists(), 422, __('Ticket not found.'));
        if (!empty($d['ticket_id'])) {
            $d['ticket_id'] = Ticket::where('user_id', $userId)->where('number', $d['ticket_id'])->value('id');
        }

        return TimeEntry::create($d + ['user_id' => $userId, 'created_by' => $actor->id, 'billable' => true])->fresh();
    }

    /** Last 30 days, with totals per person. Non-administrators only see their own. */
    public function report(int $userId, ?int $onlyBy = null): array
    {
        $rows = TimeEntry::where('user_id', $userId)->when($onlyBy, fn ($q) => $q->where('created_by', $onlyBy))->where('worked_on', '>=', now()->subDays(30)->toDateString())->latest('worked_on')->limit(1000)->get();
        $names = User::whereIn('id', $rows->pluck('created_by'))->pluck('name', 'id');

        return ['total_minutes' => (int) $rows->sum('minutes'), 'billable_minutes' => (int) $rows->where('billable', true)->sum('minutes'),
            'by_person' => $rows->groupBy('created_by')->map(fn ($g, $id) => ['name' => $names[$id] ?? null, 'minutes' => (int) $g->sum('minutes')])->values()->all(),
            'entries' => $rows->take(200)->map(fn ($e) => ['id' => $e->id, 'by' => $names[$e->created_by] ?? null, 'minutes' => $e->minutes, 'worked_on' => $e->worked_on->toDateString(), 'note' => $e->note,
                'deal_id' => $e->deal_id, 'billable' => $e->billable])->values()->all()];
    }
}
