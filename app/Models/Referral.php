<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Referral extends Model
{
    protected $fillable = ['user_id', 'referrer_contact_id', 'referred_contact_id', 'deal_id', 'status', 'reward_amount', 'reward_text', 'qualified_at', 'rewarded_at'];

    protected $casts = ['qualified_at' => 'datetime', 'rewarded_at' => 'datetime', 'reward_amount' => 'float'];
}
