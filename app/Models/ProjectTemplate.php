<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProjectTemplate extends Model
{
    protected $fillable = ['user_id', 'name', 'steps', 'auto_on_won'];

    protected $casts = ['steps' => 'array', 'auto_on_won' => 'boolean'];
}
