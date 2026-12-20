<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CustomReport extends Model
{
    protected $fillable = ['user_id', 'name', 'definition', 'created_by'];

    protected $casts = ['definition' => 'array'];
}
