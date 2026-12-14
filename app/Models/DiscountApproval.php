<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DiscountApproval extends Model
{
    protected $table = 'discount_approvals';
    protected $fillable = ['user_id','deal_id','requested_by','discount_pct','reason','status','decided_by','decided_at','decision_note'];
    protected $casts = ['decided_at'=>'datetime'];
}
