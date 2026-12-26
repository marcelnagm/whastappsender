<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SocialPost extends Model
{
    protected $fillable = ['user_id', 'instance_id', 'text', 'image_url', 'link', 'scheduled_at', 'status', 'external_id', 'error', 'likes', 'comments', 'metrics_at', 'published_at', 'created_by'];

    protected $casts = ['scheduled_at' => 'datetime', 'metrics_at' => 'datetime', 'published_at' => 'datetime'];
}
