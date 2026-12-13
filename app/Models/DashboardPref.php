<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DashboardPref extends Model
{
    protected $fillable = ['user_id', 'hidden', 'sections'];

    protected $casts = ['hidden' => 'array', 'sections' => 'array'];
}
