<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WebView extends Model
{
    public $timestamps = false;

    protected $fillable = ['visitor_id', 'url', 'title', 'referrer', 'created_at'];

    protected $casts = ['created_at' => 'datetime'];
}
