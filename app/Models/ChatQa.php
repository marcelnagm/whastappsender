<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ChatQa extends Model
{
    protected $table = 'chat_qa';

    protected $fillable = ['user_id', 'chat_id', 'agent_id', 'score', 'courtesy', 'clarity', 'resolution', 'summary', 'issues', 'last_message_id'];

    protected $casts = ['issues' => 'array', 'score' => 'float'];
}
