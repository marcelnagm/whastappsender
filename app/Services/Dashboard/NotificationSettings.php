<?php

namespace App\Services\Dashboard;

use App\Models\OwnerNotificationSetting;
use Illuminate\Support\Facades\Validator;

/** Validation and storage of the daily-summary and alert settings (shared by the page, REST and MCP). */
class NotificationSettings
{
    public const FIELDS = ['daily_enabled', 'daily_hour', 'daily_email', 'daily_whatsapp', 'whatsapp_to', 'alerts_enabled', 'alerts_email', 'alert_cold_over'];

    public function view(int $userId): array
    {
        $s = OwnerNotificationSetting::for($userId);

        return $s->only(self::FIELDS) + ['daily_last_on' => $s->daily_last_on?->toDateString(), 'daily_last_error' => $s->daily_last_error];
    }

    /** only the fields that were sent change */
    public function save(int $userId, array $d): array
    {
        $v = Validator::make($d, ['daily_enabled' => 'sometimes|boolean', 'daily_hour' => 'sometimes|integer|min:0|max:23', 'daily_email' => 'sometimes|boolean', 'daily_whatsapp' => 'sometimes|boolean',
            'whatsapp_to' => ['sometimes', 'nullable', 'regex:/^\+?[\d\s().-]{8,20}$/'], 'alerts_enabled' => 'sometimes|boolean', 'alerts_email' => 'sometimes|boolean', 'alert_cold_over' => 'sometimes|integer|min:1|max:500']);
        $v->after(function ($v) use ($d, $userId) {
            $cur = OwnerNotificationSetting::for($userId);
            $wa = array_key_exists('daily_whatsapp', $d) ? (bool) $d['daily_whatsapp'] : $cur->daily_whatsapp;
            $to = array_key_exists('whatsapp_to', $d) ? $d['whatsapp_to'] : $cur->whatsapp_to;
            if ($wa && !$to) {
                $v->errors()->add('whatsapp_to', 'A WhatsApp number is needed.');
            }
        });
        $x = $v->validate();
        $s = OwnerNotificationSetting::for($userId);
        if (array_key_exists('whatsapp_to', $x) && $x['whatsapp_to'] !== null) {
            $x['whatsapp_to'] = preg_replace('/[^\d+]/', '', $x['whatsapp_to']);
        }
        $s->fill(array_intersect_key($x, array_flip(self::FIELDS)))->save();

        return $this->view($userId);
    }
}
