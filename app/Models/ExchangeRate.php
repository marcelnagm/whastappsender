<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ExchangeRate extends Model
{
    protected $fillable = ['user_id', 'currency', 'rate', 'effective_on'];
    protected $casts = ['effective_on' => 'date:Y-m-d'];
}
