<?php

namespace App\Services\Contacts;

use App\Models\Contact;
use Illuminate\Database\QueryException;

/**
 * Removes the contacts of an account for the "clear all" action. A contact that still has message history (sent campaign messages keep a
 * reference to it) cannot be deleted without destroying that history, so it is kept and counted instead of failing the whole operation.
 */
class ContactCleaner
{
    /** @return array{deleted:int,kept:int} */
    public function clear(int $userId): array
    {
        $deleted = 0;
        $kept = 0;
        Contact::where('user_id', $userId)->select('id')->chunkById(200, function ($rows) use (&$deleted, &$kept) {
            $ids = $rows->pluck('id')->all();
            try {
                $deleted += Contact::whereIn('id', $ids)->delete();

                return;
            } catch (QueryException) {
                // at least one of them is referenced: decide one by one
            }
            foreach ($ids as $id) {
                try {
                    $deleted += Contact::whereKey($id)->delete();
                } catch (QueryException) {
                    $kept++;
                }
            }
        });

        return ['deleted' => $deleted, 'kept' => $kept];
    }
}
