<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TrackedLink extends Model
{
    protected $fillable = ['user_id', 'code', 'url', 'label', 'campaign_id', 'contact_id', 'chat_id', 'clicks', 'first_clicked_at', 'last_clicked_at'];
    protected $casts = ['first_clicked_at' => 'datetime', 'last_clicked_at' => 'datetime'];

    public function shortUrl(): string
    {
        return route('link.go', $this->code);
    }
}
