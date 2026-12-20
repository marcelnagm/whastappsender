<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BotFlow extends Model
{
    protected $fillable = ['user_id', 'name', 'active', 'trigger', 'keywords', 'start', 'nodes'];

    protected $casts = ['active' => 'boolean', 'nodes' => 'array'];
}
