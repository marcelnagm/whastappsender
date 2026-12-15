<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ErpConnection extends Model
{
    protected $fillable = ['user_id', 'type', 'base_url', 'company_db', 'username', 'password', 'push_orders', 'status', 'last_error', 'last_sync_at', 'last_result'];

    protected $casts = ['password' => 'encrypted', 'push_orders' => 'boolean', 'last_sync_at' => 'datetime', 'last_result' => 'array'];

    protected $hidden = ['password'];
}
