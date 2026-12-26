<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AiVisibilityCheck extends Model
{
    public $timestamps = false;

    protected $fillable = ['user_id', 'question', 'provider', 'model', 'mentioned', 'competitors', 'answer', 'error', 'created_at'];

    protected $casts = ['competitors' => 'array', 'mentioned' => 'boolean', 'created_at' => 'datetime'];
}
