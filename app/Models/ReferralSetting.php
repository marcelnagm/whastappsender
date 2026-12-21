<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ReferralSetting extends Model
{
    protected $fillable = ['user_id', 'enabled', 'title', 'terms', 'reward_type', 'reward_value', 'reward_text'];

    protected $casts = ['enabled' => 'boolean', 'reward_value' => 'float'];

    public static function for(int $userId): self
    {
        return static::firstOrNew(['user_id' => $userId], ['enabled' => false, 'reward_type' => 'fixed', 'reward_value' => 0]);
    }
}
