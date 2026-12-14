<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DiscountPolicy extends Model
{
    protected $table = 'discount_policies';
    protected $fillable = ['user_id','max_pct'];
    protected $casts = [];
}
