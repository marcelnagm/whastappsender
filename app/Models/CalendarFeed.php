<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CalendarFeed extends Model
{
    protected $table = 'calendar_feeds';
    protected $fillable = ['user_id','token'];
    protected $casts = [];
}
