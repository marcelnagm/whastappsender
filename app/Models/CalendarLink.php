<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CalendarLink extends Model
{
    protected $fillable = ['user_id', 'provider', 'kind', 'ref_id', 'external_id', 'hash'];
}
