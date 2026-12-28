<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LeadSlaSetting extends Model
{
    protected $fillable = ['user_id', 'enabled', 'hours'];

    protected $casts = ['enabled' => 'boolean', 'hours' => 'integer'];
}
