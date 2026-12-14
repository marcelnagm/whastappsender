<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FieldPermission extends Model
{
    protected $table = 'field_permissions';
    protected $fillable = ['user_id','entity','field','hidden_for'];
    protected $casts = ['hidden_for'=>'array'];
}
