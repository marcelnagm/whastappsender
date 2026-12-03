<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CrmQuestion extends Model
{
    protected $fillable = ['user_id', 'asked_by', 'question', 'queries', 'answer'];

    protected $casts = ['queries' => 'array'];
}
