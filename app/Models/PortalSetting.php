<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PortalSetting extends Model
{
    protected $fillable = ['user_id', 'enabled', 'title', 'welcome', 'link_days', 'allow_tickets'];

    protected $casts = ['enabled' => 'boolean', 'allow_tickets' => 'boolean', 'link_days' => 'integer'];

    public static function for(int $userId): self
    {
        return static::firstOrNew(['user_id' => $userId], ['enabled' => false, 'link_days' => 30, 'allow_tickets' => true]);
    }
}
