<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PushSubscription extends Model
{
    protected $fillable = ['user_id', 'endpoint_hash', 'endpoint', 'p256dh', 'auth', 'user_agent', 'last_pushed_at'];

    protected $casts = ['last_pushed_at' => 'datetime'];

    protected $hidden = ['p256dh', 'auth'];
}
