<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AiVisibilitySetting extends Model
{
    protected $fillable = ['user_id', 'brand', 'competitors', 'questions', 'weekly', 'run_requested', 'last_run_at'];

    protected $casts = ['competitors' => 'array', 'questions' => 'array', 'weekly' => 'boolean', 'run_requested' => 'boolean', 'last_run_at' => 'datetime'];
}
