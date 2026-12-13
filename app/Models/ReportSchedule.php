<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ReportSchedule extends Model
{
    public const FREQUENCIES = ['daily', 'weekly', 'monthly'];

    protected $fillable = ['user_id', 'report', 'days', 'compare', 'frequency', 'format', 'recipients', 'active', 'last_sent_at', 'last_error'];

    protected $casts = ['recipients' => 'array', 'active' => 'boolean', 'last_sent_at' => 'datetime'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
