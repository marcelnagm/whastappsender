<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WebTracker extends Model
{
    protected $fillable = ['user_id', 'key', 'enabled', 'domain'];

    protected $casts = ['enabled' => 'boolean'];
}
