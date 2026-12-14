<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Commission extends Model
{
    protected $table = 'commissions';
    protected $fillable = ['user_id','deal_id','partner_id','seller_id','base','pct','amount','status','paid_at'];
    protected $casts = ['paid_at'=>'datetime'];
}
