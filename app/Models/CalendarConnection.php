<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CalendarConnection extends Model
{
    protected $fillable = ['user_id', 'provider', 'account_email', 'access_token', 'refresh_token', 'expires_at', 'sync_out', 'sync_in', 'video_meetings', 'status', 'last_error', 'last_sync_at', 'last_result'];

    protected $casts = ['access_token' => 'encrypted', 'refresh_token' => 'encrypted', 'expires_at' => 'datetime', 'last_sync_at' => 'datetime', 'last_result' => 'array',
        'sync_out' => 'boolean', 'sync_in' => 'boolean', 'video_meetings' => 'boolean'];

    protected $hidden = ['access_token', 'refresh_token'];
}
