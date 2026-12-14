<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PriceList extends Model
{
    protected $table = 'price_lists';
    protected $fillable = ['user_id','name','discount_pct','is_default'];
    protected $casts = ['is_default'=>'boolean'];
}
