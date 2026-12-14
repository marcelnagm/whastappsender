<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CustomObject extends Model
{
    protected $table = 'custom_objects';
    protected $fillable = ['user_id','key','name','fields'];
    protected $casts = ['fields'=>'array'];
}
