<?php

namespace App\Services\Team;

use App\Models\Announcement;
use App\Models\AnnouncementRead;
use App\Models\User;

/** Notices to the whole team, showing who has read each one. */
class Announcements
{
    public function publish(int $userId, User $actor, array $input): Announcement
    {
        $d = validator($input, ['title' => 'required|string|max:160', 'body' => 'required|string|max:4000'])->validate();

        return Announcement::create($d + ['user_id' => $userId, 'created_by' => $actor->id]);
    }

    public function read(int $userId, User $actor, int $id): void
    {
        Announcement::where('user_id', $userId)->findOrFail($id);
        AnnouncementRead::firstOrCreate(['announcement_id' => $id, 'reader_id' => $actor->id]);
    }

    public function delete(int $userId, int $id): void
    {
        Announcement::where('user_id', $userId)->findOrFail($id)->delete();
        AnnouncementRead::where('announcement_id', $id)->delete();
    }

    public function list(int $userId, User $actor): array
    {
        $rows = Announcement::where('user_id', $userId)->latest('id')->limit(50)->get();
        $reads = AnnouncementRead::whereIn('announcement_id', $rows->pluck('id'))->get()->groupBy('announcement_id');
        $names = User::whereIn('id', $reads->flatten()->pluck('reader_id'))->pluck('name', 'id');

        return $rows->map(function ($a) use ($reads, $names, $actor) {
            $r = $reads[$a->id] ?? collect();

            return ['id' => $a->id, 'title' => $a->title, 'body' => $a->body, 'created_at' => $a->created_at->toIso8601String(), 'read' => $r->contains('reader_id', $actor->id),
                'read_by' => $r->map(fn ($x) => $names[$x->reader_id] ?? null)->filter()->values()->all()];
        })->all();
    }
}
