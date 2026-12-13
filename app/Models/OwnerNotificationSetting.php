<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OwnerNotificationSetting extends Model
{
    protected $fillable = ['user_id', 'daily_enabled', 'daily_hour', 'daily_email', 'daily_whatsapp', 'whatsapp_to', 'daily_last_on', 'daily_last_error', 'alerts_enabled', 'alerts_email', 'alert_cold_over', 'alert_state'];

    protected $casts = ['daily_enabled' => 'boolean', 'daily_email' => 'boolean', 'daily_whatsapp' => 'boolean', 'alerts_enabled' => 'boolean', 'alerts_email' => 'boolean', 'alert_state' => 'array', 'daily_last_on' => 'date'];

    public static function for(int $userId): self
    {
        return static::firstOrCreate(['user_id' => $userId])->fresh();
    }
}
