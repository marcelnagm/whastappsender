<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CopilotAction extends Model
{
    protected $fillable = ['user_id', 'chat_id', 'deal_id', 'kind', 'body', 'status', 'reason', 'decided_by', 'message_id', 'decided_at'];

    protected $casts = ['decided_at' => 'datetime'];

    public function chat()
    {
        return $this->belongsTo(Chat::class);
    }

    public function deal()
    {
        return $this->belongsTo(Deal::class);
    }
}
