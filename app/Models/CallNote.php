<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CallNote extends Model
{
    protected $fillable = ['user_id', 'contact_id', 'chat_id', 'title', 'source', 'transcript', 'summary', 'decisions', 'action_items', 'tasks_created'];

    protected $casts = ['decisions' => 'array', 'action_items' => 'array'];
}
