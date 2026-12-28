<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DealRoom extends Model
{
    protected $fillable = ['user_id', 'deal_id', 'token', 'message', 'steps', 'links', 'active', 'views', 'last_viewed_at'];

    protected $casts = ['steps' => 'array', 'links' => 'array', 'active' => 'boolean', 'last_viewed_at' => 'datetime'];
}
