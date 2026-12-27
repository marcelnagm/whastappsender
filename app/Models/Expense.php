<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Expense extends Model
{
    protected $fillable = ['user_id', 'created_by', 'deal_id', 'category', 'amount', 'spent_on', 'note', 'status', 'decided_by', 'decided_at'];

    protected $casts = ['spent_on' => 'date', 'decided_at' => 'datetime', 'amount' => 'float'];
}
