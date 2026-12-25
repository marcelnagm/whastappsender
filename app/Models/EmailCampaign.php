<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EmailCampaign extends Model
{
    protected $fillable = ['user_id', 'instance_id', 'name', 'subject', 'body', 'filters', 'links', 'status', 'created_by', 'started_at', 'finished_at'];

    protected $casts = ['filters' => 'array', 'links' => 'array', 'started_at' => 'datetime', 'finished_at' => 'datetime'];
}
