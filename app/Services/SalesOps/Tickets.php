<?php

namespace App\Services\SalesOps;

use App\Models\Ticket;
use App\Models\TicketComment;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Support tickets: numbered, prioritised, with a due time per priority (config/salesops.php) and a comment thread. */
class Tickets
{
    public const PRIORITIES = ['low', 'normal', 'high', 'urgent'];
    public const STATUSES = ['open', 'pending', 'solved', 'closed'];

    public function create(int $ownerId, ?User $actor, array $d): Ticket
    {
        $priority = in_array($d['priority'] ?? 'normal', self::PRIORITIES, true) ? ($d['priority'] ?? 'normal') : 'normal';

        $ticket = DB::transaction(function () use ($ownerId, $actor, $d, $priority) {
            $number = 1 + (int) Ticket::where('user_id', $ownerId)->lockForUpdate()->max('number');

            return Ticket::create([
                'user_id' => $ownerId, 'number' => $number, 'contact_id' => $d['contact_id'] ?? null, 'chat_id' => $d['chat_id'] ?? null, 'deal_id' => $d['deal_id'] ?? null,
                'assigned_to' => $d['assigned_to'] ?? null, 'created_by' => $actor?->id, 'subject' => mb_substr((string) $d['subject'], 0, 200),
                'description' => $d['description'] ?? null, 'category' => isset($d['category']) ? mb_substr((string) $d['category'], 0, 60) : null,
                'priority' => $priority, 'status' => 'open', 'due_at' => now()->addHours((int) config("salesops.ticket_hours.$priority", 24)),
            ]);
        });
        $this->emit('ticket.created', $ticket);

        return $ticket;
    }

    private function emit(string $event, Ticket $t): void
    {
        app(\App\Services\Webhooks\OutboundWebhooks::class)->emit($event, (int) $t->user_id, ['extra' => ['ticket' => ['id' => $t->id, 'number' => $t->number, 'subject' => $t->subject, 'priority' => $t->priority, 'status' => $t->status, 'due_at' => optional($t->due_at)->toIso8601String()]]]);
    }

    public function update(Ticket $t, array $d): Ticket
    {
        foreach (['subject', 'description', 'category', 'assigned_to'] as $k) {
            if (array_key_exists($k, $d)) {
                $t->{$k} = $d[$k];
            }
        }
        if (!empty($d['priority']) && in_array($d['priority'], self::PRIORITIES, true) && $d['priority'] !== $t->priority) {
            $t->priority = $d['priority'];
            $t->due_at = $t->created_at->copy()->addHours((int) config("salesops.ticket_hours.{$t->priority}", 24));
        }
        if (!empty($d['status']) && in_array($d['status'], self::STATUSES, true)) {
            $was = $t->status;
            $t->status = $d['status'];
            $t->solved_at = in_array($d['status'], ['solved', 'closed'], true) ? ($t->solved_at ?? now()) : null;
        }
        $t->save();
        if (isset($was) && $was !== $t->status && in_array($t->status, ['solved', 'closed'], true)) {
            $this->emit('ticket.solved', $t);
            app(\App\Services\Chat\Csat::class)->forContact((int) $t->user_id, $t->contact_id, 'ticket', $t->id);
        }

        return $t;
    }

    public function comment(Ticket $t, ?User $actor, string $body, bool $internal = false): TicketComment
    {
        $c = TicketComment::create(['ticket_id' => $t->id, 'user_id' => $actor?->id, 'body' => mb_substr($body, 0, 5000), 'internal' => $internal]);
        if (!$internal && !$t->first_response_at && $actor && (int) $actor->id !== (int) $t->created_by) {
            $t->update(['first_response_at' => now()]);
        }

        return $c;
    }

    public function stats(int $ownerId, int $days = 30): array
    {
        $q = Ticket::where('user_id', $ownerId);
        $since = now()->subDays($days);
        $recent = (clone $q)->where('created_at', '>=', $since)->get();
        $mins = fn ($c) => $c->isEmpty() ? null : round($c->avg(), 1);

        return [
            'open' => (clone $q)->whereIn('status', ['open', 'pending'])->count(),
            'overdue' => (clone $q)->whereIn('status', ['open', 'pending'])->where('due_at', '<', now())->count(),
            'created' => $recent->count(),
            'solved' => $recent->whereIn('status', ['solved', 'closed'])->count(),
            'avg_first_response_min' => $mins($recent->filter(fn ($t) => $t->first_response_at)->map(fn ($t) => (int) $t->created_at->diffInMinutes($t->first_response_at, true))),
            'avg_resolution_hours' => $mins($recent->filter(fn ($t) => $t->solved_at)->map(fn ($t) => (int) $t->created_at->diffInMinutes($t->solved_at, true) / 60)),
            'by_priority' => (clone $q)->whereIn('status', ['open', 'pending'])->select('priority', DB::raw('count(*) c'))->groupBy('priority')->pluck('c', 'priority')->all(),
        ];
    }
}
