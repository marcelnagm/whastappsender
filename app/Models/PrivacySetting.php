<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PrivacySetting extends Model
{
    protected $fillable = ['user_id', 'message_retention_months', 'inactive_contact_months', 'mask_pii_for_ai'];
    protected $casts = ['mask_pii_for_ai' => 'boolean', 'message_retention_months' => 'integer', 'inactive_contact_months' => 'integer'];

    public static function for(int $userId): self
    {
        return static::firstOrNew(['user_id' => $userId], ['mask_pii_for_ai' => false]);
    }
}
