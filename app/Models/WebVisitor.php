<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WebVisitor extends Model
{
    public $timestamps = false;

    protected $fillable = ['user_id', 'uid', 'contact_id', 'pageviews', 'visits', 'first_seen_at', 'last_seen_at'];

    protected $casts = ['first_seen_at' => 'datetime', 'last_seen_at' => 'datetime'];
}
