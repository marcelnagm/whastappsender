<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ChatSummary extends Model
{
    protected $fillable = ['user_id', 'chat_id', 'summary', 'sentiment', 'objections', 'next_action', 'suggested_reply', 'last_message_id', 'generated_at'];

    protected $casts = ['objections' => 'array', 'generated_at' => 'datetime'];
}
