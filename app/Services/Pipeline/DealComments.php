<?php

namespace App\Services\Pipeline;

use App\Models\Deal;
use App\Models\DealComment;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Str;

/** Internal notes on a deal. "@name" (first name, or full name without spaces) creates a task for that team member. */
class DealComments
{
    public function add(int $userId, User $author, int $dealId, ?string $body): array
    {
        $body = trim((string) $body);
        validator(['body' => $body], ['body' => 'required|string|max:4000'])->validate();
        $deal = Deal::where('user_id', $userId)->findOrFail($dealId);
        $c = DealComment::create(['user_id' => $userId, 'deal_id' => $deal->id, 'author_id' => $author->id, 'body' => $body]);
        preg_match_all('/(?<![\p{L}\p{N}.])@([\p{L}\p{N}_]+)/u', $body, $m);
        $handles = array_map(fn ($h) => mb_strtolower(Str::ascii($h)), $m[1]);
        $mentioned = User::where(fn ($q) => $q->where('id', $userId)->orWhere('parent_user_id', $userId))->get()->filter(function (User $u) use ($handles, $author) {
            $name = mb_strtolower(Str::ascii((string) $u->name));

            return $u->id !== $author->id && array_intersect($handles, [strtok($name, ' '), str_replace(' ', '', $name)]);
        });
        foreach ($mentioned as $u) {
            Task::create(['user_id' => $userId, 'deal_id' => $deal->id, 'contact_id' => $deal->contact_id, 'assigned_to' => $u->id, 'created_by' => $author->id,
                'title' => mb_substr(__(':name mentioned you: :title', ['name' => $author->name, 'title' => $deal->title]), 0, 190), 'due_at' => now()]);
        }

        return ['id' => $c->id, 'mentioned' => $mentioned->pluck('name')->values()->all()];
    }

    public function list(int $userId, int $dealId): array
    {
        Deal::where('user_id', $userId)->findOrFail($dealId);
        $rows = DealComment::where('user_id', $userId)->where('deal_id', $dealId)->orderBy('id')->limit(200)->get();
        $names = User::whereIn('id', $rows->pluck('author_id'))->pluck('name', 'id');

        return $rows->map(fn ($c) => ['id' => $c->id, 'author' => $names[$c->author_id] ?? null, 'body' => $c->body, 'created_at' => $c->created_at->toIso8601String()])->all();
    }
}
