<?php

namespace App\Services\SalesOps;

use App\Models\Activity;
use App\Models\ChatMessage;
use App\Models\Deal;
use App\Models\LeadSlaSetting;
use App\Models\PhoneCall;
use App\Models\Task;
use Illuminate\Support\Carbon;

/** How fast a new lead is first contacted (message, call or logged activity), with a task when the deadline passes. */
class LeadSla
{
    public function settings(int $userId): LeadSlaSetting
    {
        return LeadSlaSetting::where('user_id', $userId)->first() ?? new LeadSlaSetting(['user_id' => $userId, 'enabled' => false, 'hours' => 4]);
    }

    public function update(int $userId, array $input): LeadSlaSetting
    {
        $d = validator($input, ['enabled' => 'sometimes|boolean', 'hours' => 'sometimes|integer|min:1|max:720'])->validate();
        $s = $this->settings($userId)->fill($d);
        $s->save();

        return $s;
    }

    public function firstContact(Deal $d): ?Carbon
    {
        $found = [Activity::where('user_id', $d->user_id)->where(fn ($q) => $q->where('deal_id', $d->id)->when($d->contact_id, fn ($w) => $w->orWhere('contact_id', $d->contact_id)))
            ->where('occurred_at', '>=', $d->created_at)->min('occurred_at')];
        if ($d->contact_id) {
            $found[] = PhoneCall::where('user_id', $d->user_id)->where('contact_id', $d->contact_id)->where('direction', 'out')->where('started_at', '>=', $d->created_at)->min('started_at');
            $found[] = ChatMessage::where('from_me', true)->where('created_at', '>=', $d->created_at)
                ->whereIn('chat_id', \App\Models\Chat::where('user_id', $d->user_id)->where('contact_id', $d->contact_id)->select('id'))->min('created_at');
        }
        $found = array_filter($found);

        return $found ? Carbon::parse(min($found)) : null;
    }

    public function alert(): int
    {
        $n = 0;
        foreach (LeadSlaSetting::where('enabled', true)->get() as $s) {
            $late = Deal::where('user_id', $s->user_id)->where('status', 'open')->whereNull('sla_alerted_at')->where('created_at', '<=', now()->subHours($s->hours))
                ->where('created_at', '>=', now()->subDays(30))->limit(200)->get();
            foreach ($late as $d) {
                if ($this->firstContact($d)) {
                    continue;
                }
                Deal::whereKey($d->id)->toBase()->update(['sla_alerted_at' => now()]);
                Task::create(['user_id' => $d->user_id, 'deal_id' => $d->id, 'contact_id' => $d->contact_id, 'assigned_to' => $d->assigned_to,
                    'title' => mb_substr(__('Lead not contacted yet: :title', ['title' => $d->title]), 0, 190), 'due_at' => now()]);
                $n++;
            }
        }

        return $n;
    }

    /** Last 30 days: average hours to first contact and the open leads still waiting. */
    public function report(int $userId): array
    {
        $s = $this->settings($userId);
        $hours = [];
        $waiting = [];
        foreach (Deal::where('user_id', $userId)->where('created_at', '>=', now()->subDays(30))->latest('id')->limit(300)->get() as $d) {
            $at = $this->firstContact($d);
            if ($at) {
                $hours[] = max(0, $d->created_at->diffInMinutes($at, false)) / 60;
            } elseif ($d->status === 'open') {
                $waiting[] = ['deal_id' => $d->id, 'title' => $d->title, 'hours' => (int) $d->created_at->diffInHours(now(), true), 'late' => $d->created_at->lte(now()->subHours($s->hours))];
            }
        }

        return ['settings' => ['enabled' => (bool) $s->enabled, 'hours' => (int) $s->hours], 'contacted' => count($hours),
            'average_hours' => $hours ? round(array_sum($hours) / count($hours), 1) : null, 'waiting' => $waiting];
    }
}
