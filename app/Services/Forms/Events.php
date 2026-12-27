<?php

namespace App\Services\Forms;

use App\Models\Contact;
use App\Models\Event;
use App\Models\EventRegistration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Events and webinars with a public sign-up page, capacity and attendance. */
class Events
{
    public function save(int $userId, array $input, ?int $id = null): Event
    {
        $d = validator($input, ['name' => ($id ? 'sometimes' : 'required') . '|string|max:160', 'starts_at' => ($id ? 'sometimes' : 'required') . '|date', 'description' => 'nullable|string|max:4000',
            'location' => 'nullable|string|max:255', 'capacity' => 'nullable|integer|min:1|max:100000', 'open' => 'sometimes|boolean'])->validate();
        $e = $id ? Event::where('user_id', $userId)->findOrFail($id) : new Event(['user_id' => $userId, 'token' => Str::random(32), 'open' => true]);
        $e->fill($d)->save();

        return $e;
    }

    public function register(Event $event, array $input): EventRegistration
    {
        $d = validator($input, ['name' => 'required|string|max:120', 'email' => 'required|email|max:160', 'phone' => 'nullable|string|max:30'])->validate();
        $d['email'] = mb_strtolower($d['email']);

        return DB::transaction(function () use ($event, $d) {
            $e = Event::whereKey($event->id)->lockForUpdate()->first();
            abort_unless($e->open, 422, __('Sign-up is closed.'));
            if ($old = EventRegistration::where('event_id', $e->id)->where('email', $d['email'])->first()) {
                return $old;
            }
            abort_if($e->capacity && EventRegistration::where('event_id', $e->id)->count() >= $e->capacity, 422, __('This event is full.'));
            $contact = Contact::where('user_id', $e->user_id)->where('email', $d['email'])->value('id');

            return EventRegistration::create($d + ['event_id' => $e->id, 'contact_id' => $contact]);
        });
    }

    public function attend(int $userId, int $registrationId): void
    {
        $r = EventRegistration::whereIn('event_id', Event::where('user_id', $userId)->select('id'))->findOrFail($registrationId);
        $r->update(['attended_at' => $r->attended_at ? null : now()]);
    }

    public function list(int $userId): array
    {
        $events = Event::where('user_id', $userId)->orderByDesc('starts_at')->limit(50)->get();
        $regs = EventRegistration::whereIn('event_id', $events->pluck('id'))->orderBy('name')->get()->groupBy('event_id');

        return $events->map(fn ($e) => ['id' => $e->id, 'name' => $e->name, 'starts_at' => $e->starts_at->toIso8601String(), 'location' => $e->location, 'capacity' => $e->capacity, 'open' => $e->open,
            'url' => route('events.public', $e->token), 'registrations' => ($regs[$e->id] ?? collect())->map(fn ($r) => ['id' => $r->id, 'name' => $r->name, 'email' => $r->email, 'phone' => $r->phone, 'attended' => (bool) $r->attended_at])->values()->all()])->all();
    }
}
