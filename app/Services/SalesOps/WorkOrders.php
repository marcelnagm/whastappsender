<?php

namespace App\Services\SalesOps;

use App\Models\Contact;
use App\Models\CustomerAsset;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\Contacts\ContactLookup;

/** Service orders for a customer (and optionally one of their assets): open, scheduled, done or canceled. */
class WorkOrders
{
    public const STATUSES = ['open', 'scheduled', 'done', 'canceled'];

    public function save(int $userId, array $input, ?int $id = null): WorkOrder
    {
        $d = validator($input, ['contact' => ($id ? 'nullable' : 'required') . '|string|max:160', 'title' => ($id ? 'sometimes' : 'required') . '|string|max:160', 'description' => 'nullable|string|max:4000',
            'asset_id' => 'nullable|integer', 'assigned_to' => 'nullable|integer', 'status' => 'sometimes|in:' . implode(',', self::STATUSES), 'scheduled_at' => 'nullable|date',
            'solution' => 'nullable|string|max:1000', 'price' => 'nullable|numeric|min:0|max:99999999'])->validate();
        $o = $id ? WorkOrder::where('user_id', $userId)->findOrFail($id) : new WorkOrder(['user_id' => $userId, 'status' => 'open']);
        if (!empty($d['contact'])) {
            $d['contact_id'] = ContactLookup::find($userId, $d['contact'])->id;
        }
        unset($d['contact']);
        abort_if(!empty($d['asset_id']) && !CustomerAsset::where('user_id', $userId)->where('contact_id', $d['contact_id'] ?? $o->contact_id)->whereKey($d['asset_id'])->exists(), 422, __('Asset not found.'));
        abort_if(!empty($d['assigned_to']) && !User::whereKey($d['assigned_to'])->where(fn ($q) => $q->where('id', $userId)->orWhere('parent_user_id', $userId))->exists(), 422, __('Team member not found.'));
        $d['price'] = $d['price'] ?? $o->price ?? 0;
        $o->fill($d);
        if (!isset($d['status']) && $o->status === 'open' && $o->scheduled_at) {
            $o->status = 'scheduled';
        }
        $o->done_at = $o->status === 'done' ? ($o->done_at ?? now()) : null;
        $o->save();

        return $o;
    }

    public function list(int $userId): array
    {
        $rows = WorkOrder::where('user_id', $userId)->latest('id')->limit(200)->get();
        $names = Contact::whereIn('id', $rows->pluck('contact_id'))->pluck('name', 'id');

        return $rows->map(fn ($o) => ['id' => $o->id, 'contact' => $names[$o->contact_id] ?? null, 'title' => $o->title, 'status' => $o->status, 'scheduled_at' => $o->scheduled_at?->toIso8601String(),
            'done_at' => $o->done_at?->toIso8601String(), 'solution' => $o->solution, 'price' => $o->price, 'assigned_to' => $o->assigned_to, 'asset_id' => $o->asset_id])->all();
    }
}
