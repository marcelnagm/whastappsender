<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class TelephonySetting extends Model
{
    protected $fillable = ['user_id', 'enabled', 'webhook_token', 'dial_template', 'create_contacts', 'task_on_missed'];

    protected $hidden = ['webhook_token'];

    protected $casts = ['enabled' => 'boolean', 'create_contacts' => 'boolean', 'task_on_missed' => 'boolean'];

    /** The row of the account, created with its secret the first time. */
    public static function for(int $userId): self
    {
        return static::firstOrCreate(['user_id' => $userId], ['enabled' => false, 'webhook_token' => Str::random(40), 'dial_template' => 'tel:{phone}']);
    }

    public function webhookUrl(): string
    {
        return route('webhooks.telephony', $this->user_id) . '?token=' . $this->webhook_token;
    }
}
