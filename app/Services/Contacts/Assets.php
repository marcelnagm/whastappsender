<?php

namespace App\Services\Contacts;

use App\Models\Contact;
use App\Models\CustomerAsset;
use App\Models\Product;
use App\Models\Task;

/** What each customer bought and until when it is under warranty. */
class Assets
{
    public function save(int $userId, array $input, ?int $id = null): CustomerAsset
    {
        $d = validator($input, ['contact' => ($id ? 'nullable' : 'required') . '|string|max:160', 'name' => ($id ? 'sometimes' : 'required') . '|string|max:160', 'serial' => 'nullable|string|max:80',
            'product_id' => 'nullable|integer', 'purchased_on' => 'nullable|date', 'warranty_until' => 'nullable|date', 'notes' => 'nullable|string|max:500'])->validate();
        if (!empty($d['contact'])) {
            $d['contact_id'] = ContactLookup::find($userId, $d['contact'])->id;
        }
        unset($d['contact']);
        abort_if(!empty($d['product_id']) && !Product::where('user_id', $userId)->whereKey($d['product_id'])->exists(), 422, __('Product not found.'));
        $a = $id ? CustomerAsset::where('user_id', $userId)->findOrFail($id) : new CustomerAsset(['user_id' => $userId]);
        $a->fill($d);
        if ($a->isDirty('warranty_until')) {
            $a->notified_at = null;
        }
        $a->save();

        return $a;
    }

    public function list(int $userId, ?int $contactId = null): array
    {
        $rows = CustomerAsset::where('user_id', $userId)->when($contactId, fn ($q) => $q->where('contact_id', $contactId))->latest('id')->limit(300)->get();
        $names = Contact::whereIn('id', $rows->pluck('contact_id'))->pluck('name', 'id');

        return $rows->map(fn ($a) => ['id' => $a->id, 'contact_id' => $a->contact_id, 'contact' => $names[$a->contact_id] ?? null, 'name' => $a->name, 'serial' => $a->serial,
            'purchased_on' => $a->purchased_on?->toDateString(), 'warranty_until' => $a->warranty_until?->toDateString(), 'notes' => $a->notes])->all();
    }

    public function delete(int $userId, int $id): void
    {
        CustomerAsset::where('user_id', $userId)->findOrFail($id)->delete();
    }

    /** A follow-up task 30 days before a warranty ends. */
    public function warnExpiring(): int
    {
        $n = 0;
        foreach (CustomerAsset::whereNull('notified_at')->whereBetween('warranty_until', [now()->startOfDay(), now()->addDays(30)])->limit(500)->get() as $a) {
            Task::create(['user_id' => $a->user_id, 'contact_id' => $a->contact_id, 'title' => mb_substr(__('Warranty ending: :name', ['name' => $a->name]), 0, 190), 'due_at' => now()->addDay()]);
            $a->update(['notified_at' => now()]);
            $n++;
        }

        return $n;
    }
}
