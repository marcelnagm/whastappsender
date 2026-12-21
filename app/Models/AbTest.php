<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AbTest extends Model
{
    protected $fillable = ['user_id', 'name', 'audience', 'variants', 'sample_pct', 'metric', 'window_hours', 'auto_send_winner', 'status', 'started_at', 'winner_item_id', 'rest_item_id', 'rest_count', 'completed_at'];
    protected $casts = ['audience' => 'array', 'variants' => 'array', 'auto_send_winner' => 'boolean', 'started_at' => 'datetime', 'completed_at' => 'datetime'];
}
