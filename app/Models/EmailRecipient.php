<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EmailRecipient extends Model
{
    public $timestamps = false;

    protected $fillable = ['campaign_id', 'contact_id', 'email', 'token', 'status', 'error', 'sent_at', 'opened_at', 'clicked_at', 'unsubscribed_at'];

    protected $casts = ['sent_at' => 'datetime', 'opened_at' => 'datetime', 'clicked_at' => 'datetime', 'unsubscribed_at' => 'datetime'];
}
