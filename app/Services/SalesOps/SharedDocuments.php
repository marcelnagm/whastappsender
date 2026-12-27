<?php

namespace App\Services\SalesOps;

use App\Models\Contact;
use App\Models\DocumentLink;
use App\Models\SharedDocument;
use App\Models\Task;
use App\Services\Contacts\ContactLookup;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Sales material sent as a link, so the team knows when each customer opened it. */
class SharedDocuments
{
    public const TYPES = 'pdf,doc,docx,xls,xlsx,ppt,pptx,png,jpg,jpeg';

    public function upload(int $userId, ?UploadedFile $file): SharedDocument
    {
        validator(['file' => $file], ['file' => 'required|file|max:10240|mimes:' . self::TYPES])->validate();
        abort_if(SharedDocument::where('user_id', $userId)->count() >= 200, 422, __('Document limit reached.'));

        return SharedDocument::create(['user_id' => $userId, 'name' => mb_substr($file->getClientOriginalName(), 0, 190), 'path' => $file->store("shared-documents/$userId", 'local'),
            'mime' => (string) $file->getMimeType(), 'size' => $file->getSize()]);
    }

    public function link(int $userId, int $documentId, ?string $contact, ?int $by): DocumentLink
    {
        $d = SharedDocument::where('user_id', $userId)->findOrFail($documentId);

        return DocumentLink::create(['document_id' => $d->id, 'contact_id' => $contact ? ContactLookup::find($userId, $contact)->id : null, 'created_by' => $by, 'token' => Str::random(32)]);
    }

    /** Counts the opening; the first one creates a follow-up task. */
    public function open(DocumentLink $l, SharedDocument $d): void
    {
        $first = DocumentLink::whereKey($l->id)->whereNull('first_viewed_at')->update(['first_viewed_at' => now()]);
        DocumentLink::whereKey($l->id)->increment('views', 1, ['last_viewed_at' => now()]);
        if ($first && $l->contact_id) {
            Task::create(['user_id' => $d->user_id, 'contact_id' => $l->contact_id, 'assigned_to' => $l->created_by === $d->user_id ? null : $l->created_by,
                'title' => mb_substr(__(':name opened ":doc"', ['name' => (string) Contact::whereKey($l->contact_id)->value('name'), 'doc' => $d->name]), 0, 190), 'due_at' => now()]);
        }
    }

    public function delete(int $userId, int $id): void
    {
        $d = SharedDocument::where('user_id', $userId)->findOrFail($id);
        Storage::disk('local')->delete($d->path);
        DocumentLink::where('document_id', $d->id)->delete();
        $d->delete();
    }

    public function list(int $userId): array
    {
        $docs = SharedDocument::where('user_id', $userId)->latest('id')->get();
        $links = DocumentLink::whereIn('document_id', $docs->pluck('id'))->latest('id')->get();
        $names = Contact::whereIn('id', $links->pluck('contact_id')->filter())->pluck('name', 'id');
        $links = $links->groupBy('document_id');

        return $docs->map(fn ($d) => ['id' => $d->id, 'name' => $d->name, 'size' => $d->size, 'links' => ($links[$d->id] ?? collect())->map(fn ($l) => ['url' => route('documents.public', $l->token),
            'contact' => $names[$l->contact_id] ?? null, 'views' => (int) $l->views, 'last_viewed_at' => $l->last_viewed_at?->toIso8601String()])->values()->all()])->all();
    }
}
