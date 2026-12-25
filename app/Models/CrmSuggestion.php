<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** CRM field changes the AI read in a conversation; nothing changes until a person applies them. */
class CrmSuggestion extends Model
{
    protected $fillable = ['user_id', 'chat_id', 'contact_id', 'deal_id', 'items', 'status', 'decided_by', 'decided_at'];

    protected $casts = ['items' => 'array', 'decided_at' => 'datetime'];
}
