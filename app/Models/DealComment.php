<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DealComment extends Model
{
    protected $fillable = ['user_id', 'deal_id', 'author_id', 'body'];
}
