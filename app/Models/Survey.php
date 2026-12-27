<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Survey extends Model
{
    protected $fillable = ['user_id', 'token', 'title', 'questions', 'active'];

    protected $casts = ['questions' => 'array', 'active' => 'boolean'];
}
