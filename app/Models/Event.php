<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Event extends Model
{
    protected $fillable = ['user_id', 'token', 'name', 'description', 'starts_at', 'location', 'capacity', 'open'];

    protected $casts = ['starts_at' => 'datetime', 'open' => 'boolean'];
}
