<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Playbook extends Model
{
    protected $fillable = ['user_id', 'title', 'stage_id', 'competitor', 'content'];
}
