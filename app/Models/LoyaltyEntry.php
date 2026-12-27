<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LoyaltyEntry extends Model
{
    protected $fillable = ['user_id', 'contact_id', 'deal_id', 'points', 'reason', 'created_by'];
}
