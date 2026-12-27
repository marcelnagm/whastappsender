<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LoyaltySetting extends Model
{
    protected $fillable = ['user_id', 'enabled', 'points_per_unit', 'reward'];

    protected $casts = ['enabled' => 'boolean', 'points_per_unit' => 'float'];
}
