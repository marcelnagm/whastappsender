<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PollVote extends Model
{
    protected $fillable = ['poll_id', 'name', 'choices'];

    protected $casts = ['choices' => 'array'];
}
