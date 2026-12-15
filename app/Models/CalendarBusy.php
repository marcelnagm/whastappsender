<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CalendarBusy extends Model
{
    protected $table = 'calendar_busy';

    protected $fillable = ['user_id', 'provider', 'external_id', 'starts_at', 'ends_at'];

    protected $casts = ['starts_at' => 'datetime', 'ends_at' => 'datetime'];
}
