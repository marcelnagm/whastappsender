<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PortalLink extends Model
{
    protected $fillable = ['user_id', 'contact_id', 'token_hash', 'expires_at', 'last_used_at', 'created_by'];

    protected $casts = ['expires_at' => 'datetime', 'last_used_at' => 'datetime'];
}
