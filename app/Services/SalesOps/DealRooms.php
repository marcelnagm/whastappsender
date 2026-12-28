<?php

namespace App\Services\SalesOps;

use App\Models\Deal;
use App\Models\DealRoom;
use App\Models\DocumentLink;
use App\Models\SharedDocument;
use Illuminate\Support\Str;

/** One public page per deal, shared with the buyer: a message, the steps of both sides and the documents. */
class DealRooms
{
    /** Steps come as "title" (ours) or "title | you" (the buyer's). Ticks of steps that stay are kept. */
    public function save(int $userId, int $dealId, array $input, ?int $by = null): DealRoom
    {
        $deal = Deal::where('user_id', $userId)->findOrFail($dealId);
        $d = validator($input, ['message' => 'nullable|string|max:4000', 'steps' => 'present|array|max:30', 'steps.*' => 'required|string|max:200',
            'document_ids' => 'nullable|array|max:10', 'document_ids.*' => 'integer', 'active' => 'sometimes|boolean'])->validate();
        $room = DealRoom::where('deal_id', $deal->id)->first() ?? new DealRoom(['user_id' => $userId, 'deal_id' => $deal->id, 'token' => Str::random(32), 'active' => true]);
        $done = collect($room->steps)->where('done', true)->pluck('title')->all();
        $room->steps = array_map(function (string $line) use ($done) {
            [$title, $owner] = array_pad(array_map('trim', explode('|', $line, 2)), 2, '');

            return ['title' => $title, 'owner' => $owner === 'you' ? 'you' : 'us', 'done' => in_array($title, $done, true)];
        }, array_values($d['steps']));
        if (array_key_exists('document_ids', $d)) {
            $links = [];
            foreach (SharedDocument::where('user_id', $userId)->whereIn('id', (array) $d['document_ids'])->get() as $doc) {
                $links[$doc->id] = $room->links[$doc->id] ?? DocumentLink::create(['document_id' => $doc->id, 'contact_id' => $deal->contact_id, 'created_by' => $by, 'token' => Str::random(32)])->token;
            }
            $room->links = $links;
        }
        $room->fill(array_intersect_key($d, ['message' => 1, 'active' => 1]))->save();

        return $room;
    }

    public function toggle(DealRoom $room, int $index, bool $buyer): void
    {
        $steps = $room->steps;
        abort_unless(isset($steps[$index]) && (!$buyer || $steps[$index]['owner'] === 'you'), 404);
        $steps[$index]['done'] = !$steps[$index]['done'];
        $room->update(['steps' => $steps]);
    }

    public function documents(DealRoom $room): array
    {
        $names = SharedDocument::where('user_id', $room->user_id)->whereIn('id', array_keys((array) $room->links))->pluck('name', 'id');

        return $names->map(fn ($name, $id) => ['name' => $name, 'url' => route('documents.public', $room->links[$id])])->values()->all();
    }

    public function get(int $userId, int $dealId): ?array
    {
        Deal::where('user_id', $userId)->findOrFail($dealId);
        $r = DealRoom::where('user_id', $userId)->where('deal_id', $dealId)->first();

        return $r ? ['url' => route('rooms.public', $r->token), 'message' => $r->message, 'steps' => $r->steps, 'active' => $r->active, 'views' => (int) $r->views,
            'last_viewed_at' => $r->last_viewed_at?->toIso8601String(), 'documents' => $this->documents($r)] : null;
    }
}
