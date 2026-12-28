<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WorkOrder extends Model
{
    protected $fillable = ['user_id', 'contact_id', 'asset_id', 'assigned_to', 'title', 'description', 'status', 'scheduled_at', 'done_at', 'solution', 'price'];

    protected $casts = ['scheduled_at' => 'datetime', 'done_at' => 'datetime', 'price' => 'float'];
}
