<?php

namespace App\Services\Contacts;

use App\Models\Contact;

/** Finds a contact of the account by id, e-mail or phone number typed by a person. */
class ContactLookup
{
    public static function find(int $userId, string $value): Contact
    {
        $value = trim($value);
        $digits = preg_replace('/\D+/', '', $value);
        $q = Contact::where('user_id', $userId);
        $c = str_contains($value, '@') ? $q->where('email', $value)->first()
            : (strlen($digits) >= 8 ? $q->where('contact', 'like', '%' . $digits)->first() : $q->whereKey((int) $digits)->first());
        abort_unless($c, 422, __('Contact not found.'));

        return $c;
    }
}
