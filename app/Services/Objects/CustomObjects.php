<?php

namespace App\Services\Objects;

use App\Models\CustomObject;
use App\Models\CustomRecord;
use App\Models\FieldPermission;
use App\Models\User;

/** Account-defined entities (property, vehicle, asset...) with typed fields, linked to people, plus per-field visibility by team role. */
class CustomObjects
{
    public const TYPES = ['text', 'number', 'date', 'select', 'boolean'];
    public const MAX_FIELDS = 30;

    public function define(int $ownerId, string $key, string $name, array $fields, ?CustomObject $existing = null): CustomObject
    {
        abort_if(!preg_match('/^[a-z][a-z0-9_]{1,39}$/', $key), 422, __('The key must be lowercase letters, numbers and underscores (2-40 characters).'));
        abort_if(!$fields || count($fields) > self::MAX_FIELDS, 422, __('Define between 1 and :n fields.', ['n' => self::MAX_FIELDS]));
        $clean = [];
        foreach ($fields as $f) {
            $fk = (string) ($f['key'] ?? '');
            abort_if(!preg_match('/^[a-z][a-z0-9_]{0,39}$/', $fk) || isset($clean[$fk]), 422, __('Invalid or repeated field key: :k', ['k' => $fk]));
            $type = $f['type'] ?? 'text';
            abort_if(!in_array($type, self::TYPES, true), 422, __('Unknown field type: :t', ['t' => (string) $type]));
            $options = array_values(array_filter(array_map('strval', (array) ($f['options'] ?? []))));
            abort_if($type === 'select' && !$options, 422, __('A select field needs options.'));
            $clean[$fk] = ['key' => $fk, 'label' => mb_substr((string) ($f['label'] ?? $fk), 0, 80), 'type' => $type, 'required' => (bool) ($f['required'] ?? false)] + ($type === 'select' ? ['options' => $options] : []);
        }
        $data = ['name' => mb_substr($name, 0, 80), 'fields' => array_values($clean)];

        if ($existing) {
            $existing->update($data);

            return $existing;
        }
        abort_if(CustomObject::where('user_id', $ownerId)->where('key', $key)->exists(), 422, __('This key is already in use.'));
        abort_if(CustomObject::where('user_id', $ownerId)->count() >= 20, 422, __('Limit of 20 custom objects reached.'));

        return CustomObject::create($data + ['user_id' => $ownerId, 'key' => $key]);
    }

    /** @return array<string,mixed> validated values, only the defined fields */
    public function validateData(CustomObject $o, array $data): array
    {
        $out = [];
        foreach ($o->fields as $f) {
            $v = $data[$f['key']] ?? null;
            if ($v === null || $v === '') {
                abort_if($f['required'], 422, __('The field :f is required.', ['f' => $f['label']]));
                continue;
            }
            $out[$f['key']] = match ($f['type']) {
                'number' => is_numeric($v) ? $v + 0 : abort(422, __('The field :f must be a number.', ['f' => $f['label']])),
                'date' => (strtotime((string) $v) ? date('Y-m-d', strtotime((string) $v)) : abort(422, __('The field :f must be a date.', ['f' => $f['label']]))),
                'boolean' => filter_var($v, FILTER_VALIDATE_BOOLEAN),
                'select' => in_array((string) $v, $f['options'], true) ? (string) $v : abort(422, __('Invalid option for :f.', ['f' => $f['label']])),
                default => mb_substr((string) $v, 0, 1000),
            };
        }

        return $out;
    }

    public function saveRecord(CustomObject $o, array $d, ?CustomRecord $record = null): CustomRecord
    {
        $values = $this->validateData($o, (array) ($d['data'] ?? []));
        $attrs = ['data' => $values, 'title' => mb_substr((string) ($d['title'] ?? $record?->title ?? ($values[$o->fields[0]['key']] ?? $o->name)), 0, 200)]
            + array_intersect_key($d, array_flip(['contact_id', 'company_id']));

        if ($record) {
            $record->update($attrs);

            return $record;
        }

        return CustomRecord::create($attrs + ['user_id' => $o->user_id, 'object_id' => $o->id]);
    }

    // ---- field permissions

    public function hide(int $ownerId, string $entity, string $field, array $roles): ?FieldPermission
    {
        if (!$roles) {
            FieldPermission::where(['user_id' => $ownerId, 'entity' => $entity, 'field' => $field])->delete();

            return null;
        }

        return FieldPermission::updateOrCreate(['user_id' => $ownerId, 'entity' => $entity, 'field' => $field], ['hidden_for' => array_values(array_unique(array_map('strval', $roles)))]);
    }

    /** Removes from $data the fields the actor's role must not see (the account owner sees everything). */
    public function filter(array $data, string $entity, User $actor): array
    {
        if (!$actor->parent_user_id) {
            return $data;
        }
        $hidden = FieldPermission::where('user_id', $actor->parent_user_id)->where('entity', $entity)->get()
            ->filter(fn ($p) => in_array($actor->team_role, (array) $p->hidden_for, true))->pluck('field')->all();

        return array_diff_key($data, array_flip($hidden));
    }
}
