<?php

namespace App\Services\SalesOps;

use App\Models\Contact;
use App\Models\FieldVisit;
use App\Models\User;
use App\Services\Contacts\ContactLookup;

/** Visits to customers, with check-in and check-out (and the position, when the phone shares it). */
class FieldVisits
{
    public function plan(int $userId, User $actor, array $input): FieldVisit
    {
        $d = validator($input, ['contact' => 'required|string|max:160', 'planned_at' => 'required|date', 'notes' => 'nullable|string|max:1000'])->validate();

        return FieldVisit::create(['user_id' => $userId, 'contact_id' => ContactLookup::find($userId, $d['contact'])->id, 'assigned_to' => $actor->id,
            'planned_at' => $d['planned_at'], 'notes' => $d['notes'] ?? null])->fresh();
    }

    public function checkIn(int $userId, int $id, array $input): FieldVisit
    {
        $d = validator($input, ['lat' => 'nullable|numeric|between:-90,90', 'lng' => 'nullable|numeric|between:-180,180'])->validate();
        $v = FieldVisit::where('user_id', $userId)->findOrFail($id);
        abort_if($v->checked_in_at, 422, __('This visit already has a check-in.'));
        $v->update(['checked_in_at' => now(), 'lat' => $d['lat'] ?? null, 'lng' => $d['lng'] ?? null]);

        return $v;
    }

    public function checkOut(int $userId, int $id, ?string $notes): FieldVisit
    {
        $v = FieldVisit::where('user_id', $userId)->findOrFail($id);
        abort_unless($v->checked_in_at && !$v->checked_out_at, 422, __('Check in first.'));
        $v->update(['checked_out_at' => now(), 'notes' => trim($v->notes . "\n" . mb_substr((string) $notes, 0, 500)) ?: null]);

        return $v;
    }

    public function list(int $userId): array
    {
        $rows = FieldVisit::where('user_id', $userId)->orderByDesc('planned_at')->limit(200)->get();
        $names = Contact::whereIn('id', $rows->pluck('contact_id'))->pluck('name', 'id');

        return $rows->map(fn ($v) => ['id' => $v->id, 'contact' => $names[$v->contact_id] ?? null, 'planned_at' => $v->planned_at->toIso8601String(), 'checked_in_at' => $v->checked_in_at?->toIso8601String(),
            'checked_out_at' => $v->checked_out_at?->toIso8601String(), 'lat' => $v->lat, 'lng' => $v->lng, 'notes' => $v->notes])->all();
    }
}
