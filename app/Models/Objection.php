<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Objection extends Model
{
    protected $fillable = ['user_id', 'chat_id', 'message_id', 'contact_id', 'category', 'snippet'];
}
