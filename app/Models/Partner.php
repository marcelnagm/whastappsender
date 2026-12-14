<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Partner extends Model
{
    protected $table = 'partners';
    protected $fillable = ['user_id','name','email','api_key','commission_pct','active'];
    protected $casts = ['active'=>'boolean'];
}
