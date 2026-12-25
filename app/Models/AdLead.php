<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AdLead extends Model
{
    protected $fillable = ['user_id', 'provider', 'external_id', 'contact_id', 'deal_id', 'click_id', 'form_id', 'test', 'conversion_status', 'conversion_error', 'conversion_attempts', 'conversion_sent_at'];

    protected $casts = ['test' => 'boolean', 'conversion_sent_at' => 'datetime'];
}
