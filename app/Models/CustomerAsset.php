<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CustomerAsset extends Model
{
    protected $fillable = ['user_id', 'contact_id', 'product_id', 'name', 'serial', 'purchased_on', 'warranty_until', 'notes', 'notified_at'];

    protected $casts = ['purchased_on' => 'date', 'warranty_until' => 'date', 'notified_at' => 'datetime'];
}
