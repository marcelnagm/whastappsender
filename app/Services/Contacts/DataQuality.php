<?php

namespace App\Services\Contacts;

use App\Models\Contact;
use App\Models\Deal;

/** What is missing or doubtful in the records, so someone can fix it. Read only. */
class DataQuality
{
    public function report(int $userId): array
    {
        $contacts = fn () => Contact::where('user_id', $userId);
        $deals = fn () => Deal::where('user_id', $userId)->where('status', 'open');
        $duplicated = $contacts()->whereNotNull('email')->where('email', '!=', '')->select('email')->groupBy('email')->havingRaw('count(*) > 1')->pluck('email');
        $checks = [
            'contacts_without_name' => $contacts()->where(fn ($q) => $q->whereNull('name')->orWhere('name', '')),
            'contacts_without_email' => $contacts()->where(fn ($q) => $q->whereNull('email')->orWhere('email', '')),
            'contacts_invalid_email' => $contacts()->whereNotNull('email')->where('email', '!=', '')->where('email', 'not like', '%_@_%._%'),
            'contacts_duplicated_email' => $contacts()->whereIn('email', $duplicated),
            'deals_without_contact' => $deals()->whereNull('contact_id'),
            'deals_without_value' => $deals()->where(fn ($q) => $q->whereNull('value')->orWhere('value', '<=', 0)),
            'deals_past_close_date' => $deals()->whereNotNull('expected_close_date')->where('expected_close_date', '<', now()->toDateString()),
        ];

        return ['totals' => ['contacts' => $contacts()->count(), 'open_deals' => $deals()->count()],
            'checks' => collect($checks)->map(fn ($q, $key) => ['key' => $key, 'count' => (clone $q)->count(),
                'sample' => $q->limit(10)->get()->map(fn ($r) => ['id' => $r->id, 'label' => $r->name ?: $r->title ?: $r->contact])->all()])->values()->all()];
    }

    public static function labels(): array
    {
        return ['contacts_without_name' => __('Contacts without a name'), 'contacts_without_email' => __('Contacts without e-mail'), 'contacts_invalid_email' => __('Contacts with an invalid e-mail'),
            'contacts_duplicated_email' => __('Contacts sharing an e-mail'), 'deals_without_contact' => __('Open deals without a contact'), 'deals_without_value' => __('Open deals without a value'),
            'deals_past_close_date' => __('Open deals past their close date')];
    }
}
