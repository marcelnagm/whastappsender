<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AdConnection extends Model
{
    protected $fillable = ['user_id', 'key', 'meta_verify_token', 'google_key', 'meta_app_secret', 'meta_page_token', 'meta_pixel_id', 'meta_capi_token', 'grant_consent', 'send_conversions'];

    protected $casts = ['meta_app_secret' => 'encrypted', 'meta_page_token' => 'encrypted', 'meta_capi_token' => 'encrypted', 'grant_consent' => 'boolean', 'send_conversions' => 'boolean'];

    protected $hidden = ['meta_app_secret', 'meta_page_token', 'meta_capi_token'];
}
