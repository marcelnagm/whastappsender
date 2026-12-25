<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** The public help center of an account: its address, title and whether it is online. */
class HelpCenter extends Model
{
    protected $fillable = ['user_id', 'slug', 'enabled', 'title', 'intro'];

    protected $casts = ['enabled' => 'boolean'];
}
