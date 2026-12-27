<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Project extends Model
{
    protected $fillable = ['user_id', 'template_id', 'contact_id', 'deal_id', 'name'];
}
