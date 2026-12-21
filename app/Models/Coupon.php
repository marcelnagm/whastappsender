<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Coupon extends Model
{
    protected $fillable = ['user_id', 'code', 'description', 'type', 'value', 'min_total', 'max_uses', 'used_count', 'per_contact', 'starts_at', 'ends_at', 'active'];

    protected $casts = ['value' => 'float', 'min_total' => 'float', 'starts_at' => 'datetime', 'ends_at' => 'datetime', 'active' => 'boolean', 'max_uses' => 'integer', 'used_count' => 'integer', 'per_contact' => 'integer'];
}
