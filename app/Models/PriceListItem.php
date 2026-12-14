<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PriceListItem extends Model
{
    protected $table = 'price_list_items';
    protected $fillable = ['price_list_id','product_id','price','min_qty'];
    protected $casts = [];
}
