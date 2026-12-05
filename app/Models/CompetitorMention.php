<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CompetitorMention extends Model
{
    protected $table = 'competitor_mentions';

    protected $fillable = ['user_id', 'chat_id', 'message_id', 'contact_id', 'competitor', 'snippet'];

}
