<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MeetingPoll extends Model
{
    protected $fillable = ['user_id', 'token', 'title', 'options', 'chosen'];

    protected $casts = ['options' => 'array', 'chosen' => 'datetime'];
}
