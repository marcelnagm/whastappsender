<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ReceivableAccount extends Model
{
    protected $fillable = ['user_id', 'provider', 'api_key', 'sandbox', 'webhook_token', 'status', 'last_error'];

    protected $casts = ['api_key' => 'encrypted', 'sandbox' => 'boolean'];

    protected $hidden = ['api_key', 'webhook_token'];
}
