<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StockMovement extends Model
{
    protected $fillable = ['user_id', 'product_id', 'deal_id', 'qty', 'reason', 'created_by'];
}
