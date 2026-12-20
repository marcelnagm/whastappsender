<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BotFlowSession extends Model
{
    protected $fillable = ['user_id', 'chat_id', 'flow_id', 'node', 'vars', 'status', 'retries'];

    protected $casts = ['vars' => 'array'];
}
