<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PurchaseOrder extends Model
{
    protected $fillable = ['user_id', 'supplier_id', 'items', 'total', 'status', 'expected_on', 'received_at'];

    protected $casts = ['items' => 'array', 'total' => 'float', 'expected_on' => 'date', 'received_at' => 'datetime'];
}
