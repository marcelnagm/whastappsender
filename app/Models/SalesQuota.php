<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SalesQuota extends Model
{
    protected $fillable = ['user_id', 'member_id', 'period', 'target'];
    protected $casts = ['target' => 'float'];
}
