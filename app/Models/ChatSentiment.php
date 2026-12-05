<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ChatSentiment extends Model
{
    protected $table = 'chat_sentiments';

    protected $fillable = ['user_id', 'chat_id', 'score', 'previous_score', 'trend', 'summary', 'last_message_id', 'alerted_at'];

    protected $casts = ['alerted_at' => 'datetime'];
}
