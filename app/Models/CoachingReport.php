<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CoachingReport extends Model
{
    protected $fillable = ['user_id', 'agent_id', 'period_days', 'metrics', 'tips', 'ai_text'];
    protected $casts = ['metrics' => 'array', 'tips' => 'array'];
}
