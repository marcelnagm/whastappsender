<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EventRegistration extends Model
{
    protected $fillable = ['event_id', 'contact_id', 'name', 'email', 'phone', 'attended_at'];

    protected $casts = ['attended_at' => 'datetime'];
}
