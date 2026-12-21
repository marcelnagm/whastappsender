<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PhoneCall extends Model
{
    protected $fillable = ['user_id', 'contact_id', 'agent_id', 'direction', 'status', 'number', 'duration_sec', 'started_at', 'recording_url', 'provider_id', 'source', 'notes'];

    protected $casts = ['started_at' => 'datetime', 'duration_sec' => 'integer'];
}
