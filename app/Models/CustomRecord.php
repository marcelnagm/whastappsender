<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CustomRecord extends Model
{
    protected $table = 'custom_records';
    protected $fillable = ['user_id','object_id','contact_id','company_id','title','data'];
    protected $casts = ['data'=>'array'];
}
