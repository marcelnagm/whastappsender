<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SharedDocument extends Model
{
    protected $fillable = ['user_id', 'name', 'path', 'mime', 'size'];
}
