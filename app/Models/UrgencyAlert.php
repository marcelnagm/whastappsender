<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UrgencyAlert extends Model
{
    protected $fillable = ['user_id', 'chat_id', 'message_id', 'score', 'level', 'reasons', 'handled_at'];

    protected $casts = ['reasons' => 'array', 'handled_at' => 'datetime'];
}
