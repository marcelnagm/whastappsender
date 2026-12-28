<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TimeEntry extends Model
{
    protected $fillable = ['user_id', 'created_by', 'deal_id', 'ticket_id', 'minutes', 'worked_on', 'billable', 'note'];

    protected $casts = ['worked_on' => 'date', 'billable' => 'boolean'];
}
