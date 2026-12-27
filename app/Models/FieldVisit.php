<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FieldVisit extends Model
{
    protected $fillable = ['user_id', 'contact_id', 'assigned_to', 'planned_at', 'checked_in_at', 'checked_out_at', 'lat', 'lng', 'notes'];

    protected $casts = ['planned_at' => 'datetime', 'checked_in_at' => 'datetime', 'checked_out_at' => 'datetime'];
}
